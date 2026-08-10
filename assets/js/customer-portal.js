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

    /* ── Helpers ──────────────────────────────────────────── */
    function ajax(action, data, done, fail) {
        $.post(cfg.ajaxurl, Object.assign({ action, nonce: cfg.nonce }, data))
            .done(function (r) {
                if (r.success) done(r.data);
                else (fail || defaultFail)(r.data);
            })
            .fail(function () { (fail || defaultFail)({ message: __('Request failed') }); });
    }

    function defaultFail(d) {
        showMsg($wrap.find('.sbs-portal-msg'), d && d.message ? d.message : __('Something went wrong.'), 'error');
    }

    function showMsg($el, msg, type) {
        $el.text(msg).removeClass('success error').addClass(type || '');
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
            confirmed: 'confirmed', pending: 'pending', completed: 'confirmed',
            cancelled: 'cancelled', no_show: 'no_show'
        };
        return 'sbs-status-' + (map[status] || 'pending');
    }

    function moneyLabel(value) {
        return value || '-';
    }

    /* ══════════════════════════════════════════════════════
       RENDER: LOGIN FORM (step 1 - phone)
    ══════════════════════════════════════════════════════ */
    function renderPhoneStep() {
        $wrap.find('#sbs-portal-inner').html(`
            <div class="sbs-portal-card sbs-portal-login">
                <div class="sbs-portal-login-icon">💅</div>
                <h2>${cfg.strings.loginTitle}</h2>
                ${cfg.strings.loginBrand ? `<p class="brand-subtitle">${escHtml(cfg.strings.loginBrand)}</p>` : ''}
                <p class="subtitle">${cfg.strings.loginSubtitle}</p>
                <input type="tel" id="sbs-portal-phone" class="sbs-portal-input"
                       placeholder="${cfg.strings.phonePlaceholder}" autocomplete="tel" inputmode="numeric">
                <button id="sbs-portal-send-otp" class="sbs-portal-btn">${cfg.strings.sendCode}</button>
                <p class="sbs-portal-msg" id="sbs-portal-phone-msg"></p>
            </div>
        `);

        $('#sbs-portal-phone').on('keydown', function (e) {
            if (e.key === 'Enter') $('#sbs-portal-send-otp').trigger('click');
        });

        $('#sbs-portal-send-otp').on('click', function () {
            const phone = $('#sbs-portal-phone').val().trim().replace(/\D/g, '');
            if (!phone || phone.length < 10) { showMsg($('#sbs-portal-phone-msg'), __('Please enter a valid phone number.'), 'error'); return; }
            const $btn = $(this).prop('disabled', true).text(cfg.strings.sending);
            showMsg($('#sbs-portal-phone-msg'), '', '');

            ajax('yatoon_portal_send_otp', { phone }, function (data) {
                $btn.prop('disabled', false).text(cfg.strings.sendCode);
                renderCodeStep(phone, data && data.masked_email ? data.masked_email : null);
            }, function (d) {
                $btn.prop('disabled', false).text(cfg.strings.sendCode);
                showMsg($('#sbs-portal-phone-msg'), d && d.message ? d.message : 'Error', 'error');
            });
        });
    }

    /* ══════════════════════════════════════════════════════
       RENDER: CODE ENTRY (step 2)
    ══════════════════════════════════════════════════════ */
    function renderCodeStep(phone, maskedEmail) {
        const hint = maskedEmail ? maskedEmail : phone;
        $wrap.find('#sbs-portal-inner').html(`
            <div class="sbs-portal-card sbs-portal-login">
                <div class="sbs-portal-login-icon">📧</div>
                <h2>${cfg.strings.loginTitle}</h2>
                <p class="subtitle">${cfg.strings.codeSent}<br>
                    <small style="color:#9ca3af">${hint}</small>
                </p>
                <input type="text" id="sbs-portal-code" class="sbs-portal-input"
                       placeholder="${cfg.strings.codePlaceholder}" maxlength="6"
                       inputmode="numeric" pattern="[0-9]*" autocomplete="one-time-code">
                <button id="sbs-portal-verify" class="sbs-portal-btn">${cfg.strings.verify}</button>
                <p class="sbs-portal-msg" id="sbs-portal-code-msg"></p>
                <p style="text-align:center;margin-top:12px;">
                    <button class="sbs-portal-link" id="sbs-portal-resend">${cfg.strings.resendCode}</button>
                    &nbsp;·&nbsp;
                    <button class="sbs-portal-link" id="sbs-portal-change-phone">${cfg.strings.changePhone}</button>
                </p>
            </div>
        `);

        $('#sbs-portal-code').focus().on('keydown', function (e) {
            if (e.key === 'Enter') $('#sbs-portal-verify').trigger('click');
        });

        $('#sbs-portal-change-phone').on('click', renderPhoneStep);

        $('#sbs-portal-resend').on('click', function () {
            const $btn = $(this).prop('disabled', true).text(__('Sending...'));
            ajax('yatoon_portal_send_otp', { phone }, function () {
                showMsg($('#sbs-portal-code-msg'), cfg.strings.codeSent, 'success');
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
            if (d && d.code === 'not_logged_in') { renderPhoneStep(); return; }
            $wrap.find('#sbs-portal-inner').html('<p style="color:red;text-align:center;padding:24px;">' + (d && d.message ? d.message : __('Error loading data.')) + '</p>');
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

        const html = `
            <div class="sbs-portal-card">
                <div class="sbs-portal-header">
                    <div>
                        <h2>👋 Hi, ${escHtml(name.split(' ')[0])}!</h2>
                        <div class="greeting">${escHtml(d.customer.email || d.customer.phone)}</div>
                    </div>
                    <button id="sbs-portal-logout-btn" class="sbs-portal-btn-sm sbs-portal-btn-outline"
                            style="color:#6b7280;border-color:#d1d5db;">
                        ${cfg.strings.logout}
                    </button>
                </div>

                <!-- Stats -->
                <div class="sbs-portal-stats">
                    <div class="sbs-portal-stat">
                        <div class="value">${d.visit_count}</div>
                        <div class="label">${cfg.strings.visits}</div>
                    </div>
                    <div class="sbs-portal-stat">
                        <div class="value">${d.upcoming.length}</div>
                        <div class="label">Upcoming</div>
                    </div>
                    <div class="sbs-portal-stat">
                        <div class="value">${escHtml(d.total_spent || '$0.00')}</div>
                        <div class="label">${cfg.strings.totalSpent}</div>
                    </div>
                </div>

                ${next ? `
                <div class="sbs-portal-next">
                    <div>
                        <span class="sbs-portal-kicker">Next appointment</span>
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
                        Wallet
                    </button>
                    <button class="sbs-portal-tab ${currentTab==='profile'?'active':''}" data-tab="profile">
                        Profile
                    </button>
                </div>

                <!-- Booking list -->
                <div id="sbs-portal-booking-list">
                    ${currentTab === 'wallet' ? renderWallet(d) : (currentTab === 'profile' ? renderProfile(d) : renderBookingList(currentTab === 'upcoming' ? d.upcoming : d.past, currentTab))}
                </div>

                <!-- Book new -->
                ${cfg.bookNewUrl ? `
                <div class="sbs-portal-book-new">
                    <a href="${cfg.bookNewUrl}" class="sbs-portal-btn-sm sbs-portal-btn-outline"
                       style="display:inline-block;text-decoration:none;padding:9px 20px;">
                        ✨ ${cfg.strings.bookNew}
                    </a>
                </div>` : ''}
            </div>
        `;

        $wrap.find('#sbs-portal-inner').html(html);
        bindDashboardEvents();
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

            const rebook = cfg.bookNewUrl && tab === 'past' ? `<a class="sbs-portal-btn-sm sbs-portal-btn-outline" href="${cfg.bookNewUrl}" style="text-decoration:none;">${cfg.strings.rebook}</a>` : '';
            const payNow = b.pay_url ? `<a class="sbs-portal-btn-sm sbs-portal-btn-primary" href="${escHtml(b.pay_url)}">Pay now</a>` : '';
            const invoice = b.invoice_url ? `<a class="sbs-portal-btn-sm sbs-portal-btn-outline" href="${escHtml(b.invoice_url)}" target="_blank" rel="noopener">Invoice</a>` : '';
            const actions = b.can_cancel || b.can_reschedule || rebook || payNow || invoice ? `
                <div class="sbs-portal-booking-actions">
                    ${payNow}
                    ${b.can_reschedule ? `<button class="sbs-portal-btn-sm" style="background:${cfg.primaryColor};color:#fff;"
                        data-action="reschedule" data-id="${b.id}">${cfg.strings.reschedule}</button>` : ''}
                    ${b.can_cancel ? `<button class="sbs-portal-btn-sm" style="background:#fee2e2;color:#991b1b;"
                        data-action="cancel" data-id="${b.id}">${cfg.strings.cancel}</button>` : ''}
                    ${rebook}
                    ${invoice}
                </div>` : '';

            return `
                <div class="sbs-portal-booking ${b.is_upcoming ? 'upcoming' : 'past'} ${isCancelled ? 'cancelled' : ''}"
                     data-booking-id="${b.id}">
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
                            <span class="sbs-portal-mini-pill">${escHtml(b.duration_min || 0)} min</span>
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
        const gifts = wallet.gift_cards || { enabled: false, balance: '$0.00', count: 0, items: [] };
        const packages = wallet.packages || { enabled: false, remaining: 0, items: [], history: [] };
        const membership = wallet.membership || { enabled: false, items: [], history: [] };
        const loyalty = wallet.loyalty || { enabled: false, points: 0, next_reward: '', rewards: [] };
        const giftDetail = gifts.items && gifts.items.length
            ? gifts.items.map(item => `${escHtml(item.label)} ${escHtml(item.balance)}${item.expires ? ` · expires ${escHtml(item.expires)}` : ''}`).join('<br>')
            : (gifts.enabled ? __('No active gift cards on this account.') : __('Gift cards are not enabled by this business.'));
        const packageDetail = packages.items && packages.items.length
            ? packages.items.map(item => `${escHtml(item.name)} · ${escHtml(item.remaining)} visit${Number(item.remaining) === 1 ? '' : 's'} left${item.expires ? ` · expires ${escHtml(item.expires)}` : ''}`).join('<br>')
            : (packages.enabled ? __('No active service packages.') : __('Packages are not enabled by this business.'));
        const membershipDetail = membership.items && membership.items.length
            ? membership.items.map(item => `${escHtml(item.name)}${item.expires ? ` · through ${escHtml(item.expires)}` : ''}`).join('<br>')
            : (membership.enabled ? __('No active membership.') : __('Memberships are not enabled by this business.'));
        const loyaltyDetail = loyalty.enabled
            ? (loyalty.next_reward ? `Next reward: ${escHtml(loyalty.next_reward)}` : __('Your available rewards will appear here.'))
            : __('Rewards are not enabled by this business.');
        const cleanSeparator = value => String(value || '').replace(/路/g, '&middot;');
        const paymentRows = (wallet.payment_history || []).map(item => `
            <div class="sbs-portal-wallet-history-row"><div><strong>${escHtml(item.status)}</strong><br><span>${escHtml(item.date)}</span></div><strong>${escHtml(item.amount)}</strong></div>`).join('');
        const rewardRows = (loyalty.rewards || []).map(reward => `
            <div class="sbs-portal-reward-row">
                <div><strong>${escHtml(reward.name)}</strong><p>${escHtml(reward.points)} points &middot; ${escHtml(reward.value)} value</p></div>
                <button type="button" class="sbs-portal-btn-sm ${reward.eligible ? 'sbs-portal-btn-primary' : 'sbs-portal-btn-outline'}" data-action="redeem-reward" data-reward-id="${escHtml(reward.id)}" ${reward.eligible ? '' : 'disabled'}>${reward.eligible ? __('Redeem') : `${Math.max(0, Number(reward.points) - Number(loyalty.points || 0))} more`}</button>
            </div>`).join('');
        const packageHistory = (packages.history || []).slice(0, 8).map(item => `
            <div class="sbs-portal-wallet-history-row"><div><strong>${escHtml(item.name)}</strong><br><span>${escHtml(item.status)}${item.purchased ? ` &middot; ${escHtml(item.purchased)}` : ''}</span></div><strong>${escHtml(item.remaining)}/${escHtml(item.total)}</strong></div>`).join('');
        return `
            <section class="sbs-portal-wallet" aria-labelledby="sbs-wallet-title">
                <div class="sbs-portal-wallet-head">
                    <div>
                        <span class="sbs-portal-kicker">Your salon account</span>
                        <h3 id="sbs-wallet-title">Wallet</h3>
                        <p>Visits, spending, gift cards, packages, and rewards in one place.</p>
                    </div>
                    <div class="sbs-portal-wallet-mark" aria-hidden="true">Y</div>
                </div>
                <div class="sbs-portal-wallet-grid">
                    <div><span>Gift card balance</span><strong>${escHtml(gifts.balance || '$0.00')}</strong></div>
                    <div><span>Package visits left</span><strong>${escHtml(packages.remaining || 0)}</strong></div>
                    <div><span>Balance due</span><strong>${escHtml(wallet.balance_due || '$0.00')}</strong></div>
                </div>
                <div class="sbs-portal-wallet-assets">
                    <div class="sbs-portal-wallet-asset"><div><strong>Gift cards</strong><p>${cleanSeparator(giftDetail)}</p></div><strong class="sbs-portal-wallet-asset-value">${escHtml(gifts.balance || '$0.00')}</strong></div>
                    <div class="sbs-portal-wallet-asset"><div><strong>Packages</strong><p>${cleanSeparator(packageDetail)}</p></div><strong class="sbs-portal-wallet-asset-value">${escHtml(packages.remaining || 0)} left</strong></div>
                    <div class="sbs-portal-wallet-asset"><div><strong>Membership</strong><p>${cleanSeparator(membershipDetail)}</p></div><strong class="sbs-portal-wallet-asset-value">${membership.items && membership.items.length ? __('Active') : 'None'}</strong></div>
                    <div class="sbs-portal-wallet-asset"><div><strong>Rewards</strong><p>${loyaltyDetail}</p></div><strong class="sbs-portal-wallet-asset-value">${escHtml(loyalty.points || 0)} points</strong></div>
                </div>
                ${rewardRows ? `<div class="sbs-portal-rewards"><h4>Available rewards</h4>${rewardRows}<p class="sbs-portal-reward-message" role="status" aria-live="polite"></p></div>` : ''}
                <div class="sbs-portal-wallet-note"><span aria-hidden="true">&#10003;</span><div><strong>${escHtml(data.total_spent || '$0.00')} spent across ${escHtml(data.visit_count || 0)} completed visit${Number(data.visit_count) === 1 ? '' : 's'}</strong><p>Balances and benefits are read from your verified salon account.</p></div></div>
                ${packageHistory ? `<div class="sbs-portal-wallet-history"><h4>Package history</h4>${packageHistory}</div>` : ''}
                ${paymentRows ? `<div class="sbs-portal-wallet-history"><h4>Payment history</h4>${paymentRows}</div>` : ''}
                ${next ? `<p class="sbs-portal-wallet-next"><span>Next visit</span><strong>${escHtml(next.date)} · ${escHtml(next.time)}</strong></p>` : ''}
                ${cfg.bookNewUrl ? `<a href="${cfg.bookNewUrl}" class="sbs-portal-btn sbs-portal-wallet-cta">Book an appointment</a>` : ''}
            </section>`;
    }

    function renderProfile(data) {
        const profile = (data.wallet && data.wallet.profile) || data.customer || {};
        return `
            <section class="sbs-portal-profile" aria-labelledby="sbs-profile-title">
                <span class="sbs-portal-kicker">Verified account</span>
                <h3 id="sbs-profile-title">Profile</h3>
                <p class="sbs-portal-profile-intro">Keep your display name and appointment preferences up to date. Contact details stay read-only because they protect your sign-in.</p>
                <div class="sbs-portal-profile-grid">
                    <label><span>Name</span><input type="text" id="sbs-profile-name" class="sbs-portal-input" maxlength="120" value="${escHtml(profile.name || '')}"></label>
                    <label><span>Email</span><input type="email" class="sbs-portal-input" value="${escHtml(profile.email || '')}" readonly aria-readonly="true"></label>
                    <label><span>Phone</span><input type="tel" class="sbs-portal-input" value="${escHtml(profile.phone || '')}" readonly aria-readonly="true"></label>
                    <label class="sbs-portal-profile-wide"><span>Appointment preferences</span><textarea id="sbs-profile-preferences" class="sbs-portal-input" rows="4" maxlength="1000" placeholder="Examples: preferred shape, sensitivities, or accessibility needs">${escHtml(profile.preferences || '')}</textarea></label>
                </div>
                <div class="sbs-portal-profile-actions"><button type="button" id="sbs-profile-save" class="sbs-portal-btn">Save profile</button><p id="sbs-profile-message" role="status" aria-live="polite"></p></div>
                <div class="sbs-portal-privacy-note"><strong>Privacy</strong><p>Your profile is used only to support your appointments. Sign out when using a shared device.</p></div>
            </section>`;
    }

    function bindDashboardEvents() {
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
                preferences: $('#sbs-profile-preferences').val().trim()
            }, function (result) {
                if (allData.wallet) {
                    allData.wallet.profile.name = $('#sbs-profile-name').val().trim();
                    allData.wallet.profile.preferences = $('#sbs-profile-preferences').val().trim();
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
        $('#sbs-portal-logout-btn').off('click.sbsPortal').on('click.sbsPortal', function () {
            ajax('yatoon_portal_logout', {}, function () {
                currentCustomer = null;
                allData = null;
                currentTab = 'upcoming';
                renderPhoneStep();
            });
        });

        /* Cancel */
        $(document).off('click.sbsPortalCancel', '[data-action="cancel"]').on('click.sbsPortalCancel', '[data-action="cancel"]', function () {
            const id   = $(this).data('id');
            const $btn = $(this);

            // Build confirm modal with notify checkbox
            const $modal = $(`
                <div id="yn-portal-cancel-modal" style="position:fixed;inset:0;background:rgba(0,0,0,.5);z-index:99999;display:flex;align-items:center;justify-content:center;">
                  <div style="background:#fff;border-radius:10px;padding:28px 30px;max-width:340px;width:90%;box-shadow:0 8px 32px rgba(0,0,0,.2);">
                    <h3 style="margin:0 0 10px;font-size:16px;">Cancel Appointment</h3>
                    <p style="margin:0 0 14px;color:#555;font-size:14px;">${escHtml(cfg.strings.confirmCancel)}</p>
                    <label style="display:flex;align-items:center;gap:8px;font-size:14px;margin-bottom:18px;cursor:pointer;">
                      <input type="checkbox" id="yn-portal-notify" checked style="width:16px;height:16px;">
                      Send me a confirmation email
                    </label>
                    <div style="display:flex;gap:10px;justify-content:flex-end;">
                      <button id="yn-pcm-no"  style="padding:8px 16px;border:1px solid #ccc;border-radius:6px;background:#f5f5f5;cursor:pointer;">Keep</button>
                      <button id="yn-pcm-yes" style="padding:8px 16px;border:none;border-radius:6px;background:#e53e3e;color:#fff;cursor:pointer;">Yes, Cancel</button>
                    </div>
                  </div>
                </div>`);

            $('body').append($modal);
            $modal.find('#yn-pcm-no').on('click', function () { $modal.remove(); });
            $modal.on('click', function (ev) { if ($(ev.target).is($modal)) $modal.remove(); });

            $modal.find('#yn-pcm-yes').on('click', function () {
                const notify = $modal.find('#yn-portal-notify').is(':checked') ? 1 : 0;
                $modal.remove();
                $btn.prop('disabled', true).text(__('Cancelling...'));
                ajax('yatoon_portal_cancel_booking', { booking_id: id, notify_customer: notify }, function () {
                    loadDashboard();
                }, function (d) {
                    $btn.prop('disabled', false).text(cfg.strings.cancel);
                    alert(d && d.message ? d.message : __('Failed to cancel'));
                });
            });
        });

        /* Reschedule */
        $(document).off('click.sbsPortalReschedule', '[data-action="reschedule"]').on('click.sbsPortalReschedule', '[data-action="reschedule"]', function () {
            rescheduleBookingId = $(this).data('id');
            openRescheduleModal(rescheduleBookingId);
        });
    }

    /* ══════════════════════════════════════════════════════
       RESCHEDULE MODAL
    ══════════════════════════════════════════════════════ */
    function openRescheduleModal(bookingId) {
        const today = new Date();
        const todayStr = today.toISOString().split('T')[0];

        $('body').append(`
            <div class="sbs-portal-modal-overlay" id="sbs-reschedule-overlay">
                <div class="sbs-portal-modal">
                    <button class="sbs-portal-modal-close" id="sbs-modal-close">✕</button>
                    <h3>${cfg.strings.rescheduleTitle}</h3>
                    <input type="date" id="sbs-reschedule-date" class="sbs-portal-input"
                           value="${todayStr}" min="${todayStr}" style="margin-bottom:0;">
                    <div id="sbs-reschedule-slots" style="margin-top:14px;min-height:60px;">
                        <p style="color:#9ca3af;font-size:13px;text-align:center;">Select a date to see available times.</p>
                    </div>
                    <label style="display:flex;align-items:center;gap:8px;font-size:13px;margin-top:12px;cursor:pointer;">
                        <input type="checkbox" id="sbs-reschedule-notify" checked style="width:15px;height:15px;">
                        Send me a confirmation email
                    </label>
                    <p class="sbs-portal-msg" id="sbs-reschedule-msg" style="margin-top:10px;"></p>
                </div>
            </div>
        `);

        $('#sbs-modal-close, #sbs-reschedule-overlay').on('click', function (e) {
            if (e.target.id === 'sbs-reschedule-overlay' || e.target.id === 'sbs-modal-close') {
                $('#sbs-reschedule-overlay').remove();
            }
        });

        $('#sbs-reschedule-date').on('change', function () {
            loadRescheduleSlots(bookingId, $(this).val());
        });

        // Load today's slots immediately
        loadRescheduleSlots(bookingId, todayStr);
    }

    function loadRescheduleSlots(bookingId, date) {
        $('#sbs-reschedule-slots').html('<div style="text-align:center;padding:16px;"><span class="sbs-portal-spinner" style="display:inline-block;"></span></div>');

        ajax('yatoon_portal_get_reschedule_slots', { booking_id: bookingId, date }, function (data) {
            if (!data.slots.length) {
                $('#sbs-reschedule-slots').html('<p style="color:#9ca3af;font-size:13px;text-align:center;padding:12px 0;">No available times on this date.</p>');
                return;
            }
            let html = '<div class="sbs-portal-slot-grid">';
            data.slots.forEach(function (s) {
                html += `<div class="sbs-portal-slot" data-start="${s.start_at}" data-staff="${(s.staff_ids||[])[0]||''}">${s.display}</div>`;
            });
            html += '</div>';
            html += `<div style="margin-top:16px;text-align:right;">
                <button id="sbs-confirm-reschedule" class="sbs-portal-btn" style="width:auto;padding:10px 24px;" disabled>
                    Confirm Reschedule
                </button>
            </div>`;
            $('#sbs-reschedule-slots').html(html);

            // Slot selection
            let selectedStart = null, selectedStaff = null;
            $(document).on('click', '.sbs-portal-slot', function () {
                $('.sbs-portal-slot').removeClass('selected');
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
                    $('#sbs-reschedule-overlay').remove();
                    loadDashboard();
                }, function (d) {
                    $btn.prop('disabled', false).text(__('Confirm Reschedule'));
                    showMsg($('#sbs-reschedule-msg'), d && d.message ? d.message : __('Reschedule failed.'), 'error');
                });
            });
        }, function (d) {
            $('#sbs-reschedule-slots').html('<p style="color:red;font-size:13px;text-align:center;">' + (d && d.message ? d.message : __('Error loading slots')) + '</p>');
        });
    }

    /* ══════════════════════════════════════════════════════
       SECURITY HELPER
    ══════════════════════════════════════════════════════ */
    function escHtml(str) {
        return String(str || '').replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;');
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
            renderPhoneStep();
        });
    }

    init();

})(jQuery);

})();
