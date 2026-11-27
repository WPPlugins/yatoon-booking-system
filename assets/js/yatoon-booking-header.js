(function ($) {
    'use strict';
    var config = window.yatoonBookingHeader || {};
    var preference = config.language || '';

    // Keep AJAX-generated slots, errors and confirmations in the visitor's language.
    $.ajaxPrefilter(function (options) {
        if (!preference || options.crossDomain) return;
        var data = options.data;
        if (window.FormData && data instanceof FormData) {
            if (/^yatoon_/.test(data.get('action') || '')) data.set('yatoon_booking_language', preference);
        } else if (typeof data === 'string') {
            if (!/(?:^|&)action=yatoon_/.test(data)) return;
            if (/(?:^|&)yatoon_booking_language=/.test(data)) return;
            options.data = data + '&yatoon_booking_language=' + encodeURIComponent(preference);
        } else if (data && typeof data === 'object' && /^yatoon_/.test(data.action || '')) {
            data.yatoon_booking_language = preference;
        }
    });

    function contrast(root) {
        var probe = document.createElement('span');
        probe.style.cssText = 'position:absolute;visibility:hidden;color:var(--primary-color,#db2777);';
        root.appendChild(probe);
        var rgb = window.getComputedStyle(probe).color.match(/[\d.]+/g);
        probe.remove();
        if (!rgb || rgb.length < 3) return;
        var channels = rgb.slice(0, 3).map(function (n) {
            n = Number(n) / 255;
            return n <= 0.04045 ? n / 12.92 : Math.pow((n + 0.055) / 1.055, 2.4);
        });
        var lum = channels[0] * 0.2126 + channels[1] * 0.7152 + channels[2] * 0.0722;
        var whiteContrast = 1.05 / (lum + 0.05);
        var darkContrast = (lum + 0.05) / (0.0092 + 0.05);
        var color = darkContrast > whiteContrast ? '#111827' : '#ffffff';
        if (root.style.getPropertyValue('--yatoon-category-contrast') !== color) {
            root.style.setProperty('--yatoon-category-contrast', color);
        }
    }

    $(function () {
        document.querySelectorAll('.sbs-booking-container').forEach(function (root) {
            contrast(root);
            new MutationObserver(function () { contrast(root); }).observe(root, {
                attributes: true, attributeFilter: ['class', 'style', 'data-yatoon-color-scheme']
            });
            var media = window.matchMedia('(prefers-color-scheme: dark)');
            if (media.addEventListener) media.addEventListener('change', function () { contrast(root); });

            // The booking flow inserts its mobile step summary dynamically. Keep
            // the merchant header ahead of it so branding and language controls
            // remain the first content inside the booking panel on phones.
            function placeMobileFlowAfterHeader() {
                var header = root.querySelector('.sbs-storefront-header');
                var flow = root.querySelector('#sbs-mobile-flow-header');
                if (!header || !flow || header.nextElementSibling === flow) return;
                header.parentNode.insertBefore(flow, header.nextSibling);
            }
            placeMobileFlowAfterHeader();
            new MutationObserver(placeMobileFlowAfterHeader).observe(root, { childList: true, subtree: true });
        });
        document.querySelectorAll('.sbs-header-language').forEach(function (form) {
            var picker = form.querySelector('.sbs-language-picker');
            if (!picker) return;
            function positionPanel() {
                if (!picker.open) return;
                var panel = picker.querySelector('.sbs-language-panel');
                panel.style.transform = '';
                var bounds = panel.getBoundingClientRect();
                var shift = Math.max(0, 16 - bounds.left) - Math.max(0, bounds.right - document.documentElement.clientWidth + 16);
                if (shift) panel.style.transform = 'translateX(' + shift + 'px)';
            }
            window.addEventListener('resize', positionPanel);
            picker.addEventListener('toggle', function () {
                if (!picker.open) return;
                positionPanel();
                document.querySelectorAll('.sbs-language-picker[open]').forEach(function (other) {
                    if (other !== picker) other.open = false;
                });
            });
            form.addEventListener('submit', function (event) {
                var choice = event.submitter;
                if (!choice || choice.name !== 'yatoon_booking_language') return;
                if (choice.value === picker.dataset.currentLanguage) {
                    event.preventDefault();
                    picker.open = false;
                    picker.querySelector('summary').focus();
                    return;
                }
                // Persist the current draft before the language form reloads the page.
                var booking = window._sbsFormInstance;
                if (booking && typeof booking._saveSession === 'function') booking._saveSession();
            });
        });
        document.addEventListener('click', function (event) {
            document.querySelectorAll('.sbs-language-picker[open]').forEach(function (picker) {
                if (!picker.contains(event.target)) picker.open = false;
            });
        });
        document.addEventListener('keydown', function (event) {
            if (event.key !== 'Escape') return;
            document.querySelectorAll('.sbs-language-picker[open]').forEach(function (picker) {
                var hadFocus = picker.contains(document.activeElement);
                picker.open = false;
                if (hadFocus) { picker.querySelector('summary').focus(); event.preventDefault(); }
            });
        });
        document.addEventListener('click', function (event) {
            var openButton = event.target.closest && event.target.closest('[data-yatoon-account-open]');
            if (openButton) {
                var dialog = document.getElementById('sbs-booking-account-dialog');
                var root = openButton.closest('.sbs-booking-container');
                if (!dialog) return;
                if (root) {
                    var theme = window.getComputedStyle(root);
                    function copyTheme(target, source, fallback) { var value = theme.getPropertyValue(source).trim() || fallback; if (value) dialog.style.setProperty(target, value); }
                    copyTheme('--portal-primary', '--primary-color', '#c45a16');
                    copyTheme('--portal-bg', '--y4-surface', '#fff');
                    copyTheme('--portal-border', '--y4-border', '#e5e7eb');
                    copyTheme('--portal-muted', '--y4-muted', '#6b7280');
                    copyTheme('--portal-text', '--y4-text', '#1a1a1a');
                }
                if (dialog.showModal) dialog.showModal(); else dialog.setAttribute('open', 'open');
                var close = dialog.querySelector('[data-yatoon-account-close]'); if (close) close.focus();
                return;
            }
            var closeButton = event.target.closest && event.target.closest('[data-yatoon-account-close]');
            if (closeButton) { var closeDialog = closeButton.closest('dialog'); if (closeDialog && closeDialog.close) closeDialog.close(); return; }
            var accountDialog = event.target.closest && event.target.closest('#sbs-booking-account-dialog');
            if (accountDialog && event.target === accountDialog && accountDialog.close) accountDialog.close();
        });
        document.addEventListener('keydown', function (event) {
            if (event.key === 'Escape') document.querySelectorAll('.sbs-booking-account-dialog[open]').forEach(function (dialog) { if (dialog.close) dialog.close(); });
        });
        var openAccountAfterLogin = false, openSigninAfterSwitch = false;
        try {
            openAccountAfterLogin = window.sessionStorage.getItem('yatoonOpenAccountAfterLogin') === '1';
            openSigninAfterSwitch = window.sessionStorage.getItem('yatoonOpenSignInAfterLogout') === '1';
            window.sessionStorage.removeItem('yatoonOpenAccountAfterLogin');
            window.sessionStorage.removeItem('yatoonOpenSignInAfterLogout');
        } catch (e) {}
        var url = new URL(window.location.href), oauthSuccess = ['yatoon_google_login','yatoon_facebook_login','yatoon_apple_login'].some(function (key) { return url.searchParams.get(key) === 'success'; });
        if (oauthSuccess) {
            ['yatoon_google_login','yatoon_facebook_login','yatoon_apple_login','yatoon_customer_handoff'].forEach(function (key) { url.searchParams.delete(key); });
            window.history.replaceState({}, '', url.toString());
        }
        // Someone who signs in part-way through a booking (for example to save a
        // card) goes back to their booking, not to the account dialog.
        var bookingInProgress = false;
        try {
            var draft = JSON.parse(window.sessionStorage.getItem('yatoon_booking_state') || 'null');
            bookingInProgress = !!(draft && Number(draft.currentStep) > 1);
        } catch (e) {}
        if ((openAccountAfterLogin || oauthSuccess) && !bookingInProgress) {
            window.setTimeout(function () { var button = document.querySelector('[data-yatoon-account-open]'); if (button) button.click(); }, 80);
        } else if (openSigninAfterSwitch) {
            window.setTimeout(function () { var button = document.querySelector('.sbs-signin-trigger'); if (button) button.click(); }, 80);
        }
    });
})(jQuery);
