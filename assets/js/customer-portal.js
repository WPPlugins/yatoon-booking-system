/* Yatoon: scoped i18n wrapper -- keeps __() out of the global namespace. */
(function () {
/**
 * Yatoon i18n bridge.
 *
 * Every user-facing literal in this file is wrapped in __(). This resolves it
 * against the WordPress JS translation catalog registered for this handle via
 * wp_set_script_translations(), so a locale's .json file translates the
 * interactive booking flow -- not just the PHP-rendered chrome around it.
 *
 * The fallback matters: if wp-i18n is unavailable for any reason (an
 * aggressive JS optimizer, a very old core, a hand-rolled enqueue) __() must
 * still return the original English rather than throwing and taking the whole
 * booking form down with it. A missing translation is a cosmetic problem; a
 * dead booking form is a lost sale.
 */
var __ = (function () {
    var d = 'yatoon-booking-system';
    if (typeof window !== 'undefined' && window.wp && window.wp.i18n && typeof window.wp.i18n.__ === 'function') {
        return function (s) { return window.wp.i18n.__(s, d); };
    }
    return function (s) { return s; };
})();

/* Yatoon Customer Portal - Frontend JS */
(function ($) {
    'use strict';

    if (typeof yatoonPortal === 'undefined') return;

    const cfg   = yatoonPortal;
    const $wrap = $('#sbs-portal-wrap');
    if (!$wrap.length) return;

    /* Apply brand colors */
    document.documentElement.style.setProperty('--portal-primary', cfg.primaryColor);
    if (cfg.bannerBg)   document.documentElement.style.setProperty('--portal-banner-bg',   cfg.bannerBg);
    if (cfg.bannerText) document.documentElement.style.setProperty('--portal-banner-text', cfg.bannerText);

    /* ── State ────────────────────────────────────────────── */
    let currentCustomer = null;
    let currentTab      = 'upcoming';
    let allData         = null;        // cached response from get_bookings
    let rescheduleBookingId = null;
    let rescheduleSlotsRequest = 0;
    let changeServiceOptionsRequest = 0;
    let changeServiceSlotsRequest = 0;
    let changeServiceAddons = {};
    let changeServiceSelection = { service: 0, addons: [] };
    let changeServiceCurrent = { service: 0, option: 0, addons: [], labels: {} };
    // Add-ons chosen on Square's own booking page are invisible here: the customer is told before they are replaced.
    let changeServiceSquare = { possible: false, names: [] };

    /* ── Helpers ──────────────────────────────────────────── */
    function ajax(action, data, done, fail) {
        return $.ajax({ url: cfg.ajaxurl, type: 'POST', dataType: 'json', timeout: action.indexOf('ai_') !== -1 ? 60000 : 30000, data: Object.assign({ action, nonce: cfg.nonce }, data) })
            .done(function (r) {
                if (!r || typeof r.success !== 'boolean' || !r.data || typeof r.data !== 'object') {
                    (fail || defaultFail)({ message: __('Could not confirm the result. Refresh the appointment before trying again.') });
                } else if (r.success) {
                    if (action === 'yatoon_portal_get_bookings' && (!r.data.customer || !Array.isArray(r.data.upcoming) || !Array.isArray(r.data.past))) {
                        (fail || defaultFail)({ message: __('Could not load appointments. Please refresh the page.') });
                        return;
                    }
                    done(r.data);
                } else (fail || defaultFail)(r.data);
            })
            .fail(function () { (fail || defaultFail)({ message: __('Could not confirm the result. Refresh the appointment before trying again.') }); });
    }

    function defaultFail(d) {
        showMsg($wrap.find('.sbs-portal-msg'), d && d.message ? d.message : __('Something went wrong.'), 'error');
    }

    function showMsg($el, msg, type) {
        $el.attr({ role: type === 'error' ? 'alert' : 'status', 'aria-live': type === 'error' ? 'assertive' : 'polite', 'aria-atomic': 'true' })
            .text(msg).removeClass('success error').addClass(type || '');
    }

    // Native dialogs keep background controls out of the keyboard sequence.
    // Keep the existing close handlers and request guards for every action.
    function activatePortalDialog(overlaySelector, closeSelector) {
        const $overlay = $(overlaySelector);
        const $panel = $overlay.children().first();
        const dialog = document.createElement('dialog');
        const titleId = $overlay.attr('id') + '-title';
        dialog.className = $panel.attr('class') || 'sbs-portal-modal';
        if ($wrap.closest('.sbs-booking-account-dialog').length) {
            dialog.classList.add('sbs-portal-theme-modal');
            const theme = window.getComputedStyle($wrap[0]);
            ['--portal-primary','--portal-bg','--portal-text','--portal-border','--portal-muted','--portal-surface2'].forEach(function (key) { dialog.style.setProperty(key, theme.getPropertyValue(key).trim()); });
        }
        dialog.setAttribute('aria-modal', 'true');
        dialog.setAttribute('aria-labelledby', titleId);
        dialog.setAttribute('tabindex', '-1');
        $panel.children('h3').first().attr('id', titleId);
        $overlay.data('returnFocus', document.activeElement);
        $(dialog).append($panel.contents());
        $panel.replaceWith(dialog);
        $(dialog).find('.sbs-portal-modal-close').attr({ type: 'button', 'aria-label': __('Close') });
        $(dialog).find('input[type="date"]').attr('aria-label', __('Date'));
        $(dialog).find('.sbs-portal-msg').attr({ role: 'status', 'aria-live': 'polite', 'aria-atomic': 'true' });
        $(dialog).on('cancel', function (event) {
            event.preventDefault();
            $(closeSelector).trigger('click');
        }).on('click', function (event) {
            if (event.target !== dialog) return;
            const bounds = dialog.getBoundingClientRect();
            if (event.clientX < bounds.left || event.clientX > bounds.right || event.clientY < bounds.top || event.clientY > bounds.bottom) {
                $(closeSelector).trigger('click');
            }
        }).on('keydown', function (event) {
            if (event.key === 'Escape') { event.preventDefault(); $(closeSelector).trigger('click'); }
            if (event.key !== 'Tab') return;
            const $controls = $(dialog).find('button:not(:disabled),a[href],input:not(:disabled),select:not(:disabled),textarea:not(:disabled),[tabindex="0"]').filter(':visible');
            const first = $controls[0], last = $controls[$controls.length - 1];
            if (!first) { event.preventDefault(); return; }
            if (event.shiftKey && (document.activeElement === first || document.activeElement === dialog)) { event.preventDefault(); last.focus(); }
            else if (!event.shiftKey && document.activeElement === last) { event.preventDefault(); first.focus(); }
        });
        if (typeof dialog.showModal === 'function') dialog.showModal();
        else dialog.setAttribute('open', '');
        $(closeSelector).trigger('focus');
    }

    function closePortalDialog($overlays) {
        $overlays.each(function () {
            const returnFocus = $(this).data('returnFocus');
            const dialog = $(this).children('dialog')[0];
            if (dialog && dialog.open && typeof dialog.close === 'function') dialog.close();
            $(this).remove();
            if (returnFocus && document.contains(returnFocus)) returnFocus.focus();
        });
    }

    function loading(show) {
        $wrap.find('.sbs-portal-loading').toggle(show);
    }

    function parseMonth(dateStr) {
        // dateStr e.g. "Tuesday, February 24, 2026"
        const parts = dateStr.split(' ');
        return { month: parts[1].slice(0, 3).toUpperCase(), day: parseInt(parts[2]) };
    }

    function statusClass(status) {
        const map = {
            ACCEPTED: 'confirmed', PENDING: 'pending',
            CANCELLED_BY_CUSTOMER: 'cancelled', CANCELLED_BY_SELLER: 'cancelled',
            DECLINED: 'cancelled', NO_SHOW: 'no_show',
            CONFIRMED: 'confirmed', ARRIVED: 'arrived', IN_PROGRESS: 'in_progress', COMPLETED: 'completed',
            confirmed: 'confirmed', pending: 'pending', arrived: 'arrived', in_progress: 'in_progress', completed: 'completed',
            cancelled: 'cancelled', no_show: 'no_show'
        };
        return 'sbs-status-' + (map[status] || 'pending');
    }

    function moneyLabel(value) {
        return value || '-';
    }

    function freshBookingUrl(url) {
        if (!url) return '';
        try {
            const target = new URL(url, window.location.href);
            target.searchParams.set('yatoon_session_refresh', String(Date.now()));
            return target.toString();
        } catch (e) {
            return url;
        }
    }

    function finishPortalLogout(openSignIn) {
        try {
            if (openSignIn) window.sessionStorage.setItem('yatoonOpenSignInAfterLogout', '1');
            const target = new URL(cfg.bookingPage || window.location.href, window.location.origin);
            ['yatoon_register','yatoon_auth','yatoon_google_login','yatoon_facebook_login','yatoon_apple_login','yatoon_customer_handoff'].forEach(function (key) { target.searchParams.delete(key); });
            window.location.assign(target.toString());
        } catch (e) {
            window.location.assign(cfg.bookingPage || '/');
        }
    }

    function googleMark() {
        return '<span class="sbs-google-signin-mark" aria-hidden="true"><svg width="18" height="18" style="display:block;width:18px!important;height:18px!important;max-width:18px!important;max-height:18px!important" viewBox="0 0 18 18" focusable="false"><path fill="#4285F4" d="M17.64 9.205c0-.638-.057-1.252-.164-1.841H9v3.481h4.844a4.14 4.14 0 0 1-1.797 2.716v2.258h2.909c1.702-1.567 2.684-3.874 2.684-6.614Z"/><path fill="#34A853" d="M9 18c2.43 0 4.468-.806 5.956-2.181l-2.909-2.258c-.806.54-1.835.859-3.047.859-2.344 0-4.328-1.585-5.037-3.714H.956v2.333A9 9 0 0 0 9 18Z"/><path fill="#FBBC05" d="M3.963 10.706A5.41 5.41 0 0 1 3.682 9c0-.592.102-1.167.281-1.706V4.961H.956A9 9 0 0 0 0 9c0 1.452.347 2.827.956 4.039l3.007-2.333Z"/><path fill="#EA4335" d="M9 3.58c1.322 0 2.508.455 3.441 1.346l2.581-2.581C13.464.892 11.426 0 9 0A9 9 0 0 0 .956 4.961l3.007 2.333C4.672 5.165 6.656 3.58 9 3.58Z"/></svg></span>';
    }

    function appleMark() {
        return '<span class="sbs-apple-signin-mark" aria-hidden="true"><svg width="17" height="20" viewBox="0 0 17 20" focusable="false"><path fill="currentColor" d="M14.18 10.57c.02-2.19 1.79-3.24 1.87-3.29a4.02 4.02 0 0 0-3.17-1.72c-1.33-.14-2.63.8-3.31.8-.7 0-1.75-.79-2.89-.76a4.2 4.2 0 0 0-3.54 2.16c-1.53 2.64-.39 6.52 1.08 8.65.74 1.04 1.6 2.2 2.74 2.16 1.11-.05 1.53-.7 2.87-.7 1.33 0 1.72.7 2.88.68 1.2-.02 1.95-1.04 2.66-2.09a8.64 8.64 0 0 0 1.22-2.48 3.79 3.79 0 0 1-2.41-3.41ZM12 4.15A3.83 3.83 0 0 0 12.88 1a3.92 3.92 0 0 0-2.54 1.5 3.66 3.66 0 0 0-.9 3.05A3.24 3.24 0 0 0 12 4.15Z"/></svg></span>';
    }

    function facebookMark() {
        return '<span class="sbs-facebook-signin-mark" aria-hidden="true"><svg width="19" height="19" viewBox="0 0 24 24" focusable="false"><circle cx="12" cy="12" r="12" fill="#1877F2"/><path fill="#fff" d="M13.55 21v-8.2h2.75l.41-3.2h-3.16V7.56c0-.93.26-1.56 1.59-1.56h1.69V3.14A22.8 22.8 0 0 0 14.37 3c-2.44 0-4.11 1.49-4.11 4.21V9.6H7.5v3.2h2.76V21h3.29Z"/></svg></span>';
    }

    /* Independent customer signup requires both email and phone. */
    function renderRegistrationStep() {
        const hasSocial = cfg.googleUrl || cfg.facebookUrl || cfg.appleUrl;
        $wrap.find('#sbs-portal-inner').html(`
            <div class="sbs-portal-card sbs-portal-login sbs-portal-register">
                ${cfg.returnUrl ? `<div class="sbs-portal-login-back-wrap"><a href="${escHtml(cfg.returnUrl)}" class="sbs-portal-login-back"><span aria-hidden="true">←</span> ${__('Back to booking')}</a></div>` : ''}
                <div class="sbs-portal-login-icon">👤</div>
                <h2>${cfg.strings.registerTitle}</h2>
                <p class="subtitle">${cfg.strings.registerSubtitle}</p>
                ${hasSocial ? `<div class="sbs-portal-social-signin" aria-label="${__('Create an account with')}">
                    ${cfg.googleUrl ? `<a href="${escHtml(cfg.googleUrl)}" class="sbs-google-signin sbs-social-icon-btn" aria-label="${__('Continue with Google')}" title="${__('Continue with Google')}">${googleMark()}<span class="screen-reader-text">${__('Continue with Google')}</span></a>` : ''}
                    ${cfg.appleUrl ? `<a href="${escHtml(cfg.appleUrl)}" class="sbs-apple-signin sbs-social-icon-btn" aria-label="${__('Continue with Apple')}" title="${__('Continue with Apple')}">${appleMark()}<span class="screen-reader-text">${__('Continue with Apple')}</span></a>` : ''}
                    ${cfg.facebookUrl ? `<a href="${escHtml(cfg.facebookUrl)}" class="sbs-facebook-signin sbs-social-icon-btn" aria-label="${__('Continue with Facebook')}" title="${__('Continue with Facebook')}">${facebookMark()}<span class="screen-reader-text">${__('Continue with Facebook')}</span></a>` : ''}
                </div>${cfg.emailLoginEnabled ? `<div class="sbs-portal-login-divider"><span>${__('or create an account with email')}</span></div>` : ''}` : ''}
                ${(cfg.emailLoginEnabled || cfg.smsLoginEnabled || cfg.smsRegisterRequired) ? `<input type="text" id="sbs-register-name" class="sbs-portal-input" placeholder="${escHtml(cfg.strings.registerName)}" aria-label="${escHtml(cfg.strings.registerName)}" autocomplete="name" required>
                <input type="email" id="sbs-register-email" class="sbs-portal-input" placeholder="${escHtml(cfg.strings.registerEmail)}" aria-label="${escHtml(cfg.strings.registerEmail)}" autocomplete="email" required>
                <input type="tel" id="sbs-register-phone" class="sbs-portal-input" placeholder="${escHtml(cfg.strings.registerPhone)}" aria-label="${escHtml(cfg.strings.registerPhone)}" autocomplete="tel" ${cfg.registrationPhoneRequired ? 'required' : ''}>
                <button id="sbs-register-send-code" class="sbs-portal-btn">${cfg.smsRegisterRequired ? __('Send code') : cfg.strings.registerSendCode}</button>` : (!hasSocial ? `<p class="subtitle">${__('Registration is currently unavailable. Please contact the salon.')}</p>` : '')}
                <p class="sbs-portal-msg" id="sbs-register-msg"></p>
                <p class="sbs-portal-register-switch">${__('Already have an account?')} <button type="button" class="sbs-portal-link" id="sbs-register-sign-in">${__('Sign In')}</button></p>
            </div>
        `);
        $('#sbs-register-sign-in').on('click', renderPhoneStep);
        $('#sbs-register-send-code').on('click', function () {
            const name = $('#sbs-register-name').val().trim();
            const email = $('#sbs-register-email').val().trim();
            const phone = $('#sbs-register-phone').val().trim();
            const channel = cfg.smsRegisterRequired ? 'sms' : 'email';
            const buttonLabel = cfg.smsRegisterRequired ? __('Send code') : cfg.strings.registerSendCode;
            if (name.length < 2) { showMsg($('#sbs-register-msg'), __('Please enter your name.'), 'error'); return; }
            if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email)) { showMsg($('#sbs-register-msg'), __('Please enter a valid email address.'), 'error'); return; }
            if ((cfg.registrationPhoneRequired || cfg.smsRegisterRequired || channel === 'sms' || phone) && phone.replace(/\D/g, '').length < 10) { showMsg($('#sbs-register-msg'), __('Please enter a valid phone number.'), 'error'); return; }
            const identifier = channel === 'sms' ? phone : email;
            const $btn = $(this).prop('disabled', true).text(cfg.strings.sending);
            showMsg($('#sbs-register-msg'), '', '');
            ajax('yatoon_portal_send_otp', { channel, identifier, purpose: 'register', name, email, phone }, function (data) {
                $btn.prop('disabled', false).text(buttonLabel);
                renderCodeStep(identifier, channel, data && data.masked_destination ? data.masked_destination : identifier, 'register');
            }, function (d) {
                $btn.prop('disabled', false).text(buttonLabel);
                showMsg($('#sbs-register-msg'), d && d.message ? d.message : __('Could not send verification code.'), 'error');
            });
        });
    }


    function renderProfileCompletion(customer) {
        currentCustomer = customer;
        const title = __('Complete your profile');
        $wrap.find('#sbs-portal-inner').html(`<div class="sbs-portal-card sbs-portal-register sbs-portal-completion">
            <h2>${title}</h2><p class="subtitle">${__('Please complete your details to finish creating your account.')}</p>
            <form id="sbs-complete-profile-form">
                <label>${escHtml(cfg.strings.registerName)}<input id="sbs-complete-name" class="sbs-portal-input" autocomplete="name" required value="${escHtml(customer.name || '')}"></label>
                <label>${escHtml(cfg.strings.registerEmail)}<input id="sbs-complete-email" class="sbs-portal-input" type="email" autocomplete="email" required value="${escHtml(customer.email || '')}" ${customer.verified_email ? 'readonly' : ''}></label>
                <label>${escHtml(cfg.strings.registerPhone)}<input id="sbs-complete-phone" class="sbs-portal-input" type="tel" autocomplete="tel" value="${escHtml(customer.phone || '')}" ${cfg.registrationPhoneRequired ? 'required' : ''}></label>
                <button type="submit" class="sbs-portal-btn" id="sbs-complete-submit">${cfg.smsRegisterRequired ? __('Send code') : (customer.verified_email ? __('Save and continue') : __('Email code'))}</button>
                <p id="sbs-complete-message" class="sbs-portal-msg" aria-live="polite"></p>
            </form><button type="button" class="sbs-portal-link" id="sbs-complete-signout">${cfg.strings.logout}</button></div>`);
        $('#sbs-complete-signout').on('click', function () { ajax('yatoon_portal_logout', {}, function () { finishPortalLogout(false); }); });
        $('#sbs-complete-profile-form').on('submit', function (event) {
            event.preventDefault();
            const details = { name: $('#sbs-complete-name').val().trim(), email: $('#sbs-complete-email').val().trim(), phone: $('#sbs-complete-phone').val().trim() };
            if (details.name.length < 2 || !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(details.email)) { showMsg($('#sbs-complete-message'), __('Please enter your name and a valid email address.'), 'error'); return; }
            if ((cfg.registrationPhoneRequired || details.phone) && details.phone.replace(/\D/g, '').length < 10) { showMsg($('#sbs-complete-message'), __('Please enter a valid phone number.'), 'error'); return; }
            const $button = $('#sbs-complete-submit'), label = $button.text();
            $button.prop('disabled', true).text(cfg.strings.sending);
            const needsCode = cfg.smsRegisterRequired || !customer.verified_email;
            const channel = cfg.smsRegisterRequired ? 'sms' : 'email', identifier = channel === 'sms' ? details.phone : details.email;
            ajax(needsCode ? 'yatoon_portal_send_otp' : 'yatoon_portal_complete_profile', Object.assign({}, details, { purpose: 'profile', channel, identifier }), function (data) {
                if (needsCode) { renderCodeStep(identifier, channel, data.masked_destination || identifier, 'profile'); }
                else { currentCustomer = data.customer; loadDashboard(); }
            }, function (error) { $button.prop('disabled', false).text(label); showMsg($('#sbs-complete-message'), error.message || __('Please try again.'), 'error'); });
        });
    }

    /* Passwordless sign-in: verified email or SMS, plus Google when enabled. */
    function renderPhoneStep() {
        const requestedChannel = cfg.initialAuth === 'sms' && cfg.smsLoginEnabled ? 'sms' : (cfg.initialAuth === 'email' && cfg.emailLoginEnabled ? 'email' : '');
        const defaultChannel = requestedChannel || (cfg.emailLoginEnabled ? 'email' : 'sms');
        let activeChannel = defaultChannel;
        const hasCodeLogin = cfg.emailLoginEnabled || cfg.smsLoginEnabled;
        $wrap.find('#sbs-portal-inner').html(`
            <div class="sbs-portal-card sbs-portal-login">
                ${cfg.returnUrl ? `<div class="sbs-portal-login-back-wrap"><a href="${escHtml(cfg.returnUrl)}" class="sbs-portal-login-back" aria-label="${__('Back to booking')}"><span aria-hidden="true">←</span> ${__('Back to booking')}</a></div>` : ''}
                <div class="sbs-portal-login-icon">💅</div>
                <h2>${cfg.strings.loginTitle}</h2>
                ${cfg.strings.loginBrand ? `<p class="brand-subtitle">${escHtml(cfg.strings.loginBrand)}</p>` : ''}
                <p class="subtitle">${cfg.strings.loginSubtitle}</p>
                ${(cfg.appleUrl || cfg.googleUrl || cfg.facebookUrl) ? `<div class="sbs-portal-social-signin" aria-label="${__('Quick sign in')}">
                    ${cfg.googleUrl ? `<a href="${escHtml(cfg.googleUrl)}" class="sbs-google-signin sbs-social-icon-btn" aria-label="${__('Continue with Google')}" title="${__('Continue with Google')}">${googleMark()}<span class="screen-reader-text">${__('Continue with Google')}</span></a>` : ''}
                    ${cfg.appleUrl ? `<a href="${escHtml(cfg.appleUrl)}" class="sbs-apple-signin sbs-social-icon-btn" aria-label="${__('Continue with Apple')}" title="${__('Continue with Apple')}">${appleMark()}<span class="screen-reader-text">${__('Continue with Apple')}</span></a>` : ''}
                    ${cfg.facebookUrl ? `<a href="${escHtml(cfg.facebookUrl)}" class="sbs-facebook-signin sbs-social-icon-btn" aria-label="${__('Continue with Facebook')}" title="${__('Continue with Facebook')}">${facebookMark()}<span class="screen-reader-text">${__('Continue with Facebook')}</span></a>` : ''}
                </div>${hasCodeLogin ? `<div class="sbs-portal-login-divider"><span>${__('or use your appointment details')}</span></div>` : ''}` : ''}
                ${hasCodeLogin ? `<div class="sbs-portal-auth-tabs">
                    ${cfg.emailLoginEnabled ? `<button type="button" class="sbs-portal-auth-tab ${defaultChannel === 'email' ? 'active' : ''}" data-channel="email">${__('Email me a code')}</button>` : ''}
                    ${cfg.smsLoginEnabled ? `<button type="button" class="sbs-portal-auth-tab ${defaultChannel === 'sms' ? 'active' : ''}" data-channel="sms">${__('Text me a code')}</button>` : ''}
                </div>
                <input type="${defaultChannel === 'email' ? 'email' : 'tel'}" id="sbs-portal-identifier" class="sbs-portal-input"
                       data-channel="${defaultChannel}" placeholder="${defaultChannel === 'email' ? cfg.strings.emailPlaceholder : cfg.strings.phonePlaceholder}" aria-label="${escHtml(defaultChannel === 'email' ? cfg.strings.emailPlaceholder : cfg.strings.phonePlaceholder)}" autocomplete="${defaultChannel === 'email' ? 'email' : 'tel'}">
                <button id="sbs-portal-send-otp" class="sbs-portal-btn">${cfg.strings.sendCode}</button>` : `<p class="subtitle">${__('Code sign-in is currently disabled. Please use Apple, Google, or contact the salon.')}</p>`}
                <p class="sbs-portal-msg" id="sbs-portal-phone-msg"></p>
            </div>
        `);

        $('.sbs-portal-auth-tab').on('click', function () {
            $('.sbs-portal-auth-tab').removeClass('active');
            $(this).addClass('active');
            const channel = $(this).data('channel');
            activeChannel = channel;
            $('#sbs-portal-identifier').attr({
                type: channel === 'email' ? 'email' : 'tel',
                'data-channel': channel,
                placeholder: channel === 'email' ? cfg.strings.emailPlaceholder : cfg.strings.phonePlaceholder,
                'aria-label': channel === 'email' ? cfg.strings.emailPlaceholder : cfg.strings.phonePlaceholder,
                autocomplete: channel === 'email' ? 'email' : 'tel'
            }).val('').focus();
        });

        $('#sbs-portal-identifier').on('keydown', function (e) {
            if (e.key === 'Enter') $('#sbs-portal-send-otp').trigger('click');
        });

        $('#sbs-portal-send-otp').on('click', function () {
            const $input = $('#sbs-portal-identifier');
            const identifier = $input.val().trim();
            const looksLikeEmail = /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(identifier);
            const looksLikePhone = identifier.replace(/\D/g, '').length >= 6 && identifier.indexOf('@') === -1;
            const channel = looksLikeEmail ? 'email' : (looksLikePhone && cfg.smsLoginEnabled ? 'sms' : activeChannel);
            if (!identifier) { showMsg($('#sbs-portal-phone-msg'), __('Please enter your appointment contact information.'), 'error'); return; }
            const $btn = $(this).prop('disabled', true).text(cfg.strings.sending);
            showMsg($('#sbs-portal-phone-msg'), '', '');

            ajax('yatoon_portal_send_otp', { channel, identifier, purpose: 'login' }, function (data) {
                $btn.prop('disabled', false).text(cfg.strings.sendCode);
                renderCodeStep(identifier, channel, data && data.masked_destination ? data.masked_destination : identifier, 'login');
            }, function (d) {
                $btn.prop('disabled', false).text(cfg.strings.sendCode);
                showMsg($('#sbs-portal-phone-msg'), d && d.message ? d.message : 'Error', 'error');
            });
        });
    }

    /* ══════════════════════════════════════════════════════
       RENDER: CODE ENTRY (step 2)
    ══════════════════════════════════════════════════════ */
    function renderCodeStep(identifier, channel, maskedDestination, purpose) {
        const hint = maskedDestination || identifier;
        $wrap.find('#sbs-portal-inner').html(`
            <div class="sbs-portal-card sbs-portal-login">
                ${cfg.returnUrl ? `<div class="sbs-portal-login-back-wrap"><a href="${escHtml(cfg.returnUrl)}" class="sbs-portal-login-back"><span aria-hidden="true">←</span> ${__('Back to booking')}</a></div>` : ''}
                <div class="sbs-portal-login-icon">${channel === 'sms' ? '💬' : '📧'}</div>
                <h2>${purpose === 'profile' ? __('Complete your profile') : (purpose === 'register' ? cfg.strings.registerTitle : cfg.strings.loginTitle)}</h2>
                <p class="subtitle">${purpose === 'register' ? (channel === 'sms' ? __('Enter the text message code to finish creating your account.') : __('Enter the email code to finish creating your account.')) : (channel === 'sms' ? cfg.strings.smsCodeSent : cfg.strings.emailCodeSent)}<br>
                    <small style="color:#9ca3af">${hint}</small>
                </p>
                <input type="text" id="sbs-portal-code" class="sbs-portal-input"
                       placeholder="${cfg.strings.codePlaceholder}" aria-label="${escHtml(cfg.strings.codePlaceholder)}" maxlength="6"
                       inputmode="numeric" pattern="[0-9]*" autocomplete="one-time-code">
                <button id="sbs-portal-verify" class="sbs-portal-btn">${cfg.strings.verify}</button>
                <p class="sbs-portal-msg" id="sbs-portal-code-msg"></p>
                <p style="text-align:center;margin-top:12px;">
                    <button class="sbs-portal-link" id="sbs-portal-resend">${cfg.strings.resendCode}</button>
                    &nbsp;·&nbsp;
                    <button class="sbs-portal-link" id="sbs-portal-change-phone">${purpose === 'register' ? __('Edit registration details') : __('Use another method')}</button>
                </p>
            </div>
        `);

        $('#sbs-portal-code').focus().on('keydown', function (e) {
            if (e.key === 'Enter') $('#sbs-portal-verify').trigger('click');
        });

        $('#sbs-portal-change-phone').on('click', function () { if (purpose === 'profile') { renderProfileCompletion(currentCustomer); } else { purpose === 'register' ? renderRegistrationStep() : renderPhoneStep(); } });

        $('#sbs-portal-resend').on('click', function () {
            const $btn = $(this).prop('disabled', true).text(__('Sending...'));
            ajax('yatoon_portal_send_otp', { channel, identifier, purpose }, function () {
                showMsg($('#sbs-portal-code-msg'), channel === 'sms' ? cfg.strings.smsCodeSent : cfg.strings.emailCodeSent, 'success');
                $btn.prop('disabled', false).text(cfg.strings.resendCode);
            }, function (d) {
                $btn.prop('disabled', false).text(cfg.strings.resendCode);
                showMsg($('#sbs-portal-code-msg'), d && d.message ? d.message : 'Error', 'error');
            });
        });

        $('#sbs-portal-verify').on('click', function () {
            const code = $('#sbs-portal-code').val().replace(/\D/g, '');
            if (code.length !== 6) { showMsg($('#sbs-portal-code-msg'), __('Please enter the 6-digit code.'), 'error'); return; }
            const $btn = $(this).prop('disabled', true).text(cfg.strings.verifying);

            ajax('yatoon_portal_verify_otp', { code }, function (data) {
                currentCustomer = data.customer;
                if (purpose === 'register') {
                    if (cfg.returnUrl) { window.location.assign(cfg.returnUrl); return; }
                    loadDashboard();
                    return;
                }
                if (cfg.returnUrl) {
                    window.location.assign(cfg.returnUrl);
                    return;
                }
                loadDashboard();
            }, function (d) {
                $btn.prop('disabled', false).text(cfg.strings.verify);
                showMsg($('#sbs-portal-code-msg'), d && d.message ? d.message : __('Invalid code'), 'error');
            });
        });
    }

    /* ══════════════════════════════════════════════════════
       LOAD DASHBOARD DATA
    ══════════════════════════════════════════════════════ */
    function loadDashboard() {
        renderLoading();
        ajax('yatoon_portal_get_bookings', {}, function (data) {
            allData         = data;
            currentCustomer = data.customer;
            currentTab      = data.upcoming && data.upcoming.length ? 'upcoming' : 'past';
            renderDashboard();
        }, function (d) {
            if (d && d.code === 'profile_required') { renderProfileCompletion(d.customer); return; }
            if (d && d.code === 'not_logged_in') { renderPhoneStep(); return; }
            const $inner = $wrap.find('#sbs-portal-inner').empty();
            $('<p role="alert" style="color:#991b1b;text-align:center;padding:24px;"></p>').text(d && d.message ? d.message : __('Error loading data.')).appendTo($inner);
            $('<button type="button" class="sbs-portal-btn sbs-portal-btn-primary"></button>').text(__('Try again')).on('click', loadDashboard).appendTo($inner);
        });
    }

    function renderLoading() {
        $wrap.find('#sbs-portal-inner').html('<div class="sbs-portal-loading" style="display:flex;"><span class="sbs-portal-spinner"></span></div>');
    }

    /* ══════════════════════════════════════════════════════
       RENDER: DASHBOARD
    ══════════════════════════════════════════════════════ */
    function renderDashboard() {
        const d    = allData;
        const name = d.customer.name || 'there';
        const next = d.upcoming && d.upcoming.length ? d.upcoming[0] : null;
        const loyalty = d.wallet && d.wallet.loyalty;
        const points = loyalty && loyalty.enabled ? Math.max(0, Number(loyalty.points) || 0) : null;

        const html = `
            <div class="sbs-portal-card">
                <div class="sbs-portal-header">
                    <div>
                        <h2>👋 ${__('Hi,')} ${escHtml(name.split(' ')[0])}!</h2>
                        <div class="greeting">${escHtml(d.customer.email || d.customer.phone)}</div>
                    </div>
                    <div class="sbs-portal-account-actions" aria-label="${__('Account actions')}">
                        <button id="sbs-portal-switch-account-btn" class="sbs-portal-btn-sm sbs-portal-btn-outline">↻ ${cfg.strings.switchAccount}</button>
                        <button id="sbs-portal-logout-btn" class="sbs-portal-btn-sm sbs-portal-signout-btn">${cfg.strings.logout}</button>
                    </div>
                </div>

                ${(d.customer.needs_account_link || d.customer.needs_square_link) ? `
                <div class="sbs-portal-link-account">
                    <div><strong>${__('Connect your existing appointments')}</strong><p>${__('Verify the email address or phone number used when booking. This securely connects your Apple or Google sign-in to your appointment history.')}</p></div>
                    ${(cfg.emailLoginEnabled || cfg.smsLoginEnabled) ? `<div class="sbs-portal-auth-tabs sbs-link-auth-tabs">
                        ${cfg.emailLoginEnabled ? `<button type="button" class="sbs-portal-auth-tab active" data-channel="email">${__('Email code')}</button>` : ''}
                        ${cfg.smsLoginEnabled ? `<button type="button" class="sbs-portal-auth-tab ${cfg.emailLoginEnabled ? '' : 'active'}" data-channel="sms">${__('Text code')}</button>` : ''}
                    </div><div class="sbs-portal-link-account-form"><input type="${cfg.emailLoginEnabled ? 'email' : 'tel'}" id="sbs-link-account-id" data-channel="${cfg.emailLoginEnabled ? 'email' : 'sms'}" class="sbs-portal-input" placeholder="${cfg.emailLoginEnabled ? cfg.strings.emailPlaceholder : cfg.strings.phonePlaceholder}" autocomplete="${cfg.emailLoginEnabled ? 'email' : 'tel'}"><button type="button" id="sbs-link-account-send" class="sbs-portal-btn-sm">${__('Send code')}</button></div>` : `<p>${__('Verification is unavailable. Please contact the salon to connect your appointments.')}</p>`}
                    <p class="sbs-portal-msg" id="sbs-link-square-msg"></p>
                </div>` : ''}

                <!-- Stats -->
                <div class="sbs-portal-stats">
                    <div class="sbs-portal-stat">
                        <div class="value">${d.visit_count}</div>
                        <div class="label">${cfg.strings.visits}</div>
                    </div>
                    <div class="sbs-portal-stat">
                        <div class="value">${d.upcoming.length}</div>
                        <div class="label">${__('Upcoming')}</div>
                    </div>
                    ${points !== null ? `<div class="sbs-portal-stat sbs-portal-points-stat"><div class="value">${escHtml(points)}</div><div class="label">${__('Points')}</div></div>` : ''}
                </div>

                ${next ? `
                <div class="sbs-portal-next">
                    <div>
                        <span class="sbs-portal-kicker">${__('Next appointment')}</span>
                        <strong>${escHtml(next.services)}</strong>
                        <span>${escHtml(next.date)} · ${escHtml(next.time)}</span>
                    </div>
                    <span class="sbs-status-badge ${statusClass(next.status)}">${escHtml(next.status_label)}</span>
                </div>` : ''}

                <!-- Tabs -->
                <div class="sbs-portal-tabs">
                    <button class="sbs-portal-tab ${currentTab==='upcoming'?'active':''}" data-tab="upcoming">
                        ${cfg.strings.upcoming} (${d.upcoming.length})
                    </button>
                    <button class="sbs-portal-tab ${currentTab==='past'?'active':''}" data-tab="past">
                        ${cfg.strings.past}
                    </button>
                    <button class="sbs-portal-tab ${currentTab==='wallet'?'active':''}" data-tab="wallet">
                        ${__('Wallet')}
                    </button>
                    <button class="sbs-portal-tab ${currentTab==='profile'?'active':''}" data-tab="profile">
                        ${__('Profile')}
                    </button>
                </div>

                <!-- Booking list -->
                <div id="sbs-portal-booking-list">
                    ${currentTab === 'wallet' ? renderWallet(d) : (currentTab === 'profile' ? renderProfile(d) : renderBookingList(currentTab === 'upcoming' ? d.upcoming : d.past, currentTab))}
                </div>

                <!-- Book new -->
                ${cfg.bookNewUrl ? `
                <div class="sbs-portal-book-new">
                    <a href="${escHtml(freshBookingUrl(cfg.bookNewUrl))}" class="sbs-portal-btn-sm sbs-portal-btn-outline"
                       style="display:inline-block;text-decoration:none;padding:9px 20px;">
                        ✨ ${cfg.strings.bookNew}
                    </a>
                </div>` : ''}
            </div>
        `;

        $wrap.find('#sbs-portal-inner').html(html);
        bindDashboardEvents();

        $('.sbs-link-auth-tabs .sbs-portal-auth-tab').on('click', function () {
            $('.sbs-link-auth-tabs .sbs-portal-auth-tab').removeClass('active');
            $(this).addClass('active');
            const channel = $(this).data('channel');
            $('#sbs-link-account-id').attr({ type: channel === 'email' ? 'email' : 'tel', placeholder: channel === 'email' ? cfg.strings.emailPlaceholder : cfg.strings.phonePlaceholder, autocomplete: channel === 'email' ? 'email' : 'tel' }).data('channel', channel).val('').focus();
        });

        $('#sbs-link-account-send').on('click', function () {
            const identifier = $('#sbs-link-account-id').val().trim();
            const channel = $('#sbs-link-account-id').data('channel') || 'email';
            const $btn = $(this).prop('disabled', true).text(cfg.strings.sending);
            ajax('yatoon_portal_send_otp', { channel: channel, identifier: identifier, purpose: 'link' }, function (data) {
                $btn.prop('disabled', false).text(__('Send code'));
                renderCodeStep(identifier, channel, data.masked_destination || identifier, 'link');
            }, function (d) {
                $btn.prop('disabled', false).text(__('Send code'));
                showMsg($('#sbs-link-square-msg'), d && d.message ? d.message : __('Could not send code.'), 'error');
            });
        });
    }

    function renderBookingList(bookings, tab) {
        if (!bookings.length) {
            return `<div class="sbs-portal-empty">
                <div class="icon">${tab === 'upcoming' ? '📅' : '🗓'}</div>
                ${tab === 'upcoming' ? cfg.strings.noUpcoming : cfg.strings.noPast}
            </div>`;
        }

        return bookings.map(function (b) {
            const { month, day } = parseMonth(b.date);
            const statusCls = statusClass(b.status);
            const isCancelled = b.is_cancelled;

            const rebook = cfg.bookNewUrl && (tab === 'past' || b.is_cancelled) && b.rebook && (b.rebook.services || []).length
                ? `<button type="button" class="sbs-portal-btn-sm sbs-portal-btn-outline" data-action="rebook" data-id="${escHtml(b.id)}">${cfg.strings.rebook}</button>`
                : '';
            const payNow = b.pay_url ? `<a class="sbs-portal-btn-sm sbs-portal-btn-primary" href="${escHtml(b.pay_url)}">${__('Pay now')}</a>` : '';
            const invoice = b.invoice_url ? `<a class="sbs-portal-btn-sm sbs-portal-btn-outline" href="${escHtml(b.invoice_url)}" target="_blank" rel="noopener">${__('Invoice')}</a>` : '';
            const actions = b.can_cancel || b.can_reschedule || b.can_change_service || rebook || payNow || invoice ? `
                <div class="sbs-portal-booking-actions">
                    ${payNow}
                    ${b.can_reschedule ? `<button class="sbs-portal-btn-sm" style="background:${cfg.primaryColor};color:#fff;"
                        data-action="reschedule" data-id="${escHtml(b.id)}">${cfg.strings.reschedule}</button>` : ''}
                    ${b.can_change_service ? `<button class="sbs-portal-btn-sm sbs-portal-btn-outline" data-action="change-service" data-mode="${b.change_service_mode === 'multi' ? 'multi' : 'single'}" data-id="${escHtml(b.id)}">${b.change_service_mode === 'multi' ? (cfg.strings.changeServices || cfg.strings.changeService) : cfg.strings.changeService}</button>` : ''}
                    ${b.can_cancel ? `<button class="sbs-portal-btn-sm" style="background:#fee2e2;color:#991b1b;"
                        data-action="cancel" data-id="${escHtml(b.id)}">${cfg.strings.cancel}</button>` : ''}
                    ${(cfg.aiRescheduleEnabled && (b.can_reschedule || b.can_cancel)) ? `<button type="button" class="sbs-portal-btn-sm sbs-portal-btn-outline" data-action="ai-assistant" data-id="${escHtml(b.id)}">✨ ${__('Ask')}</button>` : ''}
                    ${rebook}
                    ${invoice}
                </div>` : '';

            return `
                <div class="sbs-portal-booking ${b.is_upcoming ? 'upcoming' : 'past'} ${isCancelled ? 'cancelled' : ''}"
                     data-booking-id="${escHtml(b.id)}">
                    <div class="sbs-portal-date-badge">
                        <div class="month">${month}</div>
                        <div class="day">${day}</div>
                    </div>
                    <div class="sbs-portal-booking-info">
                        <div class="service-name">${escHtml(b.services)}</div>
                        <div class="staff-name">👤 ${escHtml(b.staff || __('Any Staff'))}</div>
                        <div class="time">⏰ ${escHtml(b.time)}</div>
                        <div class="sbs-portal-booking-meta">
                            <span class="sbs-status-badge ${statusCls}">${escHtml(b.status_label)}</span>
                            <span class="sbs-portal-mini-pill">${escHtml(b.duration_min || 0)} ${__('min')}</span>
                            <span class="sbs-portal-mini-pill">${escHtml(moneyLabel(b.price))}</span>
                            ${b.payment_label ? `<span class="sbs-portal-mini-pill">${escHtml(b.payment_label)}</span>` : ''}
                        </div>
                        ${actions}
                    </div>
                </div>`;
        }).join('');
    }

    function renderWallet(data) {
        const next = data.upcoming && data.upcoming.length ? data.upcoming[0] : null;
        const wallet = data.wallet || {};
        const gifts = wallet.gift_cards || { enabled: false, balance: cfg.zeroMoney || '-', count: 0, items: [] };
        const packages = wallet.packages || { enabled: false, remaining: 0, items: [], history: [] };
        const membership = wallet.membership || { enabled: false, items: [], history: [] };
        const loyalty = wallet.loyalty || { enabled: false, points: 0, next_reward: '', rewards: [] };
        const giftDetail = gifts.items && gifts.items.length
            ? gifts.items.map(item => `${escHtml(item.label)} ${escHtml(item.balance)}${item.expires ? ` · ${__('expires')} ${escHtml(item.expires)}` : ''}`).join('<br>')
            : (gifts.enabled ? __('No active gift cards on this account.') : __('Gift cards are not enabled by this business.'));
        const packageDetail = packages.items && packages.items.length
            ? packages.items.map(item => `${escHtml(item.name)} · ${escHtml(item.remaining)} ${Number(item.remaining) === 1 ? __('visit left') : __('visits left')}${item.expires ? ` · ${__('expires')} ${escHtml(item.expires)}` : ''}`).join('<br>')
            : (packages.enabled ? __('No active service packages.') : __('Packages are not enabled by this business.'));
        const membershipDetail = membership.items && membership.items.length
            ? membership.items.map(item => `${escHtml(item.name)}${item.expires ? ` · ${__('through')} ${escHtml(item.expires)}` : ''}`).join('<br>')
            : (membership.enabled ? __('No active membership.') : __('Memberships are not enabled by this business.'));
        const loyaltyDetail = loyalty.enabled
            ? (loyalty.next_reward ? `${__('Next reward:')} ${escHtml(loyalty.next_reward)}` : __('Your available rewards will appear here.'))
            : __('Rewards are not enabled by this business.');
        const cleanSeparator = value => String(value || '').replace(/路/g, '&middot;');
        const paymentRows = (wallet.payment_history || []).map(item => `
            <div class="sbs-portal-wallet-history-row"><div><strong>${escHtml(item.status)}</strong><br><span>${escHtml(item.date)}</span></div><strong>${escHtml(item.amount)}</strong></div>`).join('');
        const rewardRows = (loyalty.rewards || []).map(reward => `
            <div class="sbs-portal-reward-row">
                <div><strong>${escHtml(reward.name)}</strong><p>${escHtml(reward.points)} ${__('points')} &middot; ${escHtml(reward.value)} ${__('value')}</p></div>
                <button type="button" class="sbs-portal-btn-sm ${reward.eligible ? 'sbs-portal-btn-primary' : 'sbs-portal-btn-outline'}" data-action="redeem-reward" data-reward-id="${escHtml(reward.id)}" ${reward.eligible ? '' : 'disabled'}>${reward.eligible ? __('Redeem') : `${Math.max(0, Number(reward.points) - Number(loyalty.points || 0))} ${__('more')}`}</button>
            </div>`).join('');
        const packageHistory = (packages.history || []).slice(0, 8).map(item => `
            <div class="sbs-portal-wallet-history-row"><div><strong>${escHtml(item.name)}</strong><br><span>${escHtml(item.status)}${item.purchased ? ` &middot; ${escHtml(item.purchased)}` : ''}</span></div><strong>${escHtml(item.remaining)}/${escHtml(item.total)}</strong></div>`).join('');
        return `
            <section class="sbs-portal-wallet" aria-labelledby="sbs-wallet-title">
                <div class="sbs-portal-wallet-head">
                    <div>
                        <span class="sbs-portal-kicker">${__('Your salon account')}</span>
                        <h3 id="sbs-wallet-title">${__('Wallet')}</h3>
                        <p>${__('Visits, spending, gift cards, packages, and rewards in one place.')}</p>
                    </div>
                    <div class="sbs-portal-wallet-mark" aria-hidden="true">Y</div>
                </div>
                <div class="sbs-portal-wallet-grid">
                    <div><span>${__('Gift card balance')}</span><strong>${escHtml(gifts.balance || cfg.zeroMoney || '-')}</strong></div>
                    <div><span>${__('Package visits left')}</span><strong>${escHtml(packages.remaining || 0)}</strong></div>
                    <div><span>${__('Balance due')}</span><strong>${escHtml(wallet.balance_due || cfg.zeroMoney || '-')}</strong></div>
                </div>
                <div class="sbs-portal-wallet-assets">
                    <div class="sbs-portal-wallet-asset"><div><strong>${__('Gift cards')}</strong><p>${cleanSeparator(giftDetail)}</p></div><strong class="sbs-portal-wallet-asset-value">${escHtml(gifts.balance || cfg.zeroMoney || '-')}</strong></div>
                    <div class="sbs-portal-wallet-asset"><div><strong>${__('Packages')}</strong><p>${cleanSeparator(packageDetail)}</p></div><strong class="sbs-portal-wallet-asset-value">${escHtml(packages.remaining || 0)} ${__('left')}</strong></div>
                    <div class="sbs-portal-wallet-asset"><div><strong>${__('Membership')}</strong><p>${cleanSeparator(membershipDetail)}</p></div><strong class="sbs-portal-wallet-asset-value">${membership.items && membership.items.length ? __('Active') : __('None')}</strong></div>
                    <div class="sbs-portal-wallet-asset"><div><strong>${__('Rewards')}</strong><p>${loyaltyDetail}</p></div><strong class="sbs-portal-wallet-asset-value">${escHtml(loyalty.points || 0)} ${__('points')}</strong></div>
                </div>
                ${rewardRows ? `<div class="sbs-portal-rewards"><h4>${__('Available rewards')}</h4>${rewardRows}<p class="sbs-portal-reward-message" role="status" aria-live="polite"></p></div>` : ''}
                ${packageHistory ? `<div class="sbs-portal-wallet-history"><h4>${__('Package history')}</h4>${packageHistory}</div>` : ''}
                ${paymentRows ? `<div class="sbs-portal-wallet-history"><h4>${__('Payment history')}</h4>${paymentRows}</div>` : ''}
                ${next ? `<p class="sbs-portal-wallet-next"><span>${__('Next visit')}</span><strong>${escHtml(next.date)} · ${escHtml(next.time)}</strong></p>` : ''}
                ${cfg.bookNewUrl ? `<a href="${escHtml(freshBookingUrl(cfg.bookNewUrl))}" class="sbs-portal-btn sbs-portal-wallet-cta">${__('Book an appointment')}</a>` : ''}
            </section>`;
    }

    function renderProfile(data) {
        const profile = (data.wallet && data.wallet.profile) || data.customer || {};
        const gender = profile.gender || null;
        const genderField = gender ? `<label class="sbs-portal-profile-wide"><span>${escHtml(gender.label)}</span><select id="sbs-profile-gender" class="sbs-portal-input">${Object.keys(gender.options || {}).map(value => `<option value="${escHtml(value)}"${value === gender.value ? ' selected' : ''}>${escHtml(gender.options[value])}</option>`).join('')}</select><small>${escHtml(gender.help || '')}</small></label>` : '';
        return `
            <section class="sbs-portal-profile" aria-labelledby="sbs-profile-title">
                <span class="sbs-portal-kicker">${__('Verified account')}</span>
                <h3 id="sbs-profile-title">${__('Profile')}</h3>
                <p class="sbs-portal-profile-intro">${__('Keep your display name and appointment preferences up to date. Contact details stay read-only because they protect your sign-in.')}</p>
                <div class="sbs-portal-profile-grid">
                    <label><span>${__('Name')}</span><input type="text" id="sbs-profile-name" class="sbs-portal-input" maxlength="120" value="${escHtml(profile.name || '')}"></label>
                    <label><span>${__('Email')}</span><input type="email" class="sbs-portal-input" value="${escHtml(profile.email || '')}" readonly aria-readonly="true"></label>
                    <label><span>${__('Phone')}</span><input type="tel" class="sbs-portal-input" value="${escHtml(profile.phone || '')}" readonly aria-readonly="true"></label>
                    ${genderField}
                    <label class="sbs-portal-profile-wide"><span>${__('Appointment preferences')}</span><textarea id="sbs-profile-preferences" class="sbs-portal-input" rows="4" maxlength="1000" placeholder="${__('Examples: preferred shape, sensitivities, or accessibility needs')}">${escHtml(profile.preferences || '')}</textarea></label>
                </div>
                <div class="sbs-portal-profile-actions"><button type="button" id="sbs-profile-save" class="sbs-portal-btn">${__('Save profile')}</button><p id="sbs-profile-message" role="status" aria-live="polite"></p></div>
                <div class="sbs-portal-privacy-note"><strong>${__('Privacy')}</strong><p>${__('Your profile is used only to support your appointments. Sign out when using a shared device.')}</p></div>
            </section>`;
    }

    function bindDashboardEvents() {
        $(document).off('click.sbsPortalRebook', '[data-action="rebook"]').on('click.sbsPortalRebook', '[data-action="rebook"]', function () {
            const bookingId = String($(this).data('id') || '');
            const $button = $(this);
            if ($button.prop('disabled')) return;
            $button.prop('disabled', true);
            ajax('yatoon_portal_get_bookings', {}, function (data) {
                allData = data;
                const booking = [].concat(data.upcoming || [], data.past || []).find(item => String(item.id || '') === bookingId);
                const request = booking && booking.rebook;
                if (!request || !Array.isArray(request.services) || !request.services.length) {
                    $button.prop('disabled', false);
                    defaultFail({ message: __('These services are no longer available. Please choose a new service.') });
                    return;
                }
                try {
                    sessionStorage.removeItem('yatoon_booking_state');
                    sessionStorage.setItem('yatoon_rebook_request', JSON.stringify(Object.assign({}, request, { createdAt: Date.now() })));
                } catch (e) {}
                window.location.href = freshBookingUrl(cfg.bookNewUrl);
            }, function (error) { $button.prop('disabled', false); defaultFail(error); });
        });

        /* Tab switch */
        $(document).off('click.sbsPortalTab', '.sbs-portal-tab').on('click.sbsPortalTab', '.sbs-portal-tab', function () {
            currentTab = $(this).data('tab');
            $('.sbs-portal-tab').removeClass('active');
            $(this).addClass('active');
            if (currentTab === 'wallet') {
                $('#sbs-portal-booking-list').html(renderWallet(allData));
                return;
            }
            if (currentTab === 'profile') {
                $('#sbs-portal-booking-list').html(renderProfile(allData));
                return;
            }
            const bookings = currentTab === 'upcoming' ? allData.upcoming : allData.past;
            $('#sbs-portal-booking-list').html(renderBookingList(bookings, currentTab));
        });

        $(document).off('click.sbsPortalProfile', '#sbs-profile-save').on('click.sbsPortalProfile', '#sbs-profile-save', function () {
            const $button = $(this).prop('disabled', true).text(__('Saving...'));
            const $message = $('#sbs-profile-message').removeClass('success error').text('');
            ajax('yatoon_portal_update_profile', {
                name: $('#sbs-profile-name').val().trim(),
                preferences: $('#sbs-profile-preferences').val().trim(),
                gender_preference: $('#sbs-profile-gender').length ? $('#sbs-profile-gender').val() : undefined
            }, function (result) {
                if (allData.wallet) {
                    allData.wallet.profile.name = $('#sbs-profile-name').val().trim();
                    allData.wallet.profile.preferences = $('#sbs-profile-preferences').val().trim();
                    if (allData.wallet.profile.gender && $('#sbs-profile-gender').length) {
                        allData.wallet.profile.gender.value = $('#sbs-profile-gender').val();
                    }
                }
                allData.customer.name = $('#sbs-profile-name').val().trim();
                $button.prop('disabled', false).text(__('Save profile'));
                $message.addClass('success').text(result.message || __('Profile saved.'));
            }, function (error) {
                $button.prop('disabled', false).text(__('Save profile'));
                $message.addClass('error').text(error && error.message ? error.message : __('Could not save profile.'));
            });
        });

        $(document).off('click.sbsPortalReward', '[data-action="redeem-reward"]').on('click.sbsPortalReward', '[data-action="redeem-reward"]', function () {
            const $button = $(this);
            if (!window.confirm(__('Redeem points for this reward? This cannot be undone online.'))) return;
            $button.prop('disabled', true).text(__('Redeeming...'));
            ajax('yatoon_portal_redeem_reward', { reward_id: $button.data('reward-id') }, function (result) {
                $('.sbs-portal-reward-message').addClass('success').text((result.message || __('Reward redeemed.')) + ' Reference: ' + result.claim);
                setTimeout(loadDashboard, 1800);
            }, function (error) {
                $button.prop('disabled', false).text(__('Redeem'));
                $('.sbs-portal-reward-message').addClass('error').text(error && error.message ? error.message : __('Could not redeem reward.'));
            });
        });

        /* Logout */
        $(document).off('click.sbsPortalLogout', '#sbs-portal-logout-btn').on('click.sbsPortalLogout', '#sbs-portal-logout-btn', function () {
            const $button = $(this).prop('disabled', true).text(cfg.strings.sending);
            ajax('yatoon_portal_logout', {}, function () {
                finishPortalLogout(false);
            }, function (error) {
                $button.prop('disabled', false).text(cfg.strings.logout);
                defaultFail(error);
            });
        });

        $(document).off('click.sbsPortalSwitchAccount', '#sbs-portal-switch-account-btn').on('click.sbsPortalSwitchAccount', '#sbs-portal-switch-account-btn', function () {
            const $button = $(this).prop('disabled', true).text(cfg.strings.sending);
            ajax('yatoon_portal_logout', {}, function () {
                finishPortalLogout(true);
            }, function (error) {
                $button.prop('disabled', false).text('↻ ' + cfg.strings.switchAccount);
                defaultFail(error);
            });
        });

        /* Cancel */
        $(document).off('click.sbsPortalCancel', '[data-action="cancel"]').on('click.sbsPortalCancel', '[data-action="cancel"]', function () {
            const id   = $(this).data('id');
            const $btn = $(this);

            // Build confirm modal with notify checkbox
            const $modal = $(`
                <div id="yn-portal-cancel-modal" class="sbs-portal-modal-overlay">
                  <div class="sbs-portal-modal sbs-portal-cancel-modal">
                    <h3 style="margin:0 0 10px;font-size:16px;">${__('Cancel Appointment')}</h3>
                    <p style="margin:0 0 14px;color:#555;font-size:14px;">${escHtml(cfg.strings.confirmCancel)}</p>
                    <label style="display:flex;align-items:center;gap:8px;font-size:14px;margin-bottom:18px;cursor:pointer;">
                      <input type="checkbox" id="yn-portal-notify" checked style="width:16px;height:16px;">
                      ${__('Send me a confirmation email')}
                    </label>
                    <div style="display:flex;gap:10px;justify-content:flex-end;">
                      <button type="button" id="yn-pcm-no" class="sbs-portal-btn-sm sbs-portal-btn-outline">${__('Keep')}</button>
                      <button type="button" id="yn-pcm-yes" class="sbs-portal-btn-sm sbs-portal-cancel">${__('Yes, Cancel')}</button>
                    </div>
                  </div>
                </div>`);

            $('body').append($modal);
            $modal.find('#yn-pcm-no').on('click', function () { closePortalDialog($modal); });
            $modal.on('click', function (ev) { if ($(ev.target).is($modal)) closePortalDialog($modal); });

            $modal.find('#yn-pcm-yes').on('click', function () {
                const notify = $modal.find('#yn-portal-notify').is(':checked') ? 1 : 0;
                closePortalDialog($modal);
                $btn.prop('disabled', true).text(__('Cancelling...'));
                ajax('yatoon_portal_cancel_booking', { booking_id: id, notify_customer: notify }, function () {
                    loadDashboard();
                }, function (d) {
                    $btn.prop('disabled', false).text(cfg.strings.cancel);
                    alert(d && d.message ? d.message : __('Failed to cancel'));
                });
            });
            activatePortalDialog('#yn-portal-cancel-modal', '#yn-pcm-no');
        });

        /* Reschedule */
        $(document).off('click.sbsPortalReschedule', '[data-action="reschedule"]').on('click.sbsPortalReschedule', '[data-action="reschedule"]', function () {
            rescheduleBookingId = $(this).data('id');
            openRescheduleModal(rescheduleBookingId);
        });

        $(document).off('click.sbsPortalChangeService', '[data-action="change-service"]').on('click.sbsPortalChangeService', '[data-action="change-service"]', function () {
            const $btn = $(this);
            if ($btn.data('mode') !== 'multi') {
                openChangeServiceModal($btn.data('id'));
                return;
            }
            // Several services: the full service editor (one row per service, each with its add-ons and staff).
            if ($btn.prop('disabled')) return;
            const label = $btn.text();
            $btn.prop('disabled', true).text(__('Opening...'));
            ajax('yatoon_portal_manage_services_link', { booking_id: $btn.data('id') }, function (data) {
                if (data && data.url) { window.location.href = data.url; return; }
                $btn.prop('disabled', false).text(label);
                defaultFail({ message: __('This appointment cannot be changed online.') });
            }, function (d) {
                $btn.prop('disabled', false).text(label);
                defaultFail(d);
            });
        });

        $(document).off('click.sbsPortalAiAssistant', '[data-action="ai-assistant"]').on('click.sbsPortalAiAssistant', '[data-action="ai-assistant"]', function () {
            openAiAssistantModal($(this).data('id'));
        });
    }

    /* ══════════════════════════════════════════════════════
       RESCHEDULE MODAL
    ══════════════════════════════════════════════════════ */
    function getPortalBookingDates(bookingId) {
        const booking = allData && (allData.upcoming || []).find(b => String(b.id) === String(bookingId));
        const now = new Date();
        let today = '';
        const timezone = (booking && booking.timezone) || cfg.timezone;
        if (timezone) {
            try {
                const parts = new Intl.DateTimeFormat('en-US', { timeZone: timezone, year: 'numeric', month: '2-digit', day: '2-digit' }).formatToParts(now);
                const part = type => parts.find(p => p.type === type).value;
                today = `${part('year')}-${part('month')}-${part('day')}`;
            } catch (e) { /* Older browsers fall back to their local calendar day. */ }
        }
        if (!today) today = `${now.getFullYear()}-${String(now.getMonth() + 1).padStart(2, '0')}-${String(now.getDate()).padStart(2, '0')}`;
        const bookedDate = booking && booking.date_iso;
        return { today, date: /^\d{4}-\d{2}-\d{2}$/.test(bookedDate || '') && bookedDate >= today ? bookedDate : today };
    }

    function openRescheduleModal(bookingId) {
        const dates = getPortalBookingDates(bookingId);

        $('body').append(`
            <div class="sbs-portal-modal-overlay" id="sbs-reschedule-overlay">
                <div class="sbs-portal-modal">
                    <button class="sbs-portal-modal-close" id="sbs-modal-close">✕</button>
                    <h3>${cfg.strings.rescheduleTitle}</h3>
                    <input type="date" id="sbs-reschedule-date" class="sbs-portal-input"
                           value="${dates.date}" min="${dates.today}" style="margin-bottom:0;">
                    <div id="sbs-reschedule-slots" style="margin-top:14px;min-height:60px;">
                        <p style="color:#9ca3af;font-size:13px;text-align:center;">${__('Select a date to see available times.')}</p>
                    </div>
                    <div class="sbs-portal-modal-footer"><button type="button" class="sbs-portal-btn-sm sbs-portal-btn-outline" id="sbs-reschedule-back">← ${__('Back to appointments')}</button></div>
                    <label style="display:flex;align-items:center;gap:8px;font-size:13px;margin-top:12px;cursor:pointer;">
                        <input type="checkbox" id="sbs-reschedule-notify" checked style="width:15px;height:15px;">
                        ${__('Send me a confirmation email')}
                    </label>
                    <p class="sbs-portal-msg" id="sbs-reschedule-msg" style="margin-top:10px;"></p>
                </div>
            </div>
        `);

        $('#sbs-modal-close, #sbs-reschedule-back, #sbs-reschedule-overlay').on('click', function (e) {
            if (e.target.id === 'sbs-reschedule-overlay' || e.target.id === 'sbs-modal-close' || e.target.id === 'sbs-reschedule-back') {
                rescheduleSlotsRequest++;
                closePortalDialog($('#sbs-reschedule-overlay'));
            }
        });

        $('#sbs-reschedule-date').on('change', function () {
            loadRescheduleSlots(bookingId, $(this).val());
        });

        activatePortalDialog('#sbs-reschedule-overlay', '#sbs-modal-close');

        // Start at the appointment's salon-local date, without a UTC-day shift.
        loadRescheduleSlots(bookingId, dates.date);
    }

    /* ══════════════════════════════════════════════════════
       AI ASSISTANT MODAL
       One chat box, entered from the "✨ Ask" button on any
       appointment card. AI only classifies intent (reschedule vs
       cancel) and, for reschedule, a date/time preference — the
       actual availability and the cancel target always come from
       real data, and nothing changes until the customer taps Confirm.
    ══════════════════════════════════════════════════════ */
    function openAiAssistantModal(bookingId) {
        const consentText = escHtml(cfg.aiConsentText || __('I agree that this request may be sent to the AI provider configured by this site. I have not included medical, payment, or account details.'));
        $('body').append(`
            <div class="sbs-portal-modal-overlay" id="sbs-ai-assistant-overlay">
                <div class="sbs-portal-modal">
                    <button class="sbs-portal-modal-close" id="sbs-ai-modal-close">✕</button>
                    <h3>${__('What would you like to do?')}</h3>
                    <p style="color:#6b7280;font-size:13px;margin-top:-6px;">${__('Tell us in your own words — for example "next Thursday afternoon" or "please cancel it".')}</p>
                    <div class="sbs-ai-reschedule-box" id="sbs-ai-reschedule-box" style="margin-top:0;padding-top:0;border-top:none;">
                        <div class="sbs-ai-chat-log" id="sbs-ai-chat-log"></div>
                        <div class="sbs-ai-row">
                            <input type="text" id="sbs-ai-reschedule-input" class="sbs-portal-input" placeholder="${__('e.g. "next Thursday afternoon"')}">
                            <button type="button" id="sbs-ai-reschedule-send" class="sbs-portal-btn-sm">${__('Ask')}</button>
                        </div>
                        <label style="display:flex;align-items:flex-start;gap:8px;font-size:12px;line-height:1.45;margin-top:10px;cursor:pointer;">
                            <input type="checkbox" id="sbs-ai-provider-consent" style="width:15px;height:15px;margin-top:2px;flex:0 0 auto;">
                            <span>${consentText}</span>
                        </label>
                    </div>
                    <div class="sbs-portal-modal-footer"><button type="button" class="sbs-portal-btn-sm sbs-portal-btn-outline" id="sbs-ai-modal-back">← ${__('Back to appointments')}</button></div>
                    <label style="display:flex;align-items:center;gap:8px;font-size:13px;margin-top:12px;cursor:pointer;">
                        <input type="checkbox" id="sbs-reschedule-notify" checked style="width:15px;height:15px;">
                        ${__('Send me a confirmation email')}
                    </label>
                </div>
            </div>
        `);

        $('#sbs-ai-modal-close, #sbs-ai-modal-back, #sbs-ai-assistant-overlay').on('click', function (e) {
            if (e.target.id === 'sbs-ai-assistant-overlay' || e.target.id === 'sbs-ai-modal-close' || e.target.id === 'sbs-ai-modal-back') {
                closePortalDialog($('#sbs-ai-assistant-overlay'));
            }
        });

        activatePortalDialog('#sbs-ai-assistant-overlay', '#sbs-ai-modal-close');
        $('#sbs-ai-reschedule-send').on('click', function () { sendAiAssistantMessage(bookingId); });
        $('#sbs-ai-reschedule-input').on('keydown', function (e) {
            if (e.key === 'Enter') { e.preventDefault(); sendAiAssistantMessage(bookingId); }
        });
        $('#sbs-ai-reschedule-input').trigger('focus');
    }

    function appendAiChatBubble(text, who) {
        const $log = $('#sbs-ai-chat-log');
        $log.append(`<div class="sbs-ai-bubble sbs-ai-bubble-${who === 'user' ? 'user' : 'ai'}">${escHtml(text)}</div>`);
        $log.scrollTop($log[0].scrollHeight);
    }

    function sendAiAssistantMessage(bookingId) {
        const $input = $('#sbs-ai-reschedule-input');
        const message = ($input.val() || '').trim();
        if (!message) return;
        if (!$('#sbs-ai-provider-consent').is(':checked')) {
            appendAiChatBubble(__('Please agree before sending your request to the configured third-party AI provider.'), 'ai');
            return;
        }

        $input.prop('disabled', true);
        $('#sbs-ai-reschedule-send').prop('disabled', true).text(__('...'));

        const finish = function () {
            $input.prop('disabled', false);
            $('#sbs-ai-reschedule-send').prop('disabled', false).text(__('Ask'));
            $input.trigger('focus');
        };

        ajax('yatoon_ai_consent_receipt', { agreed: 1 }, function (consent) {
            const receipt = consent && consent.receipt ? consent.receipt : '';
            if (!receipt) {
                finish();
                appendAiChatBubble(__('Unable to record AI consent. Please try again.'), 'ai');
                return;
            }
            appendAiChatBubble(message, 'user');
            $input.val('');
            ajax('yatoon_portal_ai_assistant_message', { booking_id: bookingId, message, ai_consent_receipt: receipt }, function (data) {
                finish();
                if (data.privacy_notice && data.privacy_notice !== data.reply) appendAiChatBubble(data.privacy_notice, 'ai');
                if (data.reply) appendAiChatBubble(data.reply, 'ai');
                if (data.proposal) renderAiProposal(bookingId, data.proposal);
            }, function (d) {
                finish();
                if (d && d.privacy_notice) appendAiChatBubble(d.privacy_notice, 'ai');
                appendAiChatBubble(d && d.message ? d.message : __('Sorry, something went wrong.'), 'ai');
            });
        }, function (d) {
            finish();
            appendAiChatBubble(d && d.message ? d.message : __('Unable to record AI consent. Please try again.'), 'ai');
        });
    }

    function renderAiProposal(bookingId, proposal) {
        const $log = $('#sbs-ai-chat-log');

        if (proposal.type === 'cancel') {
            $log.append(`
                <div class="sbs-ai-proposal">
                    <div>${escHtml(proposal.summary)}</div>
                    <button type="button" class="sbs-portal-btn-sm" id="sbs-ai-confirm-proposal" style="width:auto;padding:6px 14px;margin-top:8px;background:#fee2e2;color:#991b1b;">${__('Yes, cancel it')}</button>
                </div>
            `);
            $log.scrollTop($log[0].scrollHeight);

            $('#sbs-ai-confirm-proposal').off('click').on('click', function () {
                const $btn = $(this).prop('disabled', true).text(__('Cancelling...'));
                ajax('yatoon_portal_cancel_booking', { booking_id: bookingId }, function () {
                    closePortalDialog($('#sbs-ai-assistant-overlay, #sbs-reschedule-overlay'));
                    loadDashboard();
                }, function (d) {
                    $btn.prop('disabled', false).text(__('Yes, cancel it'));
                    appendAiChatBubble(d && d.message ? d.message : __('Cancellation failed.'), 'ai');
                });
            });
            return;
        }

        // proposal.type === 'reschedule'
        $log.append(`
            <div class="sbs-ai-proposal">
                <div>${escHtml(proposal.date_label)} · <strong>${escHtml(proposal.display)}</strong></div>
                <button type="button" class="sbs-portal-btn-sm" id="sbs-ai-confirm-proposal" style="width:auto;padding:6px 14px;margin-top:8px;">${__('Confirm this time')}</button>
            </div>
        `);
        $log.scrollTop($log[0].scrollHeight);

        $('#sbs-ai-confirm-proposal').off('click').on('click', function () {
            const $btn = $(this).prop('disabled', true).text(__('Rescheduling...'));
            const notify = $('#sbs-reschedule-notify').is(':checked') ? 1 : 0;
            ajax('yatoon_portal_reschedule_booking', {
                booking_id:      bookingId,
                new_start_at:    proposal.start_at,
                staff_id:        (proposal.staff_ids || [])[0] || '',
                notify_customer: notify,
            }, function () {
                closePortalDialog($('#sbs-ai-assistant-overlay, #sbs-reschedule-overlay'));
                loadDashboard();
            }, function (d) {
                $btn.prop('disabled', false).text(__('Confirm this time'));
                appendAiChatBubble(d && d.message ? d.message : __('Reschedule failed.'), 'ai');
            });
        });
    }

    function loadRescheduleSlots(bookingId, date) {
        const requestId = ++rescheduleSlotsRequest;
        $('#sbs-reschedule-slots').html('<div style="text-align:center;padding:16px;"><span class="sbs-portal-spinner" style="display:inline-block;"></span></div>');

        ajax('yatoon_portal_get_reschedule_slots', { booking_id: bookingId, date }, function (data) {
            if (requestId !== rescheduleSlotsRequest || !$('#sbs-reschedule-overlay').length || String($('#sbs-reschedule-date').val() || '') !== String(date)) return;
            if (!data.slots.length) {
                $('#sbs-reschedule-slots').html(`<p style="color:#9ca3af;font-size:13px;text-align:center;padding:12px 0;">${__('No available times on this date.')}</p>`);
                return;
            }
            let html = '<div class="sbs-portal-slot-grid">';
            data.slots.forEach(function (s) {
                html += `<button type="button" class="sbs-portal-slot" data-start="${escHtml(s.start_at)}" data-staff="${escHtml((s.staff_ids||[])[0]||'')}">${escHtml(s.display)}</button>`;
            });
            html += '</div>';
            html += `<div style="margin-top:16px;text-align:right;">
                <button id="sbs-confirm-reschedule" class="sbs-portal-btn" style="width:auto;padding:10px 24px;" disabled>
                    ${__('Confirm Reschedule')}
                </button>
            </div>`;
            const $slotContainer = $('#sbs-reschedule-slots').html(html);

            // Slot selection
            let selectedStart = null, selectedStaff = null;
            $slotContainer.off('click.sbsPortalSlot', '.sbs-portal-slot').on('click.sbsPortalSlot', '.sbs-portal-slot', function () {
                $slotContainer.find('.sbs-portal-slot').removeClass('selected');
                $(this).addClass('selected');
                selectedStart = $(this).data('start');
                selectedStaff = $(this).data('staff');
                $('#sbs-confirm-reschedule').prop('disabled', false);
            });

            // Confirm
            $('#sbs-confirm-reschedule').off('click').on('click', function () {
                if (!selectedStart) return;
                const $btn = $(this).prop('disabled', true).text(__('Rescheduling...'));
                const notify = $('#sbs-reschedule-notify').is(':checked') ? 1 : 0;
                ajax('yatoon_portal_reschedule_booking', {
                    booking_id:      bookingId,
                    new_start_at:    selectedStart,
                    staff_id:        selectedStaff || '',
                    notify_customer: notify,
                }, function () {
                    closePortalDialog($('#sbs-reschedule-overlay'));
                    loadDashboard();
                }, function (d) {
                    $btn.prop('disabled', false).text(__('Confirm Reschedule'));
                    showMsg($('#sbs-reschedule-msg'), d && d.message ? d.message : __('Reschedule failed.'), 'error');
                });
            });
        }, function (d) {
            if (requestId !== rescheduleSlotsRequest || !$('#sbs-reschedule-overlay').length || String($('#sbs-reschedule-date').val() || '') !== String(date)) return;
            $('#sbs-reschedule-slots').html('<p style="color:red;font-size:13px;text-align:center;">' + escHtml(d && d.message ? d.message : __('Error loading slots')) + '</p>');
        });
    }

    function openChangeServiceModal(bookingId) {
        const optionsRequestId = ++changeServiceOptionsRequest;
        const dates = getPortalBookingDates(bookingId);
        $('body').append(`
            <div class="sbs-portal-modal-overlay" id="sbs-change-service-overlay">
                <div class="sbs-portal-modal sbs-portal-change-service-modal">
                    <button class="sbs-portal-modal-close" id="sbs-change-service-close">✕</button>
                    <h3>${cfg.strings.changeService}</h3>
                    <p class="subtitle">${__('Choose the new service first. Your existing appointment remains unchanged until final confirmation.')}</p>
                    <div id="sbs-change-service-options"><span class="sbs-portal-spinner" style="display:inline-block;"></span></div>
                    <div id="sbs-change-service-addons" class="sbs-change-service-addons" hidden></div>
                    <p class="sbs-change-square-note" id="sbs-change-service-square" role="note" hidden></p>
                    <input type="date" id="sbs-change-service-date" class="sbs-portal-input" value="${dates.date}" min="${dates.today}" disabled>
                    <div id="sbs-change-service-slots"></div>
                    <p class="sbs-portal-msg" id="sbs-change-service-msg"></p>
                    <div class="sbs-portal-modal-footer"><button type="button" class="sbs-portal-btn-sm sbs-portal-btn-outline" id="sbs-change-service-back">← ${__('Back to appointments')}</button></div>
                </div>
            </div>`);
        $('#sbs-change-service-close, #sbs-change-service-back, #sbs-change-service-overlay').on('click', function (e) {
            if (e.target.id === 'sbs-change-service-overlay' || e.target.id === 'sbs-change-service-close' || e.target.id === 'sbs-change-service-back') {
                changeServiceOptionsRequest++;
                changeServiceSlotsRequest++;
                closePortalDialog($('#sbs-change-service-overlay'));
            }
        });
        activatePortalDialog('#sbs-change-service-overlay', '#sbs-change-service-close');
        ajax('yatoon_portal_get_change_service_options', { booking_id: bookingId }, function (data) {
            if (optionsRequestId !== changeServiceOptionsRequest || !$('#sbs-change-service-overlay').length) return;
            const choices = data.choices || [];
            if (!choices.length) { $('#sbs-change-service-options').html(`<p>${__('No services are currently available for online changes.')}</p>`); return; }
            changeServiceAddons = data.addons && typeof data.addons === 'object' ? data.addons : {};
            const current = data.current || {};
            changeServiceSelection = { service: Number(current.service_id) || 0, addons: (current.addon_ids || []).map(Number) };
            changeServiceCurrent = { service: Number(current.service_id) || 0, option: Number(current.option_id) || 0, addons: (current.addon_ids || []).map(Number), labels: current.addon_labels || {} };
            const squareAddons = data.square_addons && typeof data.square_addons === 'object' ? data.square_addons : {};
            changeServiceSquare = { possible: !!squareAddons.possible, names: Array.isArray(squareAddons.names) ? squareAddons.names : [] };
            if (changeServiceSquare.possible) { $('#sbs-change-service-square').text(changeServiceSquareWarning()).removeAttr('hidden'); }
            $('#sbs-change-service-options').html(`<div class="sbs-change-service-list">${choices.map(c => `<button type="button" class="sbs-change-service-choice" data-service="${c.service_id}" data-option="${c.option_id}" data-name="${escHtml(c.name)}"><strong>${escHtml(c.name)}</strong><span>${c.duration} min · ${escHtml(c.price_label)}</span></button>`).join('')}</div>`);
            $('.sbs-change-service-choice').on('click', function () {
                $('.sbs-change-service-choice').removeClass('selected'); $(this).addClass('selected');
                const serviceId = Number($(this).data('service')) || 0;
                changeServiceSelection = { service: serviceId, addons: carryChangeServiceAddons(changeServiceSelection.service, serviceId, changeServiceSelection.addons) };
                renderChangeServiceAddons();
                $('#sbs-change-service-date').prop('disabled', false).trigger('change');
            });
            $('#sbs-change-service-date').on('change', function () { loadChangeServiceSlots(bookingId, $(this).val()); });
        }, function (d) {
            if (optionsRequestId !== changeServiceOptionsRequest || !$('#sbs-change-service-overlay').length) return;
            $('#sbs-change-service-options').html(`<p style="color:#b91c1c;">${escHtml(d && d.message ? d.message : __('Could not load services.'))}</p>`);
        });
    }

    function changeServiceSquareWarning() {
        let text = __('This appointment was booked in Square and may include add-ons chosen there. Changing the services removes them. You can choose add-ons again for the new service.');
        if (changeServiceSquare.names.length) text += ' ' + __('Add-ons that will be removed: %s.').replace('%s', changeServiceSquare.names.join(', '));
        return text;
    }

    function changeServiceSelectionChanged($choice) {
        const now = changeServiceSelection.addons.slice().sort((a, b) => a - b).join(',');
        const before = changeServiceCurrent.addons.slice().sort((a, b) => a - b).join(',');
        return Number($choice.data('service')) !== changeServiceCurrent.service || Number($choice.data('option')) !== changeServiceCurrent.option || now !== before;
    }

    function changeServiceAddonGroups(serviceId) {
        const groups = changeServiceAddons[String(serviceId)];
        return Array.isArray(groups) ? groups : [];
    }

    function changeServiceAddonMap(serviceId) {
        const map = {};
        changeServiceAddonGroups(serviceId).forEach(group => (group.addons || []).forEach(addon => { map[String(addon.id)] = addon; }));
        return map;
    }

    // Keep the customer's add-ons: the same ones for the same service, otherwise
    // add-ons with the same name on the new service, otherwise its defaults.
    // Add-ons on the booking that are no longer offered online (shown so they never vanish silently).
    function bookedOnlyAddons(serviceId) {
        const known = changeServiceAddonMap(serviceId);
        return Number(serviceId) === changeServiceCurrent.service ? changeServiceCurrent.addons.filter(id => !known[String(id)]) : [];
    }

    function carryChangeServiceAddons(fromService, toService, ids) {
        const target = changeServiceAddonMap(toService);
        const booked = bookedOnlyAddons(toService);
        if (Number(fromService) === Number(toService)) return (ids || []).filter(id => target[String(id)] || booked.indexOf(Number(id)) !== -1);
        if (Number(toService) === changeServiceCurrent.service) return changeServiceCurrent.addons.slice();
        const source = changeServiceAddonMap(fromService);
        const names = (ids || []).map(id => source[String(id)] ? String(source[String(id)].name).trim().toLowerCase() : '').filter(Boolean);
        const carried = Object.keys(target).filter(id => names.indexOf(String(target[id].name).trim().toLowerCase()) !== -1).map(Number);
        if (carried.length) return carried;
        return Object.keys(target).filter(id => target[id].default).map(Number);
    }

    function changeServiceAddonProblem() {
        let problem = '';
        changeServiceAddonGroups(changeServiceSelection.service).forEach(group => {
            const count = (group.addons || []).filter(addon => changeServiceSelection.addons.indexOf(Number(addon.id)) !== -1).length;
            const min = Math.max(group.required ? 1 : 0, Number(group.min) || 0);
            const max = Number(group.max) || 0;
            if (count < min || (max > 0 && count > max) || (group.mode === 'single' && count > 1)) problem = __('Please review the add-on choices for each service before saving.');
        });
        return problem;
    }

    function renderChangeServiceAddons() {
        const $box = $('#sbs-change-service-addons');
        const groups = changeServiceAddonGroups(changeServiceSelection.service);
        const booked = bookedOnlyAddons(changeServiceSelection.service);
        if (!groups.length && !booked.length) { changeServiceSelection.addons = []; $box.attr('hidden', true).empty(); return; }
        const bookedHtml = booked.length ? `<fieldset class="sbs-change-addon-group" data-group="__booked" data-max="0"><legend>${escHtml(__('Booked add-ons'))}</legend>${booked.map(id => `<label class="sbs-change-addon"><input type="checkbox" value="${id}" ${changeServiceSelection.addons.indexOf(id) !== -1 ? 'checked' : ''}><span>${escHtml(changeServiceCurrent.labels[String(id)] || ('#' + id))}</span><small>${escHtml(__('Not offered online'))}</small></label>`).join('')}</fieldset>` : '';
        $box.removeAttr('hidden').html(bookedHtml + groups.map((group, gi) => {
            const single = group.mode === 'single';
            const required = !!group.required || (Number(group.min) || 0) > 0;
            const max = Number(group.max) || 0;
            const hint = required ? __('Required choice') : (!single && max > 0 ? __('Up to %d').replace('%d', String(max)) : __('Optional choice'));
            const name = 'sbs-change-addon-' + gi;
            const none = single && !required ? `<label class="sbs-change-addon"><input type="radio" name="${name}" value="0" ${(group.addons || []).some(a => changeServiceSelection.addons.indexOf(Number(a.id)) !== -1) ? '' : 'checked'}><span>${__('No add-on')}</span></label>` : '';
            return `<fieldset class="sbs-change-addon-group" data-group="${escHtml(group.id)}" data-max="${max}"><legend>${escHtml(group.label || __('Add-ons'))} · ${escHtml(hint)}</legend>${none}${(group.addons || []).map(addon => {
                const minutes = Number(addon.duration) || 0;
                const meta = [addon.price_label || '', minutes > 0 ? '+' + minutes + ' ' + __('min') : ''].filter(Boolean).join(' · ');
                return `<label class="sbs-change-addon"><input type="${single ? 'radio' : 'checkbox'}" name="${name}" value="${Number(addon.id)}" ${changeServiceSelection.addons.indexOf(Number(addon.id)) !== -1 ? 'checked' : ''}><span>${escHtml(addon.name)}</span><small>${escHtml(meta)}</small></label>`;
            }).join('')}</fieldset>`;
        }).join(''));
        $box.find('input').on('change', function () {
            const $group = $(this).closest('.sbs-change-addon-group');
            const max = Number($group.data('max')) || 0;
            if (this.type === 'checkbox' && this.checked && max > 0 && $group.find('input:checked').length > max) { this.checked = false; return; }
            changeServiceSelection.addons = $box.find('input:checked').map(function () { return Number($(this).val()) || 0; }).get().filter(id => id > 0);
            if ($('.sbs-change-service-choice.selected').length) $('#sbs-change-service-date').trigger('change');
        });
    }

    function loadChangeServiceSlots(bookingId, date) {
        const $choice = $('.sbs-change-service-choice.selected');
        if (!$choice.length) return;
        const problem = changeServiceAddonProblem();
        if (problem) { $('#sbs-change-service-slots').html(`<p style="color:#b91c1c;">${escHtml(problem)}</p>`); return; }
        const payload = { booking_id: bookingId, service_id: $choice.data('service'), option_id: $choice.data('option'), addon_ids: JSON.stringify(changeServiceSelection.addons.slice().sort((a, b) => a - b)), date };
        const requestId = ++changeServiceSlotsRequest;
        $('#sbs-change-service-slots').html('<div style="text-align:center;padding:16px;"><span class="sbs-portal-spinner" style="display:inline-block;"></span></div>');
        ajax('yatoon_portal_get_change_service_slots', payload, function (data) {
            if (requestId !== changeServiceSlotsRequest || !$('#sbs-change-service-overlay').length || String($('#sbs-change-service-date').val() || '') !== String(date)) return;
            if (!data.slots || !data.slots.length) { $('#sbs-change-service-slots').html(`<p>${__('No available times on this date.')}</p>`); return; }
            $('#sbs-change-service-slots').html(`<div class="sbs-portal-slot-grid">${data.slots.map(s => `<button type="button" class="sbs-portal-slot sbs-change-service-slot" data-start="${escHtml(s.start_at)}" data-staff="${escHtml((s.staff_ids || [])[0] || '')}">${escHtml(s.display)}</button>`).join('')}</div><div class="sbs-change-service-confirm"><p>${__('Changing service recalculates the duration and price, including the add-ons you choose.')}</p><button type="button" id="sbs-change-service-confirm" class="sbs-portal-btn" disabled>${__('Confirm Service Change')}</button></div>`);
            $('.sbs-change-service-slot').on('click', function () { $('.sbs-change-service-slot').removeClass('selected'); $(this).addClass('selected'); $('#sbs-change-service-confirm').prop('disabled', false); });
            $('#sbs-change-service-confirm').on('click', function () {
                const $slot = $('.sbs-change-service-slot.selected'); if (!$slot.length) return;
                // The customer agrees first that add-ons chosen in Square go with a changed service.
                const askFirst = changeServiceSquare.possible && changeServiceSelectionChanged($choice);
                if (askFirst && !window.confirm(changeServiceSquareWarning())) return;
                const $btn = $(this).prop('disabled', true).text(__('Updating...'));
                const send = function (confirmSquare) {
                    ajax('yatoon_portal_change_booking_service', Object.assign({}, payload, { new_start_at: $slot.data('start'), staff_id: $slot.data('staff'), confirm_square_addons: confirmSquare ? 1 : 0 }), function () { closePortalDialog($('#sbs-change-service-overlay')); loadDashboard(); }, function (d) {
                        if (!confirmSquare && d && d.code === 'square_addons_confirm' && window.confirm(d.message)) { send(true); return; }
                        $btn.prop('disabled', false).text(__('Confirm Service Change'));
                        showMsg($('#sbs-change-service-msg'), d && d.message ? d.message : __('Service change failed.'), 'error');
                    });
                };
                send(askFirst);
            });
        }, function (d) {
            if (requestId !== changeServiceSlotsRequest || !$('#sbs-change-service-overlay').length || String($('#sbs-change-service-date').val() || '') !== String(date)) return;
            $('#sbs-change-service-slots').html(`<p style="color:#b91c1c;">${escHtml(d && d.message ? d.message : __('Could not load times.'))}</p>`);
        });
    }

    /* ══════════════════════════════════════════════════════
       SECURITY HELPER
    ══════════════════════════════════════════════════════ */
    function escHtml(str) {
        return String(str == null ? '' : str).replace(/[&<>"']/g, function(char) {
            return { '&':'&amp;', '<':'&lt;', '>':'&gt;', '"':'&quot;', "'":'&#39;' }[char];
        });
    }

    /* ══════════════════════════════════════════════════════
       INIT: check if already logged in
    ══════════════════════════════════════════════════════ */
    function init() {
        renderLoading();
        // Try to get bookings - if session exists, it'll succeed
        ajax('yatoon_portal_get_bookings', {}, function (data) {
            allData         = data;
            currentCustomer = data.customer;
            currentTab      = data.upcoming && data.upcoming.length ? 'upcoming' : 'past';
            renderDashboard();
        }, function (d) {
            // Not logged in or error - show phone step
            currentTab = 'upcoming';
            if (d && d.code === 'profile_required') { renderProfileCompletion(d.customer); } else if (cfg.initialRegistration) { renderRegistrationStep(); } else { renderPhoneStep(); }
        });
    }

    init();

})(jQuery);

})();
