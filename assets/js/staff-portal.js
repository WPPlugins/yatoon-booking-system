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
var _n = (function () {
    var d = 'yatoon-booking-system';
    if (typeof window !== 'undefined' && window.wp && window.wp.i18n && typeof window.wp.i18n._n === 'function') {
        return function (one, many, n) { return window.wp.i18n._n(one, many, n, d); };
    }
    return function (one, many, n) { return Number(n) === 1 ? one : many; };
})();

/**
 * Yatoon Staff Portal - Frontend JS
 * PIN login -> schedule view -> booking detail sheet
 */
(function () {
    'use strict';

    /* Calendar dates are wall dates, never UTC slices of local midnight. */
    function dateIso(date) {
        return date.getFullYear() + '-' + String(date.getMonth() + 1).padStart(2, '0') + '-' + String(date.getDate()).padStart(2, '0');
    }

    function businessDateIso() {
        const config = window.yspData || {};
        if (config.timeZone) {
            try {
                const parts = new Intl.DateTimeFormat('en-US', { timeZone: config.timeZone, year: 'numeric', month: '2-digit', day: '2-digit' }).formatToParts(new Date());
                const values = Object.fromEntries(parts.map(part => [part.type, part.value]));
                return values.year + '-' + values.month + '-' + values.day;
            } catch (error) {}
        }
        if (Number.isFinite(config.utcOffsetMinutes)) {
            const date = new Date(Date.now() + config.utcOffsetMinutes * 60000);
            return date.getUTCFullYear() + '-' + String(date.getUTCMonth() + 1).padStart(2, '0') + '-' + String(date.getUTCDate()).padStart(2, '0');
        }
        return /^\d{4}-\d{2}-\d{2}$/.test(config.businessToday || '') ? config.businessToday : dateIso(new Date());
    }

    function businessWallDate(value) {
        const date = new Date(value);
        if (!yspData.timeZone || Number.isNaN(date.getTime())) return date;
        try {
            const parts = new Intl.DateTimeFormat('en-US', { timeZone: yspData.timeZone, year: 'numeric', month: '2-digit', day: '2-digit', hour: '2-digit', minute: '2-digit', second: '2-digit', hourCycle: 'h23' }).formatToParts(date);
            const v = Object.fromEntries(parts.map(part => [part.type, part.value]));
            return new Date(Number(v.year), Number(v.month) - 1, Number(v.day), Number(v.hour), Number(v.minute), Number(v.second));
        } catch (error) {
            if (Number.isFinite(yspData.utcOffsetMinutes)) {
                const wall = new Date(date.getTime() + yspData.utcOffsetMinutes * 60000);
                return new Date(wall.getUTCFullYear(), wall.getUTCMonth(), wall.getUTCDate(), wall.getUTCHours(), wall.getUTCMinutes(), wall.getUTCSeconds());
            }
            return date;
        }
    }

    function businessInstant(wall) {
        if (!yspData.timeZone) return wall;
        const desired = Date.UTC(wall.getFullYear(), wall.getMonth(), wall.getDate(), wall.getHours(), wall.getMinutes());
        let instant = desired;
        for (let i = 0; i < 3; i++) {
            const shown = businessWallDate(instant);
            const offset = desired - Date.UTC(shown.getFullYear(), shown.getMonth(), shown.getDate(), shown.getHours(), shown.getMinutes());
            if (!offset) break;
            instant += offset;
        }
        return new Date(instant);
    }

    /* State */
    const state = {
        staffId:   null,
        staffName: null,
        staffRole: 'staff',
        portalToken: '',
        pin:       '',
        tab:       0,          // index into weekDays
        weekOffset: 0,          // 0 = current week, -1 = previous 7 days, +1 = next 7 days
        schedule:  {},         // { 'YYYY-MM-DD': [booking, ...] }
        clients:   [],
        staffRoster: [],
        weekDays:  [],         // ['YYYY-MM-DD', ...] 7 days for the selected portal week
        activeBooking: null,
        activeClient: null,
        messageBookingId: 0,
        currentView: 'today',
        businessToday: String((window.yspData && window.yspData.businessToday) || ''),
        calendarMode: 'list',
        hasSavedCalendarMode: false,
        monthAnchor: businessDateIso().slice(0, 7) + '-01',
        selectedDate: businessDateIso(),
        selectedStaffIds: null,
        staffOrder: null,
        staffFilterInitialized: false,
        pollTimer: null,       // auto-refresh interval
        scheduleRequest: 0,    // ignore older poll/manual responses
        loginPending: false,
        permissions: {
            view_schedule: true,
            view_all_schedules: false,
            update_status: false,
            create_booking: false,
            edit_booking: false,
            cancel_booking: false,
            view_clients: false,
            manage_clients: false,
            merge_clients: false,
            send_messages: false,
            checkout: false,
            use_loyalty_rewards: false,
            adjust_loyalty_points: false,
            request_time_off: false,
            approve_time_off: false,
        },
    };

    const POLL_INTERVAL = 60000; // 60 seconds
    let clientSearchRequest = 0;

    const PIN_LEN = Math.max(4, Math.min(6, parseInt((window.yspData && window.yspData.pinLength) || 4, 10) || 4));

    /* DOM shortcuts */
    const $ = id => document.getElementById(id);
    const qsa = sel => document.querySelectorAll(sel);

    /* PWA installability (Add to Home Screen) */
    let deferredInstallPrompt = null;
    let installBannerDismissedThisSession = false;

    function isStandaloneDisplay() {
        return window.matchMedia && window.matchMedia('(display-mode: standalone)').matches
            || window.navigator.standalone === true; // iOS Safari
    }

    function isIos() {
        const nav = window.navigator;
        // iPadOS 13+ reports itself as a Mac but has a touch screen.
        return /iphone|ipad|ipod/i.test(nav.userAgent || '')
            || (nav.platform === 'MacIntel' && nav.maxTouchPoints > 1);
    }

    /* Which iOS browser this is decides what the install steps say: only Safari
       (and, since iOS 16.4, other browsers' Share menu) can add to the Home Screen;
       in-app browsers (Facebook, Instagram, WeChat...) cannot at all. */
    function iosBrowser() {
        const ua = window.navigator.userAgent || '';
        if (/FBAN|FBAV|Instagram|Line\/|MicroMessenger|Snapchat|TikTok|musical_ly|Twitter|LinkedInApp|GSA\//i.test(ua)) return 'inapp';
        if (/CriOS|FxiOS|EdgiOS|OPiOS|DuckDuckGo/i.test(ua)) return 'other';
        return /Safari/i.test(ua) ? 'safari' : 'inapp';
    }

    const INSTALL_DISMISS_KEY = 'ysp_install_dismissed';
    const INSTALL_DISMISS_DAYS = 14;

    function installRecentlyDismissed() {
        try {
            const at = parseInt(window.localStorage.getItem(INSTALL_DISMISS_KEY) || '0', 10);
            return at > 0 && Date.now() - at < INSTALL_DISMISS_DAYS * 86400000;
        } catch (e) {
            return false;
        }
    }

    function rememberInstallDismissed() {
        try {
            window.localStorage.setItem(INSTALL_DISMISS_KEY, String(Date.now()));
        } catch (e) { /* private mode: the banner just returns next visit */ }
    }

    function canOfferInstall() {
        if (isStandaloneDisplay()) return false; // already installed
        return !!deferredInstallPrompt || isIos();
    }

    function runInstallFlow() {
        if (deferredInstallPrompt) {
            deferredInstallPrompt.prompt();
            deferredInstallPrompt.userChoice.finally(() => {
                deferredInstallPrompt = null;
            });
            return;
        }
        if (isIos()) {
            showIosInstallInstructions();
        }
    }

    function showIosInstallInstructions() {
        const kind = iosBrowser();
        const shareIcon = '<svg class="ysp-share-icon" viewBox="0 0 24 24" width="20" height="20" aria-hidden="true" focusable="false"><path d="M12 3v12M8 7l4-4 4 4M6 11H5a1 1 0 0 0-1 1v8a1 1 0 0 0 1 1h14a1 1 0 0 0 1-1v-8a1 1 0 0 0-1-1h-1" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg>';
        let steps;
        if (kind === 'inapp') {
            steps = `
                <p>${escapeHTML(__('This browser cannot add apps to the Home Screen. Open this page in Safari first:'))}</p>
                <ol>
                    <li>${escapeHTML(__('Copy the link below.'))}</li>
                    <li>${escapeHTML(__('Open Safari and paste it into the address bar.'))}</li>
                    <li>${escapeHTML(__('Then tap Install app again for the next steps.'))}</li>
                </ol>
                <button type="button" class="ysp-install-copy" data-install-copy>${escapeHTML(__('Copy link'))}</button>`;
        } else {
            const where = kind === 'safari'
                ? __('Tap the Share icon in the Safari toolbar. If you do not see it, tap the “…” button first.')
                : __('Tap the Share icon next to the address bar.');
            steps = `
                <p>${escapeHTML(__('Add the staff app to your Home Screen so it opens full screen, like an app:'))}</p>
                <ol>
                    <li>${escapeHTML(where)} <span class="ysp-share-wrap">${shareIcon}</span></li>
                    <li>${escapeHTML(__('Scroll down and tap “Add to Home Screen”.'))}</li>
                    <li>${escapeHTML(__('Leave “Open as Web App” on, then tap “Add” in the top-right corner.'))}</li>
                </ol>`;
        }
        $('ysp-sheet-body').innerHTML = `
            <div class="ysp-settings-panel">
                <div class="ysp-settings-head">
                    <button type="button" class="ysp-settings-close" data-ysp-close="detail" aria-label="${escapeHTML(__('Close'))}">&times;</button>
                    <strong>${escapeHTML(__('Install app'))}</strong>
                    <span></span>
                </div>
                <div class="ysp-install-steps">
                    ${steps}
                    <p class="ysp-install-note">${escapeHTML(__('Booking alerts on iPhone only work from the Home Screen app (iOS 16.4 or newer). After installing, open the app from the Home Screen and turn on Booking alerts in More.'))}</p>
                </div>
            </div>
        `;
        const copy = $('ysp-sheet-body').querySelector('[data-install-copy]');
        if (copy) {
            copy.addEventListener('click', () => {
                const done = () => toast(__('Copied'));
                const fail = () => toast(__('Copy failed'));
                if (window.navigator.clipboard && window.navigator.clipboard.writeText) {
                    window.navigator.clipboard.writeText(window.location.href).then(done, fail);
                } else {
                    fail();
                }
            });
        }
        $('ysp-detail-overlay').classList.add('open', 'ysp-settings-overlay');
        document.body.classList.add('ysp-overlay-lock');
    }

    function showInstallBannerIfNeeded() {
        if (installBannerDismissedThisSession || installRecentlyDismissed() || !canOfferInstall()) return;
        const banner = $('ysp-install-banner');
        if (!banner) return;
        banner.classList.add('show');
    }

    function initInstallPrompt() {
        window.addEventListener('beforeinstallprompt', e => {
            e.preventDefault();
            deferredInstallPrompt = e;
            showInstallBannerIfNeeded();
        });
        window.addEventListener('appinstalled', () => {
            deferredInstallPrompt = null;
            const banner = $('ysp-install-banner');
            if (banner) banner.classList.remove('show');
        });
        const banner = $('ysp-install-banner');
        if (banner) {
            const installBtn = banner.querySelector('[data-install-now]');
            const dismissBtn = banner.querySelector('[data-install-dismiss]');
            if (installBtn) installBtn.addEventListener('click', () => {
                banner.classList.remove('show');
                runInstallFlow();
            });
            if (dismissBtn) dismissBtn.addEventListener('click', () => {
                installBannerDismissedThisSession = true;
                rememberInstallDismissed();
                banner.classList.remove('show');
            });
        }
        if (isIos() && !isStandaloneDisplay()) {
            // iOS never fires beforeinstallprompt, so surface the banner
            // once we know it's a real iOS Safari visit.
            showInstallBannerIfNeeded();
        }
    }

    /* Screens */
    function showScreen(id) {
        document.querySelectorAll('.ysp-screen').forEach(el => el.classList.remove('active'));
        document.getElementById(id).classList.add('active');
    }

    /* Toast */
    let toastTimer = null;
    function toast(msg, duration) {
        const t = $('ysp-toast');
        if (!t) return;
        const text = String(msg == null ? '' : msg);
        // Long messages (errors) stay long enough to read.
        const ms = Math.max(duration || 2200, Math.min(9000, 1800 + text.length * 55));
        t.textContent = text;
        t.classList.add('show');
        clearTimeout(toastTimer);
        toastTimer = setTimeout(() => t.classList.remove('show'), ms);
    }

    /* A save error stays inside the open editor until the next attempt; a toast alone is easy to miss. */
    function editorNotice(msg) {
        const body = $('ysp-editor-body');
        if (!body) return false;
        let n = body.querySelector('.ysp-ed-notice');
        if (!msg) { if (n) n.remove(); return false; }
        if (!n) {
            n = document.createElement('div');
            n.className = 'ysp-sheet-notice ysp-ed-notice';
            n.setAttribute('role', 'alert');
            const bar = body.querySelector('.ysp-ed-bar');
            if (bar && bar.parentNode) bar.parentNode.insertBefore(n, bar); else body.appendChild(n);
        }
        n.textContent = msg;
        if (n.scrollIntoView) n.scrollIntoView({ block: 'nearest' });
        return true;
    }

    function showClientAccessDenied() {
        const msg = __('You do not have permission to view client profiles.');
        toast(msg, 3200);
        window.setTimeout(() => {
            if (document.hidden) return;
            window.alert(msg);
        }, 50);
    }

    function checkoutPayUrl() {
        return (yspData.squareCheckoutUrl || yspData.paymentRequestUrl || '').trim();
    }

    function squareNoShowFeeEnabled() {
        return yspData.activePlatform === 'square' && !!yspData.squareNoShowFeeEnabled;
    }

    function squareNoShowFeeAmount() {
        const amount = parseFloat(yspData.squareNoShowFeeAmount || 0);
        return Math.max(0, Number.isFinite(amount) ? amount : 0).toFixed(2);
    }

    function copyText(text) {
        if (!text) {
            toast(__('No payment link configured'));
            return;
        }
        if (navigator.clipboard && navigator.clipboard.writeText) {
            navigator.clipboard.writeText(text).then(() => toast(__('Copied'))).catch(() => fallbackCopyText(text));
            return;
        }
        fallbackCopyText(text);
    }

    function fallbackCopyText(text) {
        const input = document.createElement('textarea');
        input.value = text;
        input.setAttribute('readonly', 'readonly');
        input.style.position = 'fixed';
        input.style.left = '-9999px';
        document.body.appendChild(input);
        input.select();
        try {
            document.execCommand('copy');
            toast(__('Copied'));
        } catch (e) {
            toast(__('Copy failed'));
        }
        document.body.removeChild(input);
    }

    function updatePermissionUI() {
        const addBtn = $('ysp-add-booking-btn');
        if (addBtn) addBtn.style.display = state.permissions.create_booking ? '' : 'none';
        const bottomAddBtn = $('ysp-bottom-add-btn');
        if (bottomAddBtn) bottomAddBtn.style.display = 'none';
        const clientsBtn = $('ysp-bottom-clients-btn');
        if (clientsBtn) clientsBtn.style.display = state.permissions.view_clients ? '' : 'none';
        const messagesBtn = $('ysp-bottom-messages-btn');
        if (messagesBtn) messagesBtn.style.display = state.permissions.send_messages ? '' : 'none';
        const checkoutBtn = $('ysp-bottom-checkout-btn');
        if (checkoutBtn) checkoutBtn.style.display = state.permissions.checkout ? '' : 'none';
    }

    function updateCalendarControls() {
        document.querySelectorAll('[data-calendar-mode]').forEach(btn => {
            const active = btn.dataset.calendarMode === state.calendarMode;
            btn.classList.toggle('active', active);
            btn.setAttribute('aria-pressed', active ? 'true' : 'false');
        });
        const toolbar = $('ysp-calendar-toolbar');
        if (toolbar) toolbar.style.display = state.currentView === 'calendar' ? '' : 'none';
    }

    function setCalendarMode(mode) {
        if (!['day', 'week', 'list', 'month'].includes(mode)) return;
        const wasMonth = state.calendarMode === 'month';
        state.calendarMode = mode;
        state.hasSavedCalendarMode = true;
        try {
            localStorage.setItem('ysp_calendar_mode', mode);
        } catch (e) {}
        updateCalendarControls();
        if (wasMonth !== (mode === 'month')) {
            // Data range differs between month view and week view - refetch.
            loadSchedule(false);
            return;
        }
        renderSchedule();
    }

    /* Week days */
    function buildWeekDays() {
        state.weekDays = [];
        const today = new Date(businessDateIso() + 'T12:00:00');
        today.setDate(today.getDate() + (state.weekOffset * 7));
        for (let i = 0; i < 7; i++) {
            const d = new Date(today);
            d.setDate(today.getDate() + i);
            state.weekDays.push(dateIso(d));
        }
    }

    /* Month grid (simplified calendar view) */
    function monthGridInfo(anchorIso) {
        const parts = anchorIso.split('-');
        const year = parseInt(parts[0], 10);
        const month = parseInt(parts[1], 10) - 1;
        const firstOfMonth = new Date(year, month, 1);
        const lastOfMonth = new Date(year, month + 1, 0);
        const gridStart = new Date(firstOfMonth);
        gridStart.setDate(gridStart.getDate() - gridStart.getDay()); // back up to Sunday
        const cells = [];
        for (let i = 0; i < 42; i++) {
            const d = new Date(gridStart);
            d.setDate(gridStart.getDate() + i);
            cells.push({
                iso: dateIso(d),
                inMonth: d.getMonth() === month,
            });
        }
        return {
            cells: cells,
            // Data is only fetched for the actual month (stays within the
            // server's 30-day range cap); leading/trailing pad days from
            // neighboring months are shown dimmed with no dot data.
            monthStart: dateIso(firstOfMonth),
            monthEnd: dateIso(lastOfMonth),
            label: firstOfMonth.toLocaleDateString(window.yspLocale || undefined, { month: 'long', year: 'numeric' }),
        };
    }

    function changeMonth(delta) {
        const parts = state.monthAnchor.split('-');
        const d = new Date(parseInt(parts[0], 10), parseInt(parts[1], 10) - 1 + delta, 1);
        state.monthAnchor = dateIso(d);
        loadSchedule(false);
    }

    function formatDate(iso) {
        // iso is always a 'YYYY-MM-DD' string for day tab grouping
        const parts = iso.split('-');
        const d = new Date(parseInt(parts[0]), parseInt(parts[1]) - 1, parseInt(parts[2]));
        return d.toLocaleDateString(window.yspLocale || undefined, { weekday: 'long', month: 'long', day: 'numeric' });
    }

    function formatDayTab(iso) {
        const parts = iso.split('-');
        const d = new Date(parseInt(parts[0]), parseInt(parts[1]) - 1, parseInt(parts[2]));
        return {
            day: d.toLocaleDateString(window.yspLocale || undefined, { weekday: 'short' }),
            num: d.getDate(),
        };
    }

    function formatTime(val) {
        // val can be a Unix timestamp in ms (number) or an ISO string
        const d = (typeof val === 'number') ? new Date(val) : new Date(val);
        try { return d.toLocaleTimeString(window.yspLocale || undefined, { hour: 'numeric', minute: '2-digit', timeZone: yspData.timeZone || undefined }); }
        catch (error) { return businessWallDate(d).toLocaleTimeString(window.yspLocale || undefined, { hour: 'numeric', minute: '2-digit' }); }
    }

    function formatDateValue(val) {
        if (!val) return '-';
        if (typeof val === 'string' && /^\d{4}-\d{2}-\d{2}/.test(val)) {
            return formatDate(val.slice(0, 10));
        }
        const d = businessWallDate(val);
        if (Number.isNaN(d.getTime())) return '-';
        return d.toLocaleDateString(window.yspLocale || undefined, { weekday: 'long', month: 'long', day: 'numeric', year: 'numeric' });
    }

    function formatHour(hour) {
        const d = new Date();
        d.setHours(hour, 0, 0, 0);
        return d.toLocaleTimeString(window.yspLocale || undefined, { hour: 'numeric' });
    }

    function isoForSelectedDay(hour, minute = 0) {
        const iso = state.weekDays[state.tab];
        const parts = iso.split('-');
        const d = new Date(parseInt(parts[0]), parseInt(parts[1]) - 1, parseInt(parts[2]), hour, minute, 0, 0);
        return businessInstant(d);
    }

    /* PIN numpad */
    function updatePinDisplay() {
        document.querySelectorAll('.ysp-pin-dot').forEach((dot, i) => {
            dot.classList.toggle('filled', i < state.pin.length);
        });
    }

    function handleDigit(digit) {
        if (state.loginPending) return;
        if (state.pin.length >= PIN_LEN) return;
        state.pin += digit;
        updatePinDisplay();
        if (state.pin.length === PIN_LEN) submitPin();
    }

    function handleBackspace() {
        if (state.loginPending) return;
        state.pin = state.pin.slice(0, -1);
        updatePinDisplay();
        $('ysp-login-error').textContent = '';
    }

    function staffDeviceId() {
        const key = 'ysp_staff_device_id';
        try {
            let id = localStorage.getItem(key);
            if (!id) {
                id = 'ysp-' + Date.now().toString(36) + '-' + Math.random().toString(36).slice(2, 12);
                localStorage.setItem(key, id);
            }
            return id;
        } catch (e) {
            return 'session-' + Date.now().toString(36);
        }
    }

    function applyDefaultCalendarModeForRole() {
        // Staff who only see their own schedule (not the whole team's) get the
        // simplified Month view by default, unless they've already picked a mode.
        if (!state.hasSavedCalendarMode && !state.permissions.view_all_schedules) {
            state.calendarMode = 'month';
        }
    }

    function completeIdentityLogin(data) {
        state.staffId = data.staff_id;
        state.staffName = data.name;
        state.staffRole = data.role || 'staff';
        state.portalToken = data.portal_token || '';
        // The PIN has done its job: never keep it in memory or on the PIN pad after sign-in.
        state.pin = '';
        updatePinDisplay();
        state.permissions = Object.assign({}, state.permissions, data.permissions || {});
        updatePermissionUI();
        applyDefaultCalendarModeForRole();
        sessionStorage.setItem('ysp_staff_id', state.staffId);
        sessionStorage.setItem('ysp_staff_name', state.staffName);
        sessionStorage.setItem('ysp_staff_role', state.staffRole);
        sessionStorage.setItem('ysp_portal_token', state.portalToken);
        sessionStorage.setItem('ysp_permissions', JSON.stringify(state.permissions));
        enterPortal();
    }

    function submitPin() {
        if (state.loginPending) return;
        state.loginPending = true;
        $('ysp-login-error').textContent = '';
        jQuery.post(yspData.ajaxUrl, {
            action: 'yatoon_staff_portal_login',
            nonce:  yspData.nonce,
            pin:    state.pin,
            device_id: staffDeviceId(),
            staff_identifier: $('ysp-staff-identifier')?.value.trim() || '',
        }, function (resp) {
            if (resp.success) {
                completeIdentityLogin(resp.data);
            } else {
                const failure = resp && resp.data ? resp.data : {};
                $('ysp-login-error').textContent = failure.message || __('Incorrect PIN. Try again.');
                if (failure.needs_identity && $('ysp-legacy-pin')) {
                    $('ysp-legacy-pin').hidden = false;
                    $('ysp-legacy-pin').style.display = 'block';
                    $('ysp-legacy-pin').open = true;
                    $('ysp-staff-identifier')?.focus();
                }
                state.pin = '';
                updatePinDisplay();
            }
        }).fail(function () {
            $('ysp-login-error').textContent = __('Network error. Please try again.');
            state.pin = '';
            updatePinDisplay();
        }).always(function () {
            state.loginPending = false;
        });
    }

    let alternativeLoginInitialized = false;
    function initAlternativeLogin() {
        if (alternativeLoginInitialized) return false;
        alternativeLoginInitialized = true;
        const params = new URLSearchParams(window.location.search);
        // 4.11.0: a Google sign-in that ends in an error used to land on the plain PIN screen
        // with no explanation. Say what went wrong.
        const identityError = params.get('yatoon_identity_error');
        if (identityError) {
            const identityDetail = params.get('yatoon_identity_detail') || '';
            params.delete('yatoon_identity_error');
            params.delete('yatoon_identity_detail');
            const q = params.toString();
            history.replaceState({}, document.title, window.location.pathname + (q ? '?' + q : '') + window.location.hash);
            const identityMessages = {
                staff_not_authorized: __('This Google account is not enabled for the Staff app. Ask the owner to turn on Google sign-in for your profile (Identity & Sign-in > Employee authorization) and make sure your profile email is this Google account.'),
                access_denied: __('Google sign-in was cancelled.'),
                invalid_state: __('Google sign-in could not be verified. Please try again.'),
            };
            if (identityError === 'token_exchange' && identityDetail === 'invalid_client') {
                identityMessages.token_exchange = __('Google did not accept the Client ID and Client Secret saved under Identity & Sign-in. Check that both belong to the same Google OAuth client.');
            } else if (identityError === 'token_exchange' && identityDetail === 'invalid_grant') {
                identityMessages.token_exchange = __('This Google sign-in link expired or was already used. Please try again.');
            }
            const box = $('ysp-login-error');
            if (box) {
                box.textContent = identityMessages[identityError]
                    || (__('Google sign-in failed.') + ' (' + identityError + (identityDetail ? ': ' + identityDetail : '') + ')');
            }
        }
        const handoff = params.get('yatoon_staff_handoff');
        if (handoff) {
            params.delete('yatoon_staff_handoff');
            const query = params.toString();
            history.replaceState({}, document.title, window.location.pathname + (query ? '?' + query : '') + window.location.hash);
            state.loginPending = true;
            jQuery.post(yspData.ajaxUrl, { action: 'yatoon_staff_identity_handoff', nonce: yspData.nonce, handoff }, function (resp) {
                if (resp.success) completeIdentityLogin(resp.data);
                else $('ysp-login-error').textContent = ((resp.data && resp.data.message) || __('Google sign-in failed.')) + (resp.data && resp.data.code ? ' (' + resp.data.code + ')' : '');
            }).fail(() => { $('ysp-login-error').textContent = __('Network error. Please try again.'); })
                .always(() => { state.loginPending = false; });
        }
        const show = $('ysp-show-code-login');
        const panel = $('ysp-code-login');
        if (!show || !panel) return !!handoff;
        let challenge = '';
        show.addEventListener('click', function () {
            panel.hidden = false;
            panel.style.display = 'grid';
            show.hidden = true;
        });
        $('ysp-send-code').addEventListener('click', function () {
            const identifier = $('ysp-code-identifier').value.trim();
            const channel = $('ysp-code-channel').value;
            if (!identifier) return;
            this.disabled = true;
            jQuery.post(yspData.ajaxUrl, { action: 'yatoon_staff_identity_send_otp', nonce: yspData.nonce, identifier, channel }, (resp) => {
                this.disabled = false;
                if (!resp.success) { $('ysp-login-error').textContent = (resp.data && resp.data.message) || __('Could not send code.'); return; }
                challenge = resp.data.challenge;
                $('ysp-login-code').hidden = false;
                $('ysp-verify-code').hidden = false;
                $('ysp-login-code').focus();
                $('ysp-login-error').textContent = resp.data.message || '';
            }).fail(() => { this.disabled = false; $('ysp-login-error').textContent = __('Network error. Please try again.'); });
        });
        $('ysp-verify-code').addEventListener('click', function () {
            const code = $('ysp-login-code').value.replace(/\D/g, '');
            if (code.length !== 6 || !challenge) return;
            this.disabled = true;
            jQuery.post(yspData.ajaxUrl, { action: 'yatoon_staff_identity_verify_otp', nonce: yspData.nonce, challenge, code }, (resp) => {
                this.disabled = false;
                if (resp.success) completeIdentityLogin(resp.data);
                else $('ysp-login-error').textContent = (resp.data && resp.data.message) || __('Invalid code.');
            }).fail(() => { this.disabled = false; $('ysp-login-error').textContent = __('Network error. Please try again.'); });
        });
        return !!handoff;
    }

    /* Portal */
    function enterPortal() {
        $('ysp-staff-name').textContent = state.staffName;
        $('ysp-day-tabs').style.display = 'none';
        buildWeekDays();
        renderDayTabs();
        showScreen('ysp-schedule-screen');
        state.currentView = 'today';
        updateCalendarControls();
        loadSchedule();
        startPolling();
        registerSW();
        startIdleWatch();
        showInstallBannerIfNeeded();
        syncPushSubscription();
    }

    /* 4.9.0: booking alerts (Web Push). Each person turns them on once per
     * device; the subscription is tied to whoever is signed in. */
    function pushSupported() {
        return !!(yspData.pushKey && 'serviceWorker' in navigator && 'PushManager' in window && 'Notification' in window);
    }
    function pushKeyBytes() {
        let b = String(yspData.pushKey).replace(/-/g, '+').replace(/_/g, '/');
        while (b.length % 4) b += '=';
        const raw = atob(b);
        return Uint8Array.from(raw, c => c.charCodeAt(0));
    }
    function pushRegistration() {
        return Promise.race([
            navigator.serviceWorker.ready,
            new Promise((_, reject) => setTimeout(() => reject(new Error('no-sw')), 8000)),
        ]);
    }
    function pushPost(action, sub) {
        return new Promise(resolve => {
            jQuery.post(yspData.ajaxUrl, {
                action, nonce: yspData.nonce, staff_id: state.staffId,
                portal_token: state.portalToken, subscription: JSON.stringify(sub),
            }, resp => resolve(resp)).fail(() => resolve(null));
        });
    }
    function enableStaffPush(ask) {
        if (!pushSupported()) return Promise.reject(new Error('unsupported'));
        const ready = (Notification.permission === 'granted' || !ask) ? Promise.resolve(Notification.permission) : Notification.requestPermission();
        return ready.then(perm => {
            if (perm !== 'granted') throw new Error('denied');
            return pushRegistration();
        }).then(reg => reg.pushManager.getSubscription().then(sub => {
            const want = pushKeyBytes();
            if (sub && sub.options && sub.options.applicationServerKey) {
                const have = new Uint8Array(sub.options.applicationServerKey);
                if (have.length === want.length && have.every((v, i) => v === want[i])) return sub;
                return sub.unsubscribe().then(() => null);
            }
            return sub;
        }).then(sub => sub || reg.pushManager.subscribe({ userVisibleOnly: true, applicationServerKey: pushKeyBytes() })))
          .then(sub => pushPost('yatoon_staff_push_subscribe', sub))
          .then(resp => { state.pushOn = !!(resp && resp.success); return resp; });
    }
    function disableStaffPush() {
        if (!pushSupported()) return Promise.resolve();
        return pushRegistration().then(reg => reg.pushManager.getSubscription()).then(sub => {
            if (!sub) return null;
            return pushPost('yatoon_staff_push_unsubscribe', sub).then(() => sub.unsubscribe());
        }).catch(() => null).then(() => { state.pushOn = false; });
    }
    function syncPushSubscription() {
        if (!pushSupported()) return;
        if (Notification.permission === 'granted') {
            enableStaffPush(false).catch(() => {});
            return;
        }
        let prompted = false;
        try { prompted = localStorage.getItem('ysp_push_prompted') === '1'; } catch (e) {}
        if (Notification.permission !== 'default' || prompted || $('ysp-push-prompt')) return;
        const bar = document.createElement('div');
        bar.id = 'ysp-push-prompt';
        bar.className = 'ysp-push-prompt';
        bar.setAttribute('role', 'dialog');
        bar.innerHTML = `<span>${escapeHTML(__('Get a notification when someone books, moves or cancels with you.'))}</span>
            <button type="button" class="ysp-small-primary" data-push-yes>${escapeHTML(__('Turn on'))}</button>
            <button type="button" class="ysp-mini-ghost" data-push-no>${escapeHTML(__('Not now'))}</button>`;
        document.body.appendChild(bar);
        const close = () => { try { localStorage.setItem('ysp_push_prompted', '1'); } catch (e) {} bar.remove(); };
        bar.querySelector('[data-push-no]').addEventListener('click', close);
        bar.querySelector('[data-push-yes]').addEventListener('click', () => {
            close();
            enableStaffPush(true).then(r => toast((r && r.data && r.data.message) || __('Notifications are on for this device.')))
                .catch(err => toast(err && err.message === 'denied' ? __('Notifications are blocked for this site in your phone settings.') : __('Notifications are not available here. On iPhone, add the app to the Home Screen first.'), 3600));
        });
    }

    /* Idle auto-lock - after N minutes without any tap/click/key, drop back
     * to the PIN screen so an unattended device doesn't stay signed in.
     * Session data is kept in memory; entering the correct PIN again just
     * re-verifies and resumes, it doesn't need to reload everything. */
    let idleTimer = null;
    let idleWatchStarted = false;
    // Guards against a second Sign out firing while the revoke request is open.
    let logoutInFlight = false;

    function resetIdleTimer() {
        if (!state.staffId) return;
        clearTimeout(idleTimer);
        const minutes = parseInt(yspData.idleLockMinutes, 10);
        if (!minutes || minutes <= 0) return; // 0 = disabled by the business owner
        idleTimer = setTimeout(lockPortal, minutes * 60 * 1000);
    }

    /* Idle lock is a real sign-out of this device, not just a different screen: the session is
     * revoked on the server (best effort), everything held in memory and in sessionStorage is
     * cleared, so reloading the page or reading the page behind the PIN pad reveals nothing.
     * Entering the PIN again signs in fresh. Booking alerts stay on, unlike a manual Sign out. */
    function lockPortal() {
        if (!state.staffId) return;
        const token = state.portalToken;
        const staffId = state.staffId;
        if (token && staffId) {
            jQuery.ajax({
                url: yspData.ajaxUrl,
                type: 'POST',
                timeout: 10000,
                data: { action: 'yatoon_staff_portal_logout', nonce: yspData.nonce, staff_id: staffId, portal_token: token },
            });
        }
        clearLocalSession();
        toast(__('Locked after inactivity - enter your PIN to continue'));
    }

    function startIdleWatch() {
        resetIdleTimer();
        if (idleWatchStarted) return;
        idleWatchStarted = true;
        ['click', 'touchstart', 'keydown', 'scroll'].forEach(evt => {
            document.addEventListener(evt, resetIdleTimer, { passive: true });
        });
    }

    /**
     * Sign out.
     *
     * Clearing sessionStorage only ends the session in this browser: the token
     * stays valid on the server until its TTL lapses, so anything that captured
     * it still reaches schedule, clients and profile after the screen returns to
     * the PIN pad. Revoke it server-side first and only tear down the local
     * session once the server confirms.
     *
     * Fail-closed: if that request does not come back successful the session is
     * still live, so the portal stays signed in and says so, rather than showing
     * a PIN screen that implies a sign-out which did not happen.
     */
    function logout() {
        // A shared front-desk device must not keep alerting the person who left.
        if (state.pushOn) disableStaffPush();
        const token = state.portalToken;
        const staffId = state.staffId;
        if (!token || !staffId) { clearLocalSession(); return; }
        if (logoutInFlight) { return; }
        logoutInFlight = true;

        // jQuery.ajax rather than jQuery.post purely for the timeout: without
        // one a stalled request leaves the button inert until the browser's own
        // TCP timeout, so the staff member gets no answer either way for a
        // minute or more. Ten seconds turns that into the fail-closed message
        // below, which still leaves them signed in.
        jQuery.ajax({
            url: yspData.ajaxUrl,
            type: 'POST',
            timeout: 10000,
            data: {
                action: 'yatoon_staff_portal_logout',
                nonce: yspData.nonce,
                staff_id: staffId,
                portal_token: token,
            },
        }).done(function (resp) {
            if (resp && resp.success) {
                clearLocalSession();
            } else {
                toast(__('Could not sign out. You are still signed in - please try again.'), 4000);
            }
        }).fail(function () {
            toast(__('Could not sign out. Check your connection and try again.'), 4000);
        }).always(function () {
            logoutInFlight = false;
        });
    }

    function clearLocalSession() {
        stopPolling();
        state.scheduleRequest++;
        clientSearchRequest++;
        clearTimeout(idleTimer);
        state.staffId = null;
        state.staffName = null;
        state.staffRole = 'staff';
        state.portalToken = '';
        state.pin = '';
        state.schedule = {};
        loyaltySelections.clear();
        state.clients = [];
        state.staffRoster = [];
        state.staffFilterInitialized = false;
        state.tab = 0;
        state.weekOffset = 0;
        state.selectedStaffIds = null;
        state.staffOrder = null;
        state.currentView = 'today';
        state.permissions = { view_schedule: true, view_all_schedules: false, update_status: false, create_booking: false, edit_booking: false, cancel_booking: false, view_clients: false, manage_clients: false, send_messages: false, checkout: false, request_time_off: false, approve_time_off: false };
        sessionStorage.removeItem('ysp_staff_id');
        sessionStorage.removeItem('ysp_staff_name');
        sessionStorage.removeItem('ysp_staff_role');
        sessionStorage.removeItem('ysp_portal_token');
        sessionStorage.removeItem('ysp_permissions');
        updatePinDisplay();
        if ($('ysp-staff-identifier')) $('ysp-staff-identifier').value = '';
        if ($('ysp-legacy-pin')) $('ysp-legacy-pin').open = false;
        $('ysp-login-error').textContent = '';
        showScreen('ysp-login-screen');
    }

    function setBottomNavActive(view) {
        document.querySelectorAll('.ysp-bottom-nav-btn').forEach(btn => {
            btn.classList.toggle('active', btn.dataset.view === view);
        });
    }

    function switchPortalView(view) {
        if (view === 'today') {
            state.currentView = 'today';
            setBottomNavActive('today');
            $('ysp-day-tabs').style.display = 'none';
            $('ysp-staff-tabs').style.display = 'none';
            updateCalendarControls();
            $('ysp-topbar-date').textContent = __('Today');
            loadSchedule(false);
            return;
        }
        if (view === 'calendar') {
            state.currentView = 'calendar';
            setBottomNavActive('calendar');
            $('ysp-day-tabs').style.display = '';
            renderStaffTabs();
            updateCalendarControls();
            loadSchedule(false);
            return;
        }
        if (view === 'clients') {
            if (!state.permissions.view_clients) {
                toast(__('Ask the owner to enable client access.'));
                return;
            }
            state.currentView = 'clients';
            setBottomNavActive('clients');
            $('ysp-day-tabs').style.display = 'none';
            $('ysp-staff-tabs').style.display = 'none';
            updateCalendarControls();
            $('ysp-topbar-date').textContent = __('Customers');
            renderClientsView();
            return;
        }
        if (view === 'messages') {
            if (!state.permissions.send_messages) {
                toast(__('Ask the owner to enable messages.'));
                return;
            }
            state.currentView = 'messages';
            setBottomNavActive('messages');
            $('ysp-day-tabs').style.display = 'none';
            $('ysp-staff-tabs').style.display = 'none';
            updateCalendarControls();
            $('ysp-topbar-date').textContent = __('Messages');
            renderMessagesView();
            return;
        }
        if (view === 'checkout') {
            if (!state.permissions.checkout) {
                toast(__('Ask the owner to enable checkout.'));
                return;
            }
            state.currentView = 'checkout';
            setBottomNavActive('checkout');
            $('ysp-day-tabs').style.display = 'none';
            $('ysp-staff-tabs').style.display = 'none';
            updateCalendarControls();
            $('ysp-topbar-date').textContent = __('Checkout');
            renderCheckoutView();
        }
    }

    /* Day tabs */
    function renderDayTabs() {
        const container = $('ysp-day-tabs');
        if (state.calendarMode === 'month') {
            container.style.display = 'none';
            container.innerHTML = '';
            return;
        }
        if (state.currentView === 'calendar') container.style.display = '';
        container.innerHTML = '';
        const prev = document.createElement('button');
        prev.className = 'ysp-week-nav';
        prev.type = 'button';
        prev.textContent = __('Prev');
        prev.addEventListener('click', () => switchWeek(state.weekOffset - 1));
        container.appendChild(prev);

        state.weekDays.forEach((iso, i) => {
            const info = formatDayTab(iso);
            // Count the same appointment groups shown in the calendar cards.
            const count = groupBookingsForDisplay((state.schedule[iso] || []).filter(b => isStaffVisible(b.staff_id))).length;
            const btn = document.createElement('button');
            btn.className = 'ysp-day-tab' + (i === state.tab ? ' active' : '');
            btn.innerHTML = `
                <span class="ysp-day-tab-day">${info.day}</span>
                <span class="ysp-day-tab-num">${info.num}</span>
                <span class="ysp-day-tab-count">${count}</span>
            `;
            btn.addEventListener('click', () => switchTab(i));
            container.appendChild(btn);
        });

        const todayBtn = document.createElement('button');
        todayBtn.className = 'ysp-week-nav' + (state.weekOffset === 0 ? ' active' : '');
        todayBtn.type = 'button';
        todayBtn.textContent = __('Today');
        todayBtn.addEventListener('click', () => switchWeek(0));
        container.appendChild(todayBtn);

        const next = document.createElement('button');
        next.className = 'ysp-week-nav';
        next.type = 'button';
        next.textContent = __('Next');
        next.addEventListener('click', () => switchWeek(state.weekOffset + 1));
        container.appendChild(next);
    }

    function switchWeek(offset) {
        state.weekOffset = offset;
        state.tab = 0;
        buildWeekDays();
        renderDayTabs();
        loadSchedule(false);
    }

    function viewTomorrow() {
        if (state.tab < state.weekDays.length - 1) {
            switchTab(state.tab + 1);
            return;
        }
        switchWeek(state.weekOffset + 1);
    }

    function switchTab(i) {
        state.tab = i;
        renderDayTabs();
        renderSchedule();
        const iso = state.weekDays[i];
        $('ysp-topbar-date').textContent = formatDate(iso);
    }

    /* Load schedule */
    function loadSchedule(silent = false, onLoaded = null) {
        if (!silent) {
            $('ysp-schedule-list').innerHTML = '<div class="ysp-loading-wrap"><div class="ysp-spinner"></div></div>';
            $('ysp-topbar-date').textContent = __('Loading...');
        }

        const businessToday = portalTodayIso();
        const todayView = state.currentView === 'today' || state.currentView === 'checkout';
        const isMonth = !todayView && state.calendarMode === 'month';
        const monthInfo = isMonth ? monthGridInfo(state.monthAnchor) : null;
        const scheduleStart = todayView ? businessToday : (isMonth ? monthInfo.monthStart : state.weekDays[0]);
        const scheduleEnd = todayView ? businessToday : (isMonth ? monthInfo.monthEnd : state.weekDays[state.weekDays.length - 1]);
        const requestId = ++state.scheduleRequest;
        const requestedStaffId = state.staffId;
        const requestedPortalToken = state.portalToken;

        jQuery.post(yspData.ajaxUrl, {
            action:   'yatoon_staff_get_schedule',
            nonce:    yspData.nonce,
            staff_id: state.staffId,
            portal_token: state.portalToken,
            date_from: scheduleStart,
            date_to: scheduleEnd,
        }, function (resp) {
            if (requestId !== state.scheduleRequest || requestedStaffId !== state.staffId || requestedPortalToken !== state.portalToken) {
                if (onLoaded) onLoaded(false);
                return;
            }
            if (resp.success) {
                const newSchedule = resp.data.schedule || {};
                if (/^\d{4}-\d{2}-\d{2}$/.test(String(resp.data.today || ''))) {
                    state.businessToday = resp.data.today;
                    yspData.businessToday = resp.data.today;
                }
                if (typeof resp.data.name === 'string') {
                    state.staffName = resp.data.name;
                    $('ysp-staff-name').textContent = state.staffName;
                    sessionStorage.setItem('ysp_staff_name', state.staffName);
                }
                state.permissions = Object.assign({}, state.permissions, resp.data.permissions || {});
                state.staffRole = resp.data.role || state.staffRole;
                state.staffRoster = resp.data.staff || state.staffRoster;
                if (state.permissions.view_all_schedules && !state.staffFilterInitialized) {
                    // 4.11.0: managers open on the whole team (or their last choice), not only themselves.
                    const savedFilter = loadStaffFilter();
                    state.selectedStaffIds = savedFilter === undefined ? null : savedFilter;
                    state.staffFilterInitialized = true;
                }
                if (state.selectedStaffIds && state.selectedStaffIds.length) {
                    const rosterIds = (state.staffRoster || []).map(s => String(s.id));
                    state.selectedStaffIds = state.selectedStaffIds.map(String).filter(id => rosterIds.includes(id));
                    if (!state.selectedStaffIds.length) state.selectedStaffIds = null;
                }
                updatePermissionUI();
                sessionStorage.setItem('ysp_permissions', JSON.stringify(state.permissions));
                // Only re-render if data changed (avoid flicker on silent refresh)
                const newHolds = resp.data.walkin_holds || {};
                const changed = JSON.stringify(newSchedule) !== JSON.stringify(state.schedule) || JSON.stringify(newHolds) !== JSON.stringify(state.walkinHolds || {});
                state.schedule = newSchedule;
                state.walkinHolds = newHolds;
                renderStaffTabs();
                if (state.currentView === 'calendar' && (!silent || changed)) {
                    renderDayTabs();
                    renderSchedule();
                }
                if (state.currentView === 'today' && (!silent || changed)) {
                    renderToday();
                    $('ysp-topbar-date').textContent = __('Today');
                }
                if (state.currentView === 'checkout' && changed) renderCheckoutView();
                if (state.currentView === 'calendar' && !silent) {
                    if (state.calendarMode === 'month') {
                        $('ysp-topbar-date').textContent = monthGridInfo(state.monthAnchor).label;
                    } else {
                        const iso = state.weekDays[state.tab];
                        $('ysp-topbar-date').textContent = formatDate(iso);
                    }
                }
                if (silent && changed) {
                    toast(__('Schedule updated'), 1500);
                }
                // Show last sync time
                const now = new Date();
                const syncEl = document.getElementById('ysp-last-sync');
                if (syncEl) {
                    syncEl.textContent = __('Synced') + ' ' + now.toLocaleTimeString(window.yspLocale || undefined, {hour:'numeric', minute:'2-digit'});
                }
                if (onLoaded) onLoaded(true);
                backgroundSync(scheduleStart, scheduleEnd);
            } else {
                if (onLoaded) onLoaded(false);
                if (!silent) {
                    $('ysp-schedule-list').innerHTML = '<div class="ysp-empty"><div class="ysp-empty-icon">' + escapeHTML(__('Warning:')) + '</div><div class="ysp-empty-text">' + escapeHTML(__('Failed to load schedule.')) + '</div></div>';
                }
            }
        }).fail(function () {
            if (requestId !== state.scheduleRequest || requestedStaffId !== state.staffId || requestedPortalToken !== state.portalToken) {
                if (onLoaded) onLoaded(false);
                return;
            }
            if (onLoaded) onLoaded(false);
            if (!silent) {
                $('ysp-schedule-list').innerHTML = '<div class="ysp-empty"><div class="ysp-empty-icon">' + escapeHTML(__('Offline')) + '</div><div class="ysp-empty-text">' + escapeHTML(__('Network error. Pull down to refresh.')) + '</div></div>';
            }
        });
    }

    /* Square mode: refresh from Square after the schedule is already on screen,
       so opening the app never waits for Square. The server rate-limits this too. */
    const lastBackgroundSync = {};
    function backgroundSync(from, to) {
        const now = Date.now();
        if (yspData.activePlatform !== 'square' || !state.staffId) return;
        const key = (from || '') + '|' + (to || '');
        if (now - (lastBackgroundSync[key] || 0) < 60000) return;
        lastBackgroundSync[key] = now;
        jQuery.post(yspData.ajaxUrl, {
            action: 'yatoon_staff_sync_bookings',
            nonce: yspData.nonce,
            staff_id: state.staffId,
            portal_token: state.portalToken,
            date_from: from || '',
            date_to: to || '',
        }, function (resp) {
            if (resp && resp.success && resp.data && resp.data.ran) loadSchedule(true);
        });
    }

    /* Auto-poll every 60 seconds */
    function startPolling() {
        stopPolling();
        state.pollTimer = setInterval(function () {
            if (state.staffId) loadSchedule(true); // silent = no spinner
        }, POLL_INTERVAL);
    }

    function stopPolling() {
        if (state.pollTimer) {
            clearInterval(state.pollTimer);
            state.pollTimer = null;
        }
    }

    /* Render schedule */
    function statusLabel(status) {
        const labels = {
            confirmed: __('Confirmed'), pending: __('Pending'), arrived: __('Checked in'), in_progress: __('In service'),
            no_show: __('No-show'), cancelled: __('Cancelled'), completed: __('Completed'),
        };
        return labels[status] || String(status || '').replace(/_/g, ' ');
    }

    function statusBadgeHTML(status) {
        const map = {
            confirmed: 'confirmed', pending: 'pending', arrived: 'arrived', in_progress: 'in_progress',
            no_show: 'no_show', cancelled: 'cancelled', completed: 'completed',
        };
        const cls = map[status] || 'pending';
        return `<span class="ysp-status-badge ${cls}">${escapeHTML(statusLabel(status))}</span>`;
    }

    function renderSchedule() {
        renderStaffTabs();
        if (state.calendarMode === 'month') {
            renderMonthView();
            return;
        }
        const iso = state.weekDays[state.tab];
        const bookings = (state.schedule[iso] || []).sort((a, b) =>
            new Date(a.start_time) - new Date(b.start_time)
        );
        if (state.calendarMode === 'list') {
            renderScheduleList();
            return;
        }
        if (state.calendarMode === 'week') {
            renderWeekList();
            return;
        }
        renderTimeline(bookings, $('ysp-schedule-list'), iso);
    }

    function weekBookings() {
        return state.weekDays.flatMap(iso => (state.schedule[iso] || []).map(b => Object.assign({ _date: iso }, b)))
            .sort((a, b) => new Date(a.start_time) - new Date(b.start_time));
    }

    function isStaffVisible(staffId) {
        if (!state.selectedStaffIds || !state.selectedStaffIds.length) {
            return true;
        }
        return state.selectedStaffIds.map(String).includes(String(staffId || state.staffId || '0'));
    }

    function uniqueStaffForTimeline(bookings) {
        const map = new Map();
        bookings.forEach(b => {
            const id = String(b.staff_id || state.staffId || '0');
            if (!map.has(id)) map.set(id, { name: b.staff_name || state.staffName || 'Staff', color: b.staff_color || '' });
        });
        if (!map.size) map.set(String(state.staffId || '0'), { name: state.staffName || 'Staff', color: '' });
        return Array.from(map, ([id, info]) => ({ id, name: info.name, color: info.color }));
    }

    function validStaffColor(color) {
        return /^#[0-9a-f]{6}$/i.test(String(color || '')) ? color : '';
    }

    // 4.9.0: first-visit badge and per-service colour (set in Services).
    function isNewClient(b) {
        if (b && b._groupBookings) return b._groupBookings.some(x => String(x.is_new_client) === '1');
        return !!b && String(b.is_new_client) === '1';
    }
    function newClientBadgeHTML(b) {
        return isNewClient(b) ? ` <span class="ysp-new-client" title="${escapeHTML(__('First visit'))}">${escapeHTML(__('New'))}</span>` : '';
    }
    function serviceColor(b) {
        return validStaffColor(b && b.service_color);
    }

    function staffFilterKey() {
        return 'ysp_staff_filter_' + String(state.staffId || '');
    }

    function staffOrderKey() {
        return 'ysp_staff_order_' + String(state.staffId || '');
    }

    function loadStaffOrder() {
        if (Array.isArray(state.staffOrder)) return state.staffOrder;
        let order = [];
        try {
            const parsed = JSON.parse(localStorage.getItem(staffOrderKey()) || '[]');
            if (Array.isArray(parsed)) order = parsed.map(String);
        } catch (e) {}
        state.staffOrder = order;
        return order;
    }

    function saveStaffOrder() {
        try { localStorage.setItem(staffOrderKey(), JSON.stringify(state.staffOrder || [])); } catch (e) {}
    }

    // Staff columns and tabs follow the order the employees were ticked in Calendar settings.
    function orderedStaffRoster() {
        const roster = (state.staffRoster || []).slice();
        const order = loadStaffOrder();
        if (!order.length) return roster;
        const rank = id => { const i = order.indexOf(String(id)); return i < 0 ? order.length + 1 : i; };
        return roster.map((s, i) => ({ s, i, r: rank(s.id) })).sort((a, b) => a.r - b.r || a.i - b.i).map(x => x.s);
    }

    function saveStaffFilter() {
        try {
            localStorage.setItem(staffFilterKey(), state.selectedStaffIds && state.selectedStaffIds.length ? JSON.stringify(state.selectedStaffIds.map(String)) : 'all');
        } catch (e) {}
    }

    function loadStaffFilter() {
        try {
            const raw = localStorage.getItem(staffFilterKey());
            if (raw === 'all') return null;
            if (raw) {
                const ids = JSON.parse(raw);
                if (Array.isArray(ids) && ids.length) return ids.map(String);
            }
        } catch (e) {}
        return undefined;
    }

    function staffTabCount(staffId) {
        let rows;
        if (state.calendarMode === 'week') {
            rows = weekBookings();
        } else if (state.calendarMode === 'month') {
            return null;
        } else {
            rows = state.schedule[state.weekDays[state.tab]] || [];
        }
        // Count visits (a main service with its add-ons is one appointment), like the day pills and the cards.
        return groupBookingsForDisplay(rows.filter(b => staffId === 'all' || String(b.staff_id || state.staffId || '0') === String(staffId))).length;
    }

    function staffColorFor(staffId, fallback) {
        const row = (state.staffRoster || []).find(s => String(s.id) === String(staffId));
        return validStaffColor(row && row.color) || validStaffColor(fallback) || '#111827';
    }

    function visibleStaffCount() {
        if (!state.permissions.view_all_schedules) return 1;
        if (!state.selectedStaffIds || !state.selectedStaffIds.length) return Math.max(1, (state.staffRoster || []).length);
        return state.selectedStaffIds.length;
    }

    function renderStaffTabs() {
        const wrap = $('ysp-staff-tabs');
        if (!wrap) return;
        if (!state.permissions.view_all_schedules || state.currentView !== 'calendar' || state.staffRoster.length < 2) {
            wrap.style.display = 'none';
            wrap.innerHTML = '';
            return;
        }
        const selected = state.selectedStaffIds && state.selectedStaffIds.length ? String(state.selectedStaffIds[0]) : 'all';
        const countHTML = id => {
            const count = staffTabCount(id);
            return count === null ? '' : `<b class="ysp-staff-tab-count">${count}</b>`;
        };
        const multi = state.selectedStaffIds && state.selectedStaffIds.length > 1;
        wrap.innerHTML = `
            <button type="button" class="ysp-staff-tab ysp-staff-tab-all ${selected === 'all' ? 'active' : ''}" data-staff-tab="all" aria-pressed="${selected === 'all' ? 'true' : 'false'}">${escapeHTML(__('All staff'))}${countHTML('all')}</button>
            ${orderedStaffRoster().map(staff => {
                const active = multi ? state.selectedStaffIds.map(String).includes(String(staff.id)) : selected === String(staff.id);
                return `
                <button type="button" class="ysp-staff-tab ${active ? 'active' : ''}" data-staff-tab="${escapeHTML(staff.id)}" aria-pressed="${active ? 'true' : 'false'}">
                    <i style="background:${validStaffColor(staff.color) || '#111827'}"></i>${escapeHTML(staff.name)}${countHTML(staff.id)}
                </button>
            `;
            }).join('')}
        `;
        wrap.style.display = 'flex';
        wrap.querySelectorAll('[data-staff-tab]').forEach(btn => {
            btn.addEventListener('click', () => {
                state.selectedStaffIds = btn.dataset.staffTab === 'all' ? null : [btn.dataset.staffTab];
                saveStaffFilter();
                renderStaffTabs();
                renderDayTabs();
                renderSchedule();
            });
        });
    }

    function portalTodayIso() {
        return businessDateIso();
    }

    function todayBookings() {
        return (state.schedule[portalTodayIso()] || []).filter(b => isStaffVisible(b.staff_id)).sort((a, b) => new Date(a.start_time) - new Date(b.start_time));
    }

    function todayAppointmentCard(booking, className) {
        const nextAction = visitNextAction(booking);
        const actionHint = nextAction ? nextAction.label : '';
        const needsPrice = checkoutPriceReviewRows(booking).length > 0;
        return `
            <article class="${className}${booking.design_image_url ? ' ysp-has-design' : ''}">
            <button type="button" class="ysp-today-open" data-today-booking="${booking.id}">
                <span class="ysp-next-time">${formatTime(booking.start_time)}</span>
                <span><strong>${escapeHTML(booking.customer_name || __('Appointment'))}</strong><em>${escapeHTML(booking.display_service_name || booking.service_name || __('Service'))}${booking.staff_name && state.permissions.view_all_schedules ? ' - ' + escapeHTML(booking.staff_name) : ''}</em></span>
                <span class="ysp-today-card-meta">${statusBadgeHTML(booking.status)}<em>${escapeHTML(paymentLabel(booking.payment_status))}</em>${needsPrice ? '<b>' + escapeHTML(__('Price to confirm')) + '</b>' : (state.permissions.checkout && Number(booking.balance_due) > 0 ? '<b>' + escapeHTML(__('Due') + ' ' + portalMoney(booking.balance_due, booking.balance_currency)) + '</b>' : '')}</span>
            </button>
            ${state.permissions.update_status && nextAction ? `<button type="button" class="ysp-today-quick" data-today-action="${nextAction.status}" data-booking-id="${booking.id}">${escapeHTML(actionHint)}</button>` : ''}
            ${state.permissions.checkout && String(booking.status) === 'completed' && (needsPrice || Number(booking.balance_due) > 0) ? `<button type="button" class="ysp-today-quick" data-today-checkout="${booking.id}">${escapeHTML(needsPrice ? __('Confirm price') : __('Collect payment'))}</button>` : ''}
            </article>
        `;
    }

    function portalMoney(value, currency) {
        currency = currency || yspData.currency || 'USD';
        try { return new Intl.NumberFormat(undefined, { style: 'currency', currency: currency }).format(Number(value) || 0); }
        catch (error) { return `${Number(value || 0).toFixed(2)} ${currency}`; }
    }

    /** Visit price. Square appointments are priced from the service menu; one that is
     *  still unpriced (already paid or invoiced) shows the menu price as an estimate. */
    function appointmentPriceLabel(booking) {
        const services = booking._groupBookings || [booking];
        if (services.some(service => service.price_needs_review)) return __('Price to confirm');
        const unknown = services.filter(service => service.price_unknown && service.price_estimate == null);
        if (unknown.length && unknown.length === services.length) return __('Price unavailable');
        const estimated = services.some(service => service.price_unknown);
        const total = services.reduce((sum, service) => sum + Math.abs(Number(service.price_unknown ? (service.price_estimate || 0) : service.total_price) || 0), 0);
        const formatted = portalMoney(total, booking.balance_currency);
        return estimated ? __('Est. %s').replace('%s', formatted) : formatted;
    }

    function visitNextAction(booking) {
        const statuses = (booking._groupBookings || [booking]).map(b => String(b.status || '').toLowerCase());
        if (statuses.every(status => ['confirmed', 'pending'].includes(status))) return { status: 'arrived', label: __('Check in') };
        if (statuses.every(status => status === 'arrived')) return { status: 'in_progress', label: __('Start service') };
        if (statuses.every(status => status === 'in_progress')) return { status: 'completed', label: __('Complete') };
        return null;
    }

    // Tap time held for a walk-in: assign the waiting customer to someone, or take them off the list.
    function findWalkinHold(id) {
        const all = state.walkinHolds || {};
        for (const day of Object.keys(all)) {
            const found = (all[day] || []).find(h => String(h.walkin_id) === String(id));
            if (found) return found;
        }
        return null;
    }

    function openWalkinHoldSheet(id) {
        const hold = findWalkinHold(id);
        if (!hold) return;
        const manage = !!(state.permissions.view_all_schedules || state.permissions.create_booking);
        const roster = manage ? (state.staffRoster || []) : [{ id: state.staffId, name: state.staffName }];
        const heldFor = (state.staffRoster || []).find(m => String(m.id) === String(hold.staff_id));
        const options = roster.map(m => `<option value="${escapeHTML(String(m.id))}"${String(m.id) === String(hold.staff_id) ? ' selected' : ''}>${escapeHTML(m.name || '')}</option>`).join('');
        $('ysp-sheet-body').innerHTML = `
            <div class="ysp-settings-panel">
                <div class="ysp-settings-head">
                    <button type="button" class="ysp-settings-close" data-ysp-close="detail" aria-label="${escapeHTML(__('Close'))}">&times;</button>
                    <strong>${escapeHTML(__('Waiting walk-in'))}</strong>
                    <span></span>
                </div>
                <section>
                    <h3>${escapeHTML(hold.name || '')}</h3>
                    <p>${hold.services ? escapeHTML(hold.services) + '<br>' : ''}${escapeHTML(__('Time held'))}: ${escapeHTML(formatTime(hold.start_time))} - ${escapeHTML(formatTime(hold.end_time))}${heldFor ? ' · ' + escapeHTML(heldFor.name || '') : ''}</p>
                    <label>${escapeHTML(__('Assign to'))}
                        <select data-walkin-target>${options}</select>
                    </label>
                    <p><button type="button" class="ysp-small-primary" data-walkin-op="assign">${escapeHTML(__('Assign now'))}</button></p>
                    <p><button type="button" class="ysp-small-danger" data-walkin-op="left">${escapeHTML(__('Take off the waiting list'))}</button></p>
                </section>
            </div>
        `;
        $('ysp-sheet-body').querySelectorAll('[data-walkin-op]').forEach(btn => btn.addEventListener('click', () => {
            const op = btn.dataset.walkinOp;
            if (op === 'left' && !window.confirm(__('Take this customer off the waiting list?'))) return;
            btn.disabled = true;
            jQuery.post(yspData.ajaxUrl, {
                action: 'yatoon_staff_walkin_action',
                nonce: yspData.nonce,
                staff_id: state.staffId,
                portal_token: state.portalToken,
                walkin_id: hold.walkin_id,
                op,
                target_staff_id: ($('ysp-sheet-body').querySelector('[data-walkin-target]') || {}).value || 0,
            }, function (resp) {
                if (!resp || !resp.success) {
                    btn.disabled = false;
                    toast(resp && resp.data && resp.data.message ? resp.data.message : __('Could not save. Please try again.'));
                    loadSchedule(true);
                    return;
                }
                toast(resp.data.message || '');
                closeDetail();
                loadSchedule(true);
            }).fail(function () {
                btn.disabled = false;
                toast(__('Could not save. Please try again.'));
            });
        }));
        $('ysp-detail-overlay').classList.add('open', 'ysp-settings-overlay');
        document.body.classList.add('ysp-overlay-lock');
    }

    document.addEventListener('click', function (e) {
        const target = e.target.closest ? e.target.closest('[data-walkin-hold]') : null;
        if (target) openWalkinHoldSheet(target.dataset.walkinHold);
    });
    document.addEventListener('keydown', function (e) {
        if (e.key !== 'Enter' && e.key !== ' ') return;
        const target = e.target.closest ? e.target.closest('[data-walkin-hold]') : null;
        if (target) { e.preventDefault(); openWalkinHoldSheet(target.dataset.walkinHold); }
    });

    function renderToday() {
        const list = $('ysp-schedule-list');
        const bookings = groupBookingsForDisplay(todayBookings());
        const now = Date.now();
        const terminalStatuses = ['completed', 'no_show', 'cancelled'];
        const inProgress = bookings.filter(b => ['arrived', 'in_progress'].includes(String(b.status || '').toLowerCase()));
        const next = bookings.find(b => new Date(b.start_time).getTime() >= now && !['arrived', 'in_progress'].concat(terminalStatuses).includes(String(b.status || '').toLowerCase()));
        const unpaid = bookings.filter(b => !['no_show', 'cancelled'].includes(String(b.status || '').toLowerCase()) && Number(b.balance_due) > 0).length;
        const late = bookings.filter(b => new Date(b.start_time).getTime() < now && !['arrived', 'in_progress'].concat(terminalStatuses).includes(String(b.status || '').toLowerCase())).length;
        // Time the walk-in line is holding for the team: shown here too, so the day's plan is not only on the calendar.
        const todayHolds = dayHolds(portalTodayIso()).sort((x, y) => x.start_time - y.start_time);
        const holdStaffName = id => ((state.staffRoster || []).find(m => String(m.id) === String(id)) || {}).name || '';
        const holdsSection = todayHolds.length ? `
                <section class="ysp-today-agenda">
                    <div class="ysp-today-section-title"><h3>${escapeHTML(__('Held for walk-ins'))}</h3><span>${escapeHTML(__('%d total').replace('%d', todayHolds.length))}</span></div>
                    ${todayHolds.map(h => `<div class="ysp-card ysp-hold-card"${h.walkin_id ? ' data-walkin-hold="' + h.walkin_id + '" role="button" tabindex="0"' : ''}><div class="ysp-card-row1"><div class="ysp-card-time">${formatTime(h.start_time)} - ${formatTime(h.end_time)}</div><span class="ysp-hold-tag">${escapeHTML(h.label || '')}</span></div>${visibleStaffCount() > 1 && holdStaffName(h.staff_id) ? `<div class="ysp-card-staff">${escapeHTML(holdStaffName(h.staff_id))}</div>` : ''}<div class="ysp-card-customer">${escapeHTML(h.name || '')}</div>${h.services ? `<div class="ysp-card-service">${escapeHTML(h.services)}</div>` : ''}</div>`).join('')}
                </section>` : '';
        list.innerHTML = `
            <div class="ysp-today-view">
                <div class="ysp-today-head">
                    <span>${escapeHTML(String(state.staffRole || '').toLowerCase() === 'manager' ? __('Manager workspace') : __('Staff workspace'))}</span>
                    <h2>${escapeHTML(__(new Date().getHours() < 12 ? 'Good morning, %s' : (new Date().getHours() < 18 ? 'Good afternoon, %s' : 'Good evening, %s'))).replace('%s', escapeHTML(state.staffName || ''))}</h2>
                </div>
                <div class="ysp-today-metrics">
                    <div><span>${escapeHTML(__('Appointments'))}</span><strong>${bookings.length}</strong></div>
                    <div><span>${escapeHTML(__('Payment due'))}</span><strong>${unpaid}</strong></div>
                    <div><span>${escapeHTML(__('No-show'))}</span><strong>${bookings.filter(b => b.status === 'no_show').length}</strong></div>
                    <div class="${late ? 'attention' : ''}"><span>${escapeHTML(__('Late'))}</span><strong>${late}</strong></div>
                </div>
                ${inProgress.length ? `<section class="ysp-today-current"><div class="ysp-today-section-title"><h3>${escapeHTML(__('Checked in'))}</h3><span>${escapeHTML(_n('%d client', '%d clients', inProgress.length).replace('%d', inProgress.length))}</span></div>${inProgress.map(b => todayAppointmentCard(b, 'ysp-next-client ysp-today-current-card')).join('')}</section>` : ''}
                <section class="ysp-today-next">
                    <div class="ysp-today-section-title"><h3>${escapeHTML(__('Next client'))}</h3><button type="button" data-open-calendar>${escapeHTML(__('Calendar'))}</button></div>
                    ${next ? todayAppointmentCard(next, 'ysp-next-client') : '<div class="ysp-today-open"><strong>' + escapeHTML(__('No more appointments')) + '</strong><span>' + escapeHTML(__('Your schedule is clear for the rest of today.')) + '</span></div>'}
                </section>
                <section class="ysp-today-agenda">
                    <div class="ysp-today-section-title"><h3>${escapeHTML(__('Today'))}</h3><span>${escapeHTML(__('%d total').replace('%d', bookings.length))}</span></div>
                    ${bookings.length ? bookings.map(b => todayAppointmentCard(b, 'ysp-next-client ysp-today-agenda-card')).join('') : `<div class="ysp-today-open ysp-today-empty-actions"><strong>${escapeHTML(__('Open day'))}</strong><span>${escapeHTML(__('No appointments are booked today.'))}</span><div>${state.permissions.create_booking ? '<button type="button" class="ysp-small-primary" data-today-add="1">' + escapeHTML(__('Add appointment')) + '</button>' : ''}<button type="button" class="ysp-mini-ghost" data-today-tomorrow="1">${escapeHTML(__('View tomorrow'))}</button></div></div>`}
                </section>
                ${holdsSection}
            </div>
        `;
        list.querySelectorAll('[data-today-booking]').forEach(btn => {
            btn.addEventListener('click', () => {
                const booking = bookings.find(b => String(b.id) === String(btn.dataset.todayBooking));
                if (booking) openDetail(booking);
            });
        });
        list.querySelectorAll('[data-today-action]').forEach(btn => btn.addEventListener('click', () => {
            const booking = bookings.find(b => String(b.id) === String(btn.dataset.bookingId));
            if (!booking || btn.disabled) return;
            btn.disabled = true;
            state.activeBooking = booking;
            updateStatus(booking._isGroup ? booking._groupBookings.map(b => b.id) : booking.id, btn.dataset.todayAction);
        }));
        list.querySelectorAll('[data-today-checkout]').forEach(btn => btn.addEventListener('click', () => {
            const booking = bookings.find(b => String(b.id) === String(btn.dataset.todayCheckout));
            if (booking) openCheckoutSheet(booking);
        }));
        const calendarBtn = list.querySelector('[data-open-calendar]');
        if (calendarBtn) calendarBtn.addEventListener('click', () => switchPortalView('calendar'));
        const addBtn = list.querySelector('[data-today-add]');
        if (addBtn) addBtn.addEventListener('click', () => openBookingEditor(null));
        const tomorrowBtn = list.querySelector('[data-today-tomorrow]');
        if (tomorrowBtn) tomorrowBtn.addEventListener('click', () => {
            switchPortalView('calendar');
            viewTomorrow();
        });
    }

    /**
     * When a customer books multiple services in one visit (e.g. Gel Manicure
     * + Regular Pedicure back to back), each service is its own row in the
     * database but they share a group_booking_id. Merge those into a single
     * display card - matching Square's calendar - instead of showing two
     * separate blocks with the same customer name.
     *
     * As a fallback for bookings that don't have a group_booking_id set
     * (older data, or edge cases where the link wasn't recorded), also merge
     * rows that are unmistakably the same visit: same customer, same staff,
     * and the exact same start time. This is intentionally strict (exact
     * time match, not just "close together") so it won't accidentally merge
     * two different customers' back-to-back appointments.
     */
    function groupBookingsForDisplay(bookings) {
        const buckets = new Map();
        bookings.forEach(b => {
            const customer = [b.customer_name, b.customer_email, b.customer_phone].map(v => String(v || '').trim().toLowerCase());
            const visit = b.square_booking_id ? `square:${b.square_booking_id}`
                : b.group_booking_id ? `group:${b.group_booking_id}`
                : `legacy:${new Date(b.start_time).getTime()}`;
            const key = JSON.stringify([customer.some(Boolean) ? visit : `booking:${b.id}`, String(b.staff_id || 0), String(b.location_id || 0), customer]);
            if (!buckets.has(key)) buckets.set(key, []);
            buckets.get(key).push(b);
        });
        const result = [...buckets.values()].map(group => {
            const sorted = group.slice().sort((a, b) => new Date(a.start_time) - new Date(b.start_time) || Number(a.service_order || 0) - Number(b.service_order || 0) || Number(a.id) - Number(b.id));
            const merged = Object.assign({}, sorted[0]);
            const unique = values => [...new Set(values.filter(Boolean))];
            merged.display_service_name = unique(sorted.map(x => {
                const service = x.service_name || __('Service');
                const label = x.option_names && x.option_names !== service ? `${service} — ${x.option_names}` : service;
                return x.square_extra_note ? `${label} · ${x.square_extra_note}` : label;
            })).join(', ');
            if (group.length === 1) return merged;
            merged._isGroup = true;
            merged._groupBookings = sorted;
            merged.start_time = Math.min(...sorted.map(x => new Date(x.start_time).getTime()));
            merged.end_time = Math.max(...sorted.map(x => new Date(x.end_time).getTime()));
            merged.total_price = sorted.reduce((sum, x) => sum + (parseFloat(x.total_price) || 0), 0);
            const balanceScopes = new Map();
            sorted.forEach(x => {
                const scope = x.balance_scope || `booking:${x.id}`;
                balanceScopes.set(scope, Math.max(balanceScopes.get(scope) || 0, Number(x.balance_due) || 0));
            });
            merged.balance_due = [...balanceScopes.values()].reduce((sum, balance) => sum + balance, 0);
            merged.service_name = unique(sorted.map(x => x.service_name || __('Service'))).join(', ');
            merged.option_names = unique(sorted.map(x => x.option_names)).join(', ');
            merged.notes = unique(sorted.map(x => x.notes)).join('\n');
            merged.design_image_url = sorted.map(x => x.design_image_url).find(Boolean) || '';
            const statuses = unique(sorted.map(x => x.status || 'pending'));
            merged.status = statuses.length === 1 ? statuses[0] : 'mixed';
            const payments = unique(sorted.map(x => x.payment_status || 'unpaid'));
            merged.payment_status = payments.includes('unpaid') ? 'unpaid' : payments.length === 1 ? payments[0] : 'mixed';
            return merged;
        });
        return result.sort((a, b) => new Date(a.start_time) - new Date(b.start_time));
    }


    // Time the walk-in line is holding for a team member: faint blocks, not appointments.
    function dayHolds(iso) {
        return ((state.walkinHolds || {})[iso] || []).filter(h => isStaffVisible(h.staff_id));
    }

    function renderTimeline(bookings, list, iso) {
        bookings = groupBookingsForDisplay(bookings.filter(b => isStaffVisible(b.staff_id)));
        const staffColsRaw = state.permissions.view_all_schedules && state.staffRoster.length ? orderedStaffRoster() : [{ id: String(state.staffId), name: state.staffName || 'Staff' }];
        const staffCols = staffColsRaw.filter(s => isStaffVisible(s.id));
        const bookingStarts = bookings.map(b => businessWallDate(b.start_time));
        const bookingEnds = bookings.map(b => businessWallDate(b.end_time));
        const holds = dayHolds(iso);
        holds.forEach(h => { bookingStarts.push(businessWallDate(h.start_time)); bookingEnds.push(businessWallDate(h.end_time)); });
        const startHour = bookingStarts.length
            ? Math.max(6, Math.min(...bookingStarts.map(d => d.getHours())) - 1)
            : 9;
        const endHour = bookingEnds.length
            ? Math.min(22, Math.max(...bookingEnds.map(d => d.getHours() + (d.getMinutes() ? 1 : 0))) + 1)
            : 18;
        const compactTimeline = window.matchMedia && window.matchMedia('(max-width: 640px)').matches;
        const desktopTimeline = window.matchMedia && window.matchMedia('(min-width: 900px)').matches;
        const hourHeight = compactTimeline ? 72 : (desktopTimeline ? 80 : 76);
        const timeColWidth = compactTimeline ? 42 : 56;
        const staffColMin = compactTimeline && staffCols.length === 1 ? 260 : (compactTimeline ? 150 : (desktopTimeline ? 220 : 180));
        const totalHeight = (endHour - startHour) * hourHeight;
        const nextBooking = bookings.find(b => new Date(b.start_time) >= new Date());
        const unpaidCount = bookings.filter(b => !b.payment_status || b.payment_status === 'unpaid').length;

        if (!bookings.length && !holds.length && !state.permissions.create_booking) {
            renderScheduleList();
            return;
        }

        list.innerHTML = `
            <div class="ysp-date-heading">${formatDate(iso)}</div>
            ${!bookings.length ? `
            <div class="ysp-empty ysp-empty-actionable">
                <div class="ysp-empty-icon">${escapeHTML(__('Open'))}</div>
                <div class="ysp-empty-text">${escapeHTML(__('No appointments are booked for this day.'))}</div>
                <div class="ysp-empty-actions">
                    ${state.permissions.create_booking ? '<button type="button" class="ysp-small-primary" data-empty-add="1">' + escapeHTML(__('Add appointment')) + '</button>' : ''}
                    <button type="button" class="ysp-mini-ghost" data-empty-tomorrow="1">${escapeHTML(__('View tomorrow'))}</button>
                </div>
            </div>` : ''}
            <div class="ysp-insight-strip">
                <div class="ysp-insight-card">
                    <span>${escapeHTML(__('Appointments'))}</span>
                    <strong>${bookings.length}</strong>
                </div>
                <div class="ysp-insight-card">
                    <span>${escapeHTML(__('Next up'))}</span>
                    <strong>${nextBooking ? formatTime(nextBooking.start_time) : 'Open'}</strong>
                </div>
                <div class="ysp-insight-card">
                    <span>${escapeHTML(__('Checkout'))}</span>
                    <strong>${unpaidCount}</strong>
                </div>
            </div>
            <div class="ysp-calendar-shell">
                <div class="ysp-calendar-head" style="--ysp-staff-count:${staffCols.length};grid-template-columns:${timeColWidth}px repeat(${staffCols.length}, minmax(${staffColMin}px, 1fr));">
                    <div class="ysp-time-head"></div>
                    ${staffCols.map(s => `<div class="ysp-staff-head">${escapeHTML(s.name)}</div>`).join('')}
                </div>
                <div class="ysp-calendar-grid" style="--ysp-staff-count:${staffCols.length};grid-template-columns:${timeColWidth}px repeat(${staffCols.length}, minmax(${staffColMin}px, 1fr));height:${totalHeight}px;">
                    <div class="ysp-time-rail">
                        ${Array.from({ length: endHour - startHour + 1 }, (_, i) => `<div class="ysp-hour-label" style="top:${i * hourHeight}px">${formatHour(startHour + i)}</div>`).join('')}
                    </div>
                    ${staffCols.map(s => `
                        <div class="ysp-staff-col" data-staff-id="${s.id}">
                            ${Array.from({ length: endHour - startHour }, (_, i) => `<button type="button" class="ysp-time-slot" data-hour="${startHour + i}" style="top:${i * hourHeight}px;height:${hourHeight}px;"></button>`).join('')}
                        </div>
                    `).join('')}
                </div>
            </div>
        `;

        const emptyAdd = list.querySelector('[data-empty-add]');
        if (emptyAdd) emptyAdd.addEventListener('click', () => openBookingEditor(null));
        const emptyTomorrow = list.querySelector('[data-empty-tomorrow]');
        if (emptyTomorrow) emptyTomorrow.addEventListener('click', viewTomorrow);

        document.querySelectorAll('.ysp-time-slot').forEach(slot => {
            slot.addEventListener('click', function() {
                if (!state.permissions.create_booking) return;
                const staffId = this.closest('.ysp-staff-col').dataset.staffId;
                openBookingEditor(null, {
                    staff_id: staffId,
                    start_time: isoForSelectedDay(parseInt(this.dataset.hour, 10), 0).getTime(),
                });
            });
        });

        function layoutTimelineBookings(items) {
            const sorted = items.slice().sort((a, b) => new Date(a.start_time) - new Date(b.start_time));
            const lanes = [];
            return sorted.map(item => {
                const start = new Date(item.start_time).getTime();
                const end = new Date(item.end_time).getTime();
                let lane = lanes.findIndex(laneEnd => laneEnd <= start);
                if (lane < 0) {
                    lane = lanes.length;
                    lanes.push(end);
                } else {
                    lanes[lane] = end;
                }
                return { booking: item, lane, laneCount: 1 };
            }).map((entry, _, arranged) => {
                const start = new Date(entry.booking.start_time).getTime();
                const end = new Date(entry.booking.end_time).getTime();
                const overlapping = arranged.filter(other => {
                    const otherStart = new Date(other.booking.start_time).getTime();
                    const otherEnd = new Date(other.booking.end_time).getTime();
                    return otherStart < end && otherEnd > start;
                });
                entry.laneCount = Math.max(1, ...overlapping.map(other => other.lane + 1));
                return entry;
            });
        }

        staffCols.forEach((staff) => {
            const col = Array.from(list.querySelectorAll('.ysp-staff-col')).find(el => String(el.dataset.staffId) === String(staff.id));
            if (!col) return;
            holds.filter(h => String(h.staff_id) === String(staff.id)).forEach(h => {
                const start = businessWallDate(h.start_time);
                const end = businessWallDate(h.end_time);
                const top = Math.max(0, ((start.getHours() + start.getMinutes() / 60) - startHour) * hourHeight);
                const minutes = Math.max(15, (end - start) / 60000);
                const height = Math.min(Math.max(compactTimeline ? 34 : 44, (minutes / 60) * hourHeight), Math.max(0, totalHeight - top));
                const block = document.createElement('div');
                block.className = 'ysp-timeline-hold';
                if (h.walkin_id) { block.dataset.walkinHold = String(h.walkin_id); block.setAttribute('role', 'button'); block.tabIndex = 0; }
                block.style.setProperty('top', top + 'px', 'important');
                block.style.setProperty('height', height + 'px', 'important');
                block.innerHTML = `
                    <span class="ysp-hold-tag">${escapeHTML(h.label || '')}</span>
                    <strong>${formatTime(h.start_time)} ${escapeHTML(h.name || '')}</strong>
                    ${h.services ? `<span>${escapeHTML(h.services)}</span>` : ''}
                `;
                col.appendChild(block);
            });
        });

        staffCols.forEach((staff, index) => {
            const col = Array.from(list.querySelectorAll('.ysp-staff-col')).find(el => String(el.dataset.staffId) === String(staff.id));
            if (!col) return;
            layoutTimelineBookings(bookings.filter(b => String(b.staff_id || state.staffId) === String(staff.id))).forEach(entry => {
                const b = entry.booking;
                const start = businessWallDate(b.start_time);
                const end = businessWallDate(b.end_time);
                const rawTop = Math.max(0, ((start.getHours() + start.getMinutes() / 60) - startHour) * hourHeight);
                const durationMinutes = Math.max(0, (end - start) / 60000);
                const visualMinutes = Math.min(durationMinutes || 45, compactTimeline ? 75 : 90);
                const height = Math.max(compactTimeline ? 34 : 54, (visualMinutes / 60) * hourHeight);
                const top = Math.min(rawTop, Math.max(0, totalHeight - Math.min(height, totalHeight)));
                const laneGap = 4;
                const laneWidth = 100 / entry.laneCount;
                const card = document.createElement('button');
                card.type = 'button';
                const staffColor = validStaffColor(staff.color) || validStaffColor(b.staff_color);
                card.className = 'ysp-timeline-booking' + (staffColor ? '' : ' ysp-timeline-color-' + (index % 5)) + (b.design_image_url ? ' ysp-has-design' : '');
                if (staffColor) card.style.background = staffColor;
                if (serviceColor(b)) { card.classList.add('ysp-has-service-color'); card.style.setProperty('--ysp-service-color', serviceColor(b)); }
                card.style.setProperty('top', top + 'px', 'important');
                card.style.setProperty('height', Math.min(height, totalHeight - top) + 'px', 'important');
                card.style.setProperty('left', `calc(${entry.lane * laneWidth}% + ${entry.lane ? laneGap / 2 : 0}px)`, 'important');
                card.style.setProperty('right', 'auto', 'important');
                card.style.setProperty('width', `calc(${laneWidth}% - ${entry.laneCount > 1 ? laneGap : 0}px)`, 'important');
                if (compactTimeline && durationMinutes < 45) {
                    card.classList.add('is-short');
                }
                if (durationMinutes < 75) {
                    card.classList.add('is-compact');
                }
                card.innerHTML = `
                    <span class="ysp-timeline-time">${formatTime(b.start_time)}</span>
                    <strong>${escapeHTML(b.customer_name || __('Appointment'))}${newClientBadgeHTML(b)}</strong>
                    <span>${escapeHTML(b.display_service_name || b.service_name || __('Service'))}</span>
                    <span class="ysp-timeline-meta">${escapeHTML(paymentLabel(b.payment_status))}</span>
                `;
                card.addEventListener('click', function(e) {
                    e.stopPropagation();
                    openDetail(b);
                });
                col.appendChild(card);
            });
        });
    }

    function renderScheduleList() {
        const iso = state.weekDays[state.tab];
        const bookings = groupBookingsForDisplay((state.schedule[iso] || []).filter(b => isStaffVisible(b.staff_id)).sort((a, b) =>
            new Date(a.start_time) - new Date(b.start_time)
        ));
        const list = $('ysp-schedule-list');

        if (!bookings.length && !dayHolds(iso).length) {
            list.innerHTML = `<div class="ysp-empty">
                <div class="ysp-empty-icon">${escapeHTML(__('Open'))}</div>
                <div class="ysp-empty-text">${escapeHTML(__('No appointments are booked for this day.'))}</div>
                <div class="ysp-empty-actions">
                    ${state.permissions.create_booking ? '<button type="button" class="ysp-small-primary" data-empty-add="1">' + escapeHTML(__('Add appointment')) + '</button>' : ''}
                    <button type="button" class="ysp-mini-ghost" data-empty-tomorrow="1">${escapeHTML(__('View tomorrow'))}</button>
                </div>
            </div>`;
            const emptyAdd = list.querySelector('[data-empty-add]');
            if (emptyAdd) emptyAdd.addEventListener('click', () => openBookingEditor(null));
            const emptyTomorrow = list.querySelector('[data-empty-tomorrow]');
            if (emptyTomorrow) emptyTomorrow.addEventListener('click', viewTomorrow);
            return;
        }

        const showStaffChip = visibleStaffCount() > 1;
        const holdCards = dayHolds(iso).map(h => `<div class="ysp-card ysp-hold-card"${h.walkin_id ? ' data-walkin-hold="' + h.walkin_id + '" role="button" tabindex="0"' : ''}><div class="ysp-card-row1"><div class="ysp-card-time">${formatTime(h.start_time)} - ${formatTime(h.end_time)}</div><span class="ysp-hold-tag">${escapeHTML(h.label || '')}</span></div><div class="ysp-card-customer">${escapeHTML(h.name || '')}</div>${h.services ? `<div class="ysp-card-service">${escapeHTML(h.services)}</div>` : ''}</div>`).join('');
        list.innerHTML = `<div class="ysp-date-heading">${formatDate(iso)}${showStaffChip ? ` <span class="ysp-date-count">${escapeHTML(__('%d appointments').replace('%d', bookings.length))}</span>` : ''}</div>`;
        bookings.forEach(b => {
            const card = document.createElement('div');
            card.className = 'ysp-card' + (b.design_image_url ? ' ysp-has-design' : '') + (serviceColor(b) ? ' ysp-has-service-color' : '');
            if (serviceColor(b)) card.style.setProperty('--ysp-service-color', serviceColor(b));
            card.dataset.bookingId = b.id;
            const duration = Math.round((new Date(b.end_time) - new Date(b.start_time)) / 60000);
            card.innerHTML = `
                <div class="ysp-card-row1">
                    <div>
                        <div class="ysp-card-time">${formatTime(b.start_time)}</div>
                        <div class="ysp-card-duration">${escapeHTML(__('%d min').replace('%d', duration))}</div>
                    </div>
                    ${statusBadgeHTML(b.status)}
                </div>
                ${showStaffChip && b.staff_name ? `<div class="ysp-card-staff"><i style="background:${staffColorFor(b.staff_id, b.staff_color)}"></i>${escapeHTML(b.staff_name)}</div>` : ''}
                <div class="ysp-card-customer">${escapeHTML(b.customer_name)}${newClientBadgeHTML(b)}</div>
                <div class="ysp-card-service">${escapeHTML(b.display_service_name || b.service_name || __('Service'))}${!showStaffChip && state.permissions.view_all_schedules && b.staff_name ? ' - ' + escapeHTML(b.staff_name) : ''}</div>
                <div class="ysp-card-price">${escapeHTML(appointmentPriceLabel(b))}</div>
                ${b.notes ? `<div class="ysp-card-notes">${escapeHTML(b.notes)}</div>` : ''}
            `;
            card.addEventListener('click', () => openDetail(b));
            list.appendChild(card);
        });
        if (holdCards) list.insertAdjacentHTML('beforeend', holdCards);
    }

    function renderWeekList() {
        const list = $('ysp-schedule-list');
        const bookings = weekBookings().filter(b => isStaffVisible(b.staff_id));
        if (!bookings.length) {
            list.innerHTML = `<div class="ysp-empty"><div class="ysp-empty-icon">${escapeHTML(__('Open'))}</div><div class="ysp-empty-text">${escapeHTML(__('No appointments match this calendar view.'))}</div></div>`;
            return;
        }
        const grouped = new Map();
        bookings.forEach(b => {
            const key = b._date || state.weekDays[state.tab];
            if (!grouped.has(key)) grouped.set(key, []);
            grouped.get(key).push(b);
        });
        grouped.forEach((dayBookings, key) => grouped.set(key, groupBookingsForDisplay(dayBookings)));
        list.innerHTML = Array.from(grouped, ([iso, dayBookings]) => `
            <div class="ysp-week-group">
                <div class="ysp-date-heading">${formatDate(iso)}</div>
                <div class="ysp-client-list">
                    ${dayBookings.map(b => `
                        <button type="button" class="ysp-client-card${b.design_image_url ? ' ysp-has-design' : ''}" data-week-booking="${b.id}">
                            <span class="ysp-client-avatar">${formatTime(b.start_time).replace(':00', '')}</span>
                            <span class="ysp-client-main">
                                <strong>${escapeHTML(b.customer_name || __('Appointment'))}${newClientBadgeHTML(b)}</strong>
                                <span>${escapeHTML(b.display_service_name || b.service_name || __('Service'))}${b.staff_name ? ' - ' + escapeHTML(b.staff_name) : ''}</span>
                            </span>
                            <span class="ysp-client-meta">${escapeHTML(paymentLabel(b.payment_status))}</span>
                        </button>
                    `).join('')}
                </div>
            </div>
        `).join('');
        list.querySelectorAll('[data-week-booking]').forEach(btn => {
            btn.addEventListener('click', () => {
                const allGrouped = Array.from(grouped.values()).flat();
                const booking = allGrouped.find(b => String(b.id) === String(btn.dataset.weekBooking));
                openDetail(booking);
            });
        });
    }

    /* Simplified month calendar (for staff who just need to see when they have appointments) */
    function renderMonthView() {
        const list = $('ysp-schedule-list');
        const info = monthGridInfo(state.monthAnchor);
        const todayIso = portalTodayIso();
        if (!state.selectedDate || state.selectedDate < info.monthStart || state.selectedDate > info.monthEnd) {
            state.selectedDate = (todayIso >= info.monthStart && todayIso <= info.monthEnd) ? todayIso : info.monthStart;
        }
        const weekdayLabels = ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'];

        const cellsHtml = info.cells.map(cell => {
            const dayBookings = cell.inMonth ? groupBookingsForDisplay((state.schedule[cell.iso] || []).filter(b => isStaffVisible(b.staff_id))) : [];
            const dayNum = parseInt(cell.iso.split('-')[2], 10);
            const classes = ['ysp-month-cell'];
            if (!cell.inMonth) classes.push('is-outside');
            if (cell.iso === todayIso) classes.push('is-today');
            if (cell.iso === state.selectedDate) classes.push('is-selected');
            if (dayBookings.some(b => b.design_image_url)) classes.push('has-design');
            return `
                <button type="button" class="${classes.join(' ')}" data-month-day="${cell.iso}">
                    <span class="ysp-month-daynum">${dayNum}</span>
                    ${dayBookings.length ? `<span class="ysp-month-dot-row">${dayBookings.slice(0, 3).map(() => '<span class="ysp-month-dot"></span>').join('')}${dayBookings.length > 3 ? `<span class="ysp-month-more">+${dayBookings.length - 3}</span>` : ''}</span>` : ''}
                </button>
            `;
        }).join('');

        const selectedBookings = groupBookingsForDisplay((state.schedule[state.selectedDate] || [])
            .filter(b => isStaffVisible(b.staff_id))
            .sort((a, b) => new Date(a.start_time) - new Date(b.start_time)));

        list.innerHTML = `
            <div class="ysp-month-header">
                <button type="button" class="ysp-week-nav" data-month-prev>${escapeHTML(__('Prev'))}</button>
                <strong class="ysp-month-label">${info.label}</strong>
                <button type="button" class="ysp-week-nav" data-month-next>${escapeHTML(__('Next'))}</button>
            </div>
            <div class="ysp-month-weekday-row">
                ${weekdayLabels.map(w => `<span>${w}</span>`).join('')}
            </div>
            <div class="ysp-month-grid">${cellsHtml}</div>
            <div class="ysp-month-agenda">
                <div class="ysp-date-heading">${formatDate(state.selectedDate)}</div>
                ${!selectedBookings.length ? `
                    <div class="ysp-empty">
                        <div class="ysp-empty-icon">${escapeHTML(__('Open'))}</div>
                        <div class="ysp-empty-text">${escapeHTML(__('No appointments this day.'))}</div>
                    </div>
                ` : selectedBookings.map(b => `
                    <button type="button" class="ysp-client-card${b.design_image_url ? ' ysp-has-design' : ''}" data-month-booking="${b.id}">
                        <span class="ysp-client-avatar">${formatTime(b.start_time).replace(':00', '')}</span>
                        <span class="ysp-client-main">
                            <strong>${escapeHTML(b.customer_name || __('Appointment'))}</strong>
                            <span>${escapeHTML(b.display_service_name || b.service_name || __('Service'))}${state.permissions.view_all_schedules && b.staff_name ? ' - ' + escapeHTML(b.staff_name) : ''}</span>
                        </span>
                        <span class="ysp-client-meta">${escapeHTML(paymentLabel(b.payment_status))}</span>
                    </button>
                `).join('')}
            </div>
        `;

        list.querySelector('[data-month-prev]').addEventListener('click', () => changeMonth(-1));
        list.querySelector('[data-month-next]').addEventListener('click', () => changeMonth(1));
        list.querySelectorAll('[data-month-day]').forEach(btn => {
            btn.addEventListener('click', () => {
                const iso = btn.dataset.monthDay;
                if (iso < info.monthStart) {
                    state.selectedDate = iso;
                    changeMonth(-1);
                } else if (iso > info.monthEnd) {
                    state.selectedDate = iso;
                    changeMonth(1);
                } else {
                    state.selectedDate = iso;
                    renderMonthView();
                }
            });
        });
        list.querySelectorAll('[data-month-booking]').forEach(btn => {
            btn.addEventListener('click', () => {
                const booking = selectedBookings.find(b => String(b.id) === String(btn.dataset.monthBooking));
                if (booking) openDetail(booking);
            });
        });
    }

    /* Clients and messages */
    function loadClients(term = '', done, offset = 0, opts = {}) {
        const req = {
            action: 'yatoon_staff_get_clients',
            nonce: yspData.nonce,
            staff_id: state.staffId,
            portal_token: state.portalToken,
            term,
            offset,
        };
        if (opts.sort) { req.sort = opts.sort; }
        if (opts.limit) { req.limit = opts.limit; }
        if (opts.fresh) { req.fresh = 1; }
        jQuery.post(yspData.ajaxUrl, req, function(resp) {
            if (!resp.success) {
                toast(resp.data && resp.data.message ? resp.data.message : __('Could not load clients'));
                if (done) done([]);
                return;
            }
            const rows = resp.data.clients || [];
            if (offset > 0) {
                const seen = new Set(state.clients.map(c => String(c.id)));
                state.clients = state.clients.concat(rows.filter(c => !seen.has(String(c.id))));
            } else {
                state.clients = rows;
                state.clientStats = resp.data.stats || null;
                state.clientLetters = resp.data.letters || null;
            }
            state.permissions = Object.assign({}, state.permissions, resp.data.permissions || {});
            updatePermissionUI();
            if (done) done(state.clients, Object.assign({}, resp.data || {}, { stats: state.clientStats }));
        }).fail(function() {
            toast(__('Network error'));
            if (done) done([]);
        });
    }

    function clientById(id) {
        return state.clients.find(c => String(c.id) === String(id));
    }

    function clientFromBooking(booking) {
        const email = String(booking.customer_email || '').toLowerCase();
        const phone = String(booking.customer_phone || '').replace(/\D/g, '');
        const byId = booking.client_id ? state.clients.find(c => String(c.id) === String(booking.client_id)) : null;
        const emailMatches = email ? state.clients.filter(c => String(c.customer_email || '').toLowerCase() === email) : [];
        const phoneMatches = phone ? state.clients.filter(c => String(c.customer_phone || '').replace(/\D/g, '').replace(/^1(?=\d{10}$)/, '') === phone.replace(/^1(?=\d{10}$)/, '')) : [];
        const match = byId || (emailMatches.length === 1 ? emailMatches[0] : emailMatches.length ? null : phoneMatches.length === 1 ? phoneMatches[0] : null);
        return match || {
            id: booking.client_id || 0,
            booking_id: booking.id,
            customer_name: booking.customer_name || __('Appointment'),
            customer_email: booking.customer_email || '',
            customer_phone: booking.customer_phone || '',
            allergies: booking.client_allergies || '',
            preferences: booking.client_preferences || '',
            notes: booking.client_notes || '',
            tags: booking.client_tags || '',
            booking_count: booking.client_booking_count || 0,
            last_booking: booking.client_last_booking || booking.start_time || '',
        };
    }

    function renderClientsView() {
        const list = $('ysp-schedule-list');
        list.innerHTML = `
            <div class="ysp-app-view-head">
                <div>
                    <div class="ysp-date-heading">${escapeHTML(__('Customers'))}</div>
                    <p class="ysp-view-sub">${escapeHTML(__('Client profiles, notes, and contact shortcuts.'))}</p>
                </div>
                ${state.permissions.manage_clients ? '<button type="button" class="ysp-small-primary" id="ysp-add-client-btn">' + escapeHTML(__('Add')) + '</button>' : ''}
            </div>
            <input id="ysp-client-search" class="ysp-editor-input ysp-search-input" type="search" placeholder="${escapeHTML(__('Search name, phone, or email'))}">
            <div class="ysp-sort-bar" id="ysp-client-sort" role="group">
                ${CLIENT_SORTS.map(o => '<button type="button" data-client-sort="' + o[0] + '" class="' + (state.clientSort === o[0] ? 'active' : '') + '">' + escapeHTML(o[1]()) + '</button>').join('')}
            </div>
            <div class="ysp-insight-strip ysp-client-insights" id="ysp-client-insights">
                <div class="ysp-insight-card"><span>${escapeHTML(__('Total clients'))}</span><strong>-</strong></div>
                <div class="ysp-insight-card"><span>${escapeHTML(__('With phone'))}</span><strong>-</strong></div>
                <div class="ysp-insight-card"><span>${escapeHTML(__('Repeat visits'))}</span><strong>-</strong></div>
            </div>
            <div class="ysp-client-list" id="ysp-client-list"><div class="ysp-loading-wrap"><div class="ysp-spinner"></div></div></div>
        `;
        if ($('ysp-add-client-btn')) $('ysp-add-client-btn').addEventListener('click', () => openClientEditor(null));
        $('ysp-client-search').addEventListener('input', debounce(function() {
            loadClients($('ysp-client-search').value.trim(), renderClientList, 0, { sort: state.clientSort });
        }, 250));
        $('ysp-client-sort').querySelectorAll('[data-client-sort]').forEach(btn => {
            btn.addEventListener('click', () => {
                if (state.clientSort === btn.dataset.clientSort) { return; }
                state.clientSort = btn.dataset.clientSort;
                try { localStorage.setItem('ysp_client_sort', state.clientSort); } catch (e) {}
                $('ysp-client-sort').querySelectorAll('[data-client-sort]').forEach(b => b.classList.toggle('active', b === btn));
                window.scrollTo(0, 0);
                loadClients($('ysp-client-search').value.trim(), renderClientList, 0, { sort: state.clientSort });
            });
        });
        loadClients('', renderClientList, 0, { sort: state.clientSort });
    }

    /* Refresh button: on the customer list it reloads the list from the latest bookings. */
    function refreshCurrentView() {
        if (state.currentView === 'clients' && $('ysp-client-list')) {
            loadClients(($('ysp-client-search') || { value: '' }).value.trim(), renderClientList, 0, { sort: state.clientSort, fresh: true });
            return;
        }
        loadSchedule(false);
    }

    /* 4.11.0: customer order. Last visit is the default; the choice is kept on this device. */
    const CLIENT_SORTS = [
        ['recent', () => __('Last visit')],
        ['az', () => __('A-Z')],
        ['visits', () => __('Most visits')],
        ['newest', () => __('Newest')],
    ];
    const AZ_LETTERS = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ#'.split('');
    try {
        const savedSort = localStorage.getItem('ysp_client_sort');
        state.clientSort = CLIENT_SORTS.some(o => o[0] === savedSort) ? savedSort : 'recent';
    } catch (e) { state.clientSort = 'recent'; }

    function shortVisitDate(val) {
        if (!val || !/^\d{4}-\d{2}-\d{2}/.test(String(val))) { return ''; }
        const p = String(val).slice(0, 10).split('-').map(Number);
        const d = new Date(p[0], p[1] - 1, p[2]);
        if (Number.isNaN(d.getTime())) { return ''; }
        return d.toLocaleDateString(window.yspLocale || undefined, { month: 'short', day: 'numeric', year: 'numeric' });
    }

    function azOffsetFor(letter) {
        const counts = state.clientLetters || {};
        let off = 0;
        for (const l of AZ_LETTERS) { if (l === letter) { break; } off += parseInt(counts[l] || 0, 10); }
        return off;
    }

    function jumpToLetter(letter, final) {
        const counts = state.clientLetters || {};
        let idx = AZ_LETTERS.indexOf(letter);
        while (idx < AZ_LETTERS.length && !counts[AZ_LETTERS[idx]]) { idx++; }
        if (idx >= AZ_LETTERS.length) { idx = AZ_LETTERS.length - 1; while (idx > 0 && !counts[AZ_LETTERS[idx]]) { idx--; } }
        const target = AZ_LETTERS[idx];
        const go = () => {
            const el = document.getElementById('ysp-az-' + (target === '#' ? 'num' : target));
            if (el) { el.scrollIntoView({ block: 'start' }); return true; }
            return false;
        };
        if (go()) { return; }
        if (!final) { return; }
        const loaded = state.clients.length;
        const need = azOffsetFor(target) - loaded + 50;
        if (need <= 0) { return; }
        loadClients('', function (clients, data) {
            renderClientList(clients, data);
            requestAnimationFrame(go);
        }, loaded, { sort: 'az', limit: Math.min(1500, need) });
    }

    function bindAzRail() {
        const rail = $('ysp-az-rail');
        const bubble = $('ysp-az-bubble');
        if (!rail) { return; }
        let current = '';
        let hideTimer = null;
        function letterAt(y) {
            const r = rail.getBoundingClientRect();
            const i = Math.max(0, Math.min(AZ_LETTERS.length - 1, Math.floor((y - r.top) / r.height * AZ_LETTERS.length)));
            return AZ_LETTERS[i];
        }
        function move(e, final) {
            const l = letterAt(e.clientY);
            bubble.textContent = l;
            bubble.classList.add('show');
            clearTimeout(hideTimer);
            if (l !== current || final) { current = l; jumpToLetter(l, final); }
            if (final) { hideTimer = setTimeout(() => bubble.classList.remove('show'), 500); }
        }
        rail.addEventListener('pointerdown', e => { e.preventDefault(); try { rail.setPointerCapture(e.pointerId); } catch (x) {} current = ''; move(e, false); });
        rail.addEventListener('pointermove', e => { if (e.buttons || e.pressure) { move(e, false); } });
        rail.addEventListener('pointerup', e => { move(e, true); });
        rail.addEventListener('pointercancel', () => { bubble.classList.remove('show'); });
    }

    function loadMoreHTML(clients, data, attr) {
        if (!data || !data.has_more) return '';
        const shown = __('Showing %s of %s').replace('%s', clients.length).replace('%s', data.total);
        return '<div class="ysp-load-more-wrap"><span class="ysp-load-more-count">' + escapeHTML(shown) + '</span><button type="button" class="ysp-small-primary ysp-load-more" ' + attr + '="1">' + escapeHTML(__('Load more')) + '</button></div>';
    }

    function renderClientList(clients, data) {
        const wrap = $('ysp-client-list');
        if (!wrap) return;
        const insights = $('ysp-client-insights');
        if (insights) {
            const stats = (data && data.stats) || null;
            const withPhone = stats ? stats.with_phone : clients.filter(c => c.customer_phone).length;
            const repeat = stats ? stats.repeat : clients.filter(c => parseInt(c.booking_count || 0, 10) > 1).length;
            const total = stats ? stats.total : clients.length;
            insights.innerHTML = `
                <div class="ysp-insight-card"><span>${escapeHTML(__('Total clients'))}</span><strong>${total}</strong></div>
                <div class="ysp-insight-card"><span>${escapeHTML(__('With phone'))}</span><strong>${withPhone}</strong></div>
                <div class="ysp-insight-card"><span>${escapeHTML(__('Repeat visits'))}</span><strong>${repeat}</strong></div>
            `;
        }
        if (!clients.length) {
            wrap.innerHTML = '<div class="ysp-empty"><div class="ysp-empty-icon">' + escapeHTML(__('No clients')) + '</div><div class="ysp-empty-text">' + escapeHTML(__('New clients will appear here after booking.')) + '</div></div>';
            return;
        }
        const azMode = state.clientSort === 'az';
        let lastLetter = '';
        wrap.innerHTML = clients.map(c => {
            let head = '';
            if (azMode && c.letter && c.letter !== lastLetter) {
                lastLetter = c.letter;
                head = '<div class="ysp-az-head" id="ysp-az-' + (c.letter === '#' ? 'num' : escapeHTML(c.letter)) + '">' + escapeHTML(c.letter) + '</div>';
            }
            const visits = parseInt(c.booking_count || 0, 10);
            const last = shortVisitDate(c.last_booking);
            return head + `
            <button type="button" class="ysp-client-card" data-client-id="${c.id}">
                <span class="ysp-client-avatar">${escapeHTML((c.customer_name || 'C').charAt(0).toUpperCase())}</span>
                <span class="ysp-client-main">
                    <strong>${escapeHTML(c.customer_name || __('Unnamed client'))}</strong>
                    <span>${escapeHTML(c.customer_phone || c.customer_email || __('No contact saved'))}</span>
                </span>
                <span class="ysp-client-meta">${escapeHTML(_n('%d visit', '%d visits', visits).replace('%d', visits))}${last ? '<small>' + escapeHTML(last) + '</small>' : ''}</span>
            </button>`;
        }).join('') + loadMoreHTML(clients, data, 'data-load-more-clients');
        const oldRail = document.getElementById('ysp-az-rail');
        if (oldRail) { oldRail.remove(); }
        const oldBubble = document.getElementById('ysp-az-bubble');
        if (oldBubble) { oldBubble.remove(); }
        const searching = !!(($('ysp-client-search') || { value: '' }).value || '').trim();
        if (azMode && !searching && state.clientLetters) {
            const counts = state.clientLetters;
            const railEl = document.createElement('div');
            railEl.id = 'ysp-az-rail';
            railEl.className = 'ysp-az-rail';
            railEl.setAttribute('aria-hidden', 'true');
            railEl.innerHTML = AZ_LETTERS.map(l => '<span class="' + (counts[l] ? '' : 'off') + '">' + l + '</span>').join('');
            const bubbleEl = document.createElement('div');
            bubbleEl.id = 'ysp-az-bubble';
            bubbleEl.className = 'ysp-az-bubble';
            wrap.parentNode.appendChild(railEl);
            wrap.parentNode.appendChild(bubbleEl);
            bindAzRail();
        }
        wrap.querySelectorAll('[data-client-id]').forEach(btn => {
            btn.addEventListener('click', () => openClientDetail(clientById(btn.dataset.clientId)));
        });
        const more = wrap.querySelector('[data-load-more-clients]');
        if (more) more.addEventListener('click', () => {
            more.disabled = true;
            loadClients(($('ysp-client-search') || { value: '' }).value.trim(), renderClientList, state.clients.length, { sort: state.clientSort });
        });
    }

    function renderClientFacts(c) {
        return `
            <div class="ysp-client-facts">
                <div><span>${escapeHTML(__('Phone'))}</span><strong>${escapeHTML(c.customer_phone || '-')}</strong></div>
                <div><span>${escapeHTML(__('Email'))}</span><strong>${escapeHTML(c.customer_email || '-')}</strong></div>
                <button type="button" class="ysp-client-fact-btn" data-load-client-history="1"><span>${escapeHTML(__('Visits'))}</span><strong>${parseInt(c.booking_count || 0, 10)}</strong></button>
                <div><span>${escapeHTML(__('Last visit'))}</span><strong>${escapeHTML(formatDateValue(c.last_booking))}</strong></div>
            </div>
        `;
    }

    function renderClientHistoryRows(history) {
        if (!history || !history.length) {
            return '<div class="ysp-empty ysp-client-history-empty"><div class="ysp-empty-text">' + escapeHTML(__('No visit history yet.')) + '</div></div>';
        }
        return `
            <div class="ysp-client-history-list">
                ${history.map(b => {
                    const bookedOn = b.created_at ? __('Booked %s').replace('%s', formatDateValue(b.created_at) + ' ' + formatTime(b.created_at)) : '';
                    const signed = parseInt(b.consent_accepted || 0, 10) === 1;
                    return `
                        <div class="ysp-client-history-row${b.design_image_url ? ' ysp-has-design' : ''}">
                            ${b.design_image_url ? `<button type="button" class="ysp-history-design" data-preview-design="${escapeHTML(b.design_image_url)}"><img src="${escapeHTML(b.design_image_url)}" alt="${escapeHTML(__('Customer design reference'))}" loading="lazy"></button>` : ''}
                            <span>
                                <strong>${escapeHTML(formatDateValue(b.start_time))} ${escapeHTML(formatTime(b.start_time))}</strong>
                                <em>${escapeHTML(b.display_service_name || b.service_name || __('Service'))}${b.staff_name ? ' - ' + escapeHTML(b.staff_name) : ''}</em>
                                ${b.notes ? `<em>${escapeHTML(b.notes)}</em>` : ''}
                                ${signed ? `<em class="ysp-history-signed">${escapeHTML(__('Consent signed'))}${b.consent_signature ? ' · ' + escapeHTML(b.consent_signature) : ''}</em>` : ''}
                                ${bookedOn ? `<em>${escapeHTML(bookedOn)}</em>` : ''}
                            </span>
                            <span>
                                <strong>${escapeHTML(appointmentPriceLabel(b))}</strong>
                                <em>${escapeHTML(b.status || '-')} / ${escapeHTML(paymentLabel(b.payment_status))}</em>
                            </span>
                        </div>
                    `;
                }).join('')}
            </div>
        `;
    }

    function loadClientHistory(client, target) {
        if (!client || !client.id || !target) return;
        target.innerHTML = '<div class="ysp-loading-wrap"><div class="ysp-spinner"></div></div>';
        jQuery.post(yspData.ajaxUrl, {
            action: 'yatoon_staff_get_client_history',
            nonce: yspData.nonce,
            staff_id: state.staffId,
            portal_token: state.portalToken,
            client_id: client.id,
        }, function(resp) {
            if (resp.success) {
                target.innerHTML = renderClientHistoryRows(resp.data.history || []);
                target.querySelectorAll('[data-preview-design]').forEach(btn => {
                    btn.addEventListener('click', () => openDesignPreview(btn.dataset.previewDesign || ''));
                });
            } else {
                target.innerHTML = '<div class="ysp-empty"><div class="ysp-empty-text">' + escapeHTML(__('Could not load visits.')) + '</div></div>';
            }
        }).fail(function() {
            target.innerHTML = '<div class="ysp-empty"><div class="ysp-empty-text">' + escapeHTML(__('Network error loading visits.')) + '</div></div>';
        });
    }

    function openClientDetail(client) {
        if (!client) return;
        if (!state.permissions.view_clients) {
            showClientAccessDenied();
            return;
        }
        state.activeClient = client;
        clearCheckoutFullscreen();
        const canManage = !!(state.permissions.manage_clients && client.id);
        const clientEdit = canManage ? '<button type="button" class="ysp-detail-edit" data-edit-client="1">' + escapeHTML(__('Edit')) + '</button>' : '<span class="ysp-d2-spacer"></span>';
        const clientContact = [
            client.customer_phone ? '<button type="button" class="ysp-d2-chip" data-call-client="1">' + escapeHTML(__('Call')) + '</button>' : '',
            state.permissions.send_messages ? '<button type="button" class="ysp-d2-chip" data-message-client="1">' + escapeHTML(__('Message')) + '</button>' : ''
        ].filter(Boolean).join('');
        const clientRows = [
            canManage && state.permissions.merge_clients ? '<button type="button" class="ysp-d2-row" data-merge-client="1"><span><strong>' + escapeHTML(__('Merge profiles')) + '</strong></span></button>' : '',
            canManage ? '<button type="button" class="ysp-d2-row danger" data-delete-client="1"><span><strong>' + escapeHTML(__('Delete')) + '</strong></span></button>' : ''
        ].filter(Boolean).join('');
        $('ysp-sheet-body').innerHTML = `
            <div class="ysp-detail-top ysp-client-detail-top">
                <button type="button" class="ysp-detail-close" data-ysp-close="detail" aria-label="${escapeHTML(__('Close'))}">&times;</button>
                <span class="ysp-d2-title">${escapeHTML(__('Customer profile'))}</span>
                ${clientEdit}
            </div>
            <div class="ysp-d2 ysp-d2-client">
                <section class="ysp-d2-card ysp-d2-hero">
                    <div class="ysp-d2-name">${escapeHTML(client.customer_name || __('Unnamed client'))}</div>
                    ${renderClientFacts(client)}
                    ${clientContact ? `<div class="ysp-d2-contact">${clientContact}</div>` : ''}
                </section>
                ${client.allergies ? `<section class="ysp-d2-alert"><span>${escapeHTML(__('Allergies'))}</span><strong>${escapeHTML(client.allergies)}</strong></section>` : ''}
                ${yspData.loyaltyAvailable ? '<section id="ysp-client-loyalty" class="ysp-loyalty-panel ysp-d2-card" aria-live="polite"></section>' : ''}
                ${client.preferences ? `<section class="ysp-d2-card"><h3>${escapeHTML(__('Preferences'))}</h3><div class="ysp-d2-note">${escapeHTML(client.preferences)}</div></section>` : ''}
                <section class="ysp-d2-card"><h3>${escapeHTML(__('Staff / Admin Notes'))}</h3>${client.notes ? `<div class="ysp-d2-note">${escapeHTML(client.notes)}</div>` : '<div class="ysp-d2-note ysp-muted">' + escapeHTML(__('No notes yet. Tap Edit to add preferences, cautions, or service reminders.')) + '</div>'}</section>
                <section class="ysp-d2-card ysp-square-section ysp-client-history-section">
                    <h3>${escapeHTML(__('Visit history'))}</h3>
                    <div id="ysp-client-history-wrap"><button type="button" class="ysp-square-row-action" data-load-client-history="1"><span>${escapeHTML(__('View past appointments'))}</span><strong>${escapeHTML(__('Visits'))}</strong></button></div>
                </section>
                ${clientRows ? `<section class="ysp-d2-list">${clientRows}</section>` : ''}
            </div>
        `;
        $('ysp-sheet-body').scrollTop = 0;
        $('ysp-detail-sheet').scrollTop = 0;
        if (yspData.loyaltyAvailable) loadLoyaltySection(Object.assign({}, client, {client_id: client.id}), $('ysp-client-loyalty'));
        const mergeBtn = $('ysp-sheet-body').querySelector('[data-merge-client]');
        if (mergeBtn) mergeBtn.addEventListener('click', () => openClientMerge(client));
        const editBtn = $('ysp-sheet-body').querySelector('[data-edit-client]');
        if (editBtn) editBtn.addEventListener('click', () => openClientEditor(client));
        const deleteBtn = $('ysp-sheet-body').querySelector('[data-delete-client]');
        if (deleteBtn) deleteBtn.addEventListener('click', () => deleteClient(client.id));
        const messageBtn = $('ysp-sheet-body').querySelector('[data-message-client]');
        if (messageBtn) messageBtn.addEventListener('click', () => openMessageComposer(client));
        const callBtn = $('ysp-sheet-body').querySelector('[data-call-client]');
        if (callBtn) callBtn.addEventListener('click', () => {
            if (client.customer_phone) window.location.href = 'tel:' + client.customer_phone;
        });
        $('ysp-sheet-body').querySelectorAll('[data-load-client-history]').forEach(btn => {
            btn.addEventListener('click', e => {
                e.preventDefault();
                e.stopPropagation();
                const wrap = $('ysp-client-history-wrap');
                loadClientHistory(client, wrap);
            });
        });
        $('ysp-detail-overlay').classList.remove('ysp-settings-overlay', 'ysp-checkout-overlay');
        $('ysp-detail-overlay').classList.add('open');
    }

    function openClientMerge(client) {
        if (!state.permissions.merge_clients || !state.permissions.manage_clients || !window.YatoonClientMerge) return;
        $('ysp-editor-overlay').classList.add('open');
        $('ysp-editor-sheet').scrollTop = 0;
        YatoonClientMerge.open({
            container: $('ysp-editor-body'), client, translate: __, showPoints: !!yspData.loyaltyAvailable,
            request(step, params) { return jQuery.post(yspData.ajaxUrl, Object.assign({}, params, {action: 'yatoon_staff_merge_' + step, nonce: yspData.nonce, staff_id: state.staffId, portal_token: state.portalToken})); },
            cancel: closeEditor,
            complete(result, ids) {
                if (typeof loyaltySelections !== 'undefined') ids.forEach(id => loyaltySelections.delete(String(id)));
                closeEditor(); closeDetail(); toast(result.message || __('Profiles merged'));
                loadClients('', () => { const retained = clientById(result.target_id); if (retained) openClientDetail(retained); });
            }
        });
    }

    function openClientEditor(client) {
        if (!state.permissions.manage_clients) {
            toast(__('Ask the owner to enable client management.'));
            return;
        }
        $('ysp-editor-body').innerHTML = `
            <div class="ysp-sheet-time">${client ? __('Edit client') : __('Add client')}</div>
            ${editorField('ysp-client-name', 'Name', 'text', client ? client.customer_name : '')}
            <div class="ysp-editor-grid">
                <div>${editorField('ysp-client-phone', 'Phone', 'tel', client ? client.customer_phone : '')}</div>
                <div>${editorField('ysp-client-email', 'Email', 'email', client ? client.customer_email : '')}</div>
            </div>
            <label class="ysp-editor-label" for="ysp-client-preferences">${escapeHTML(__('Preferences'))}</label>
            <textarea id="ysp-client-preferences" class="ysp-editor-textarea">${escapeHTML(client ? client.preferences : '')}</textarea>
            <label class="ysp-editor-label" for="ysp-client-allergies">${escapeHTML(__('Allergies'))}</label>
            <textarea id="ysp-client-allergies" class="ysp-editor-textarea">${escapeHTML(client ? client.allergies : '')}</textarea>
            ${yspData.genderPreference ? `<label class="ysp-editor-label" for="ysp-client-gender">${escapeHTML(yspData.genderPreference.label)}</label>
            <select id="ysp-client-gender" class="ysp-editor-select">${['any', 'female', 'male'].map(v => `<option value="${v}"${((client && client.gender_preference) || 'any') === v ? ' selected' : ''}>${escapeHTML(yspData.genderPreference[v])}</option>`).join('')}</select>
            <p class="ysp-editor-help">${escapeHTML(yspData.genderPreference.help)}</p>` : ''}
            ${editorField('ysp-client-tags', 'Tags', 'text', client ? client.tags : '')}
            <label class="ysp-editor-label" for="ysp-client-notes">${escapeHTML(__('Notes'))}</label>
            <textarea id="ysp-client-notes" class="ysp-editor-textarea">${escapeHTML(client ? client.notes : '')}</textarea>
            <div class="ysp-sheet-actions">
                <button class="ysp-action-btn complete" id="ysp-save-client">${client ? __('Save client') : __('Add client')}</button>
                <button class="ysp-action-btn cancel" id="ysp-cancel-client-editor">${escapeHTML(__('Close'))}</button>
            </div>
        `;
        $('ysp-editor-overlay').classList.add('open');
        $('ysp-cancel-client-editor').addEventListener('click', closeEditor);
        $('ysp-save-client').addEventListener('click', () => saveClient(client ? client.id : 0));
    }

    function saveClient(clientId) {
        const btn = $('ysp-save-client');
        btn.disabled = true;
        jQuery.post(yspData.ajaxUrl, {
            action: 'yatoon_staff_save_client',
            nonce: yspData.nonce,
            staff_id: state.staffId,
            portal_token: state.portalToken,
            client_id: clientId || 0,
            customer_name: $('ysp-client-name').value.trim(),
            customer_phone: $('ysp-client-phone').value.trim(),
            customer_email: $('ysp-client-email').value.trim(),
            preferences: $('ysp-client-preferences').value,
            allergies: $('ysp-client-allergies').value,
            tags: $('ysp-client-tags').value,
            notes: $('ysp-client-notes').value,
            gender_preference: $('ysp-client-gender') ? $('ysp-client-gender').value : undefined,
        }, function(resp) {
            btn.disabled = false;
            if (resp.success) {
                toast(resp.data.message || __('Client saved'));
                closeEditor();
                closeDetail();
                renderClientsView();
            } else {
                toast(resp.data && resp.data.message ? resp.data.message : __('Could not save client'));
            }
        }).fail(function() {
            btn.disabled = false;
            toast(__('Network error'));
        });
    }

    function deleteClient(clientId) {
        if (!window.confirm(__('Delete this client profile? Booking history will stay.'))) return;
        jQuery.post(yspData.ajaxUrl, {
            action: 'yatoon_staff_delete_client',
            nonce: yspData.nonce,
            staff_id: state.staffId,
            portal_token: state.portalToken,
            client_id: clientId,
        }, function(resp) {
            if (resp.success) {
                toast(resp.data.message || __('Client deleted'));
                closeDetail();
                renderClientsView();
            } else {
                toast(resp.data && resp.data.message ? resp.data.message : __('Could not delete client'));
            }
        });
    }

    function renderMessagesView() {
        const list = $('ysp-schedule-list');
        list.innerHTML = `
            <div class="ysp-app-view-head">
                <div>
                    <div class="ysp-date-heading">${escapeHTML(__('Messages'))}</div>
                    <p class="ysp-view-sub">${escapeHTML(__('Send SMS through Twilio or open WhatsApp with a ready message.'))}</p>
                </div>
            </div>
            <input id="ysp-message-search" class="ysp-editor-input ysp-search-input" type="search" placeholder="${escapeHTML(__('Search customer to message'))}">
            <div class="ysp-client-list" id="ysp-message-client-list"><div class="ysp-loading-wrap"><div class="ysp-spinner"></div></div></div>
        `;
        $('ysp-message-search').addEventListener('input', debounce(function() {
            loadClients($('ysp-message-search').value.trim(), renderMessageClientList);
        }, 250));
        loadClients('', renderMessageClientList);
    }

    function renderMessageClientList(clients, data) {
        const wrap = $('ysp-message-client-list');
        if (!wrap) return;
        const withPhone = clients.filter(c => c.customer_phone);
        if (!withPhone.length) {
            wrap.innerHTML = '<div class="ysp-empty"><div class="ysp-empty-icon">' + escapeHTML(__('No phone')) + '</div><div class="ysp-empty-text">' + escapeHTML(__('Clients need a phone number for SMS or WhatsApp.')) + '</div></div>';
            return;
        }
        wrap.innerHTML = withPhone.map(c => `
            <button type="button" class="ysp-client-card" data-message-client-id="${c.id}">
                <span class="ysp-client-avatar">${escapeHTML((c.customer_name || 'C').charAt(0).toUpperCase())}</span>
                <span class="ysp-client-main">
                    <strong>${escapeHTML(c.customer_name || __('Unnamed client'))}</strong>
                    <span>${escapeHTML(c.customer_phone || '')}</span>
                </span>
                <span class="ysp-client-meta">${escapeHTML(__('Message'))}</span>
            </button>
        `).join('') + loadMoreHTML(clients, data, 'data-load-more-messages');
        wrap.querySelectorAll('[data-message-client-id]').forEach(btn => {
            btn.addEventListener('click', () => openMessageComposer(clientById(btn.dataset.messageClientId)));
        });
        const more = wrap.querySelector('[data-load-more-messages]');
        if (more) more.addEventListener('click', () => {
            more.disabled = true;
            loadClients(($('ysp-message-search') || { value: '' }).value.trim(), renderMessageClientList, state.clients.length);
        });
    }

    function activeDayBookings() {
        const iso = state.weekDays[state.tab];
        return (state.schedule[iso] || []).slice().sort((a, b) => new Date(a.start_time) - new Date(b.start_time));
    }

    function paymentLabel(status) {
        const map = {
            unpaid: __('Unpaid'),
            paid: __('Paid'),
            paid_square_pos: 'Paid',
            deposit_paid: __('Deposit paid'),
            refunded: __('Refunded'),
            waived: __('Waived'),
            no_show_fee_charged: __('No-show fee charged'),
            no_show_fee_waived: __('No-show fee waived'),
        };
        return map[status || 'unpaid'] || String(status || 'unpaid').replace(/_/g, ' ');
    }

    function renderCheckoutView() {
        const bookings = groupBookingsForDisplay(activeDayBookings());
        const unpaid = bookings.filter(b => !b.payment_status || b.payment_status === 'unpaid');
        const list = $('ysp-schedule-list');
        list.innerHTML = `
            <div class="ysp-app-view-head">
                <div>
                    <div class="ysp-date-heading">${escapeHTML(__('Checkout'))}</div>
                    <p class="ysp-view-sub">${escapeHTML(__('Collect in person, mark paid, or send a payment request.'))}</p>
                </div>
                <span class="ysp-checkout-total">${escapeHTML(unpaid.some(b => checkoutPriceReviewRows(b).length) ? __('Prices to confirm') : portalMoney(unpaid.reduce((sum, b) => sum + Math.abs(parseFloat(b.total_price || 0)), 0)))}</span>
            </div>
            ${yspData.loyaltyAvailable ? `<section class="ysp-checkout-group ysp-loyalty-lookup">
                <h3>${escapeHTML(__('Points & rewards'))}</h3>
                <p class="ysp-sheet-muted">${escapeHTML(__('Look up any customer, including walk-ins, without opening the admin dashboard.'))}</p>
                <form id="ysp-loyalty-lookup-form">
                    <label for="ysp-loyalty-contact">${escapeHTML(__('Saved phone number or email'))}</label>
                    <input class="ysp-editor-input" id="ysp-loyalty-contact" type="search" maxlength="255" required autocomplete="off">
                    <button class="ysp-action-btn call" type="submit">${escapeHTML(__('Check points & rewards'))}</button>
                </form>
                <section id="ysp-loyalty-lookup-result" aria-live="polite" style="display:none"></section>
            </section>` : ''}
            <div class="ysp-client-list" id="ysp-checkout-list"></div>
        `;
        const lookupForm = $('ysp-loyalty-lookup-form');
        if (lookupForm) lookupForm.addEventListener('submit', function (event) {
            event.preventDefault();
            const contact = $('ysp-loyalty-contact').value.trim();
            if (!contact) return;
            loadLoyaltySection({id: 0, customer_email: contact.includes('@') ? contact : '', customer_phone: contact.includes('@') ? '' : contact}, $('ysp-loyalty-lookup-result'));
        });
        const wrap = $('ysp-checkout-list');
        if (!bookings.length) {
            wrap.innerHTML = '<div class="ysp-empty"><div class="ysp-empty-icon">' + escapeHTML(__('No visits')) + '</div><div class="ysp-empty-text">' + escapeHTML(__('Today has no appointments to checkout.')) + '</div></div>';
            return;
        }
        wrap.innerHTML = bookings.map(b => `
            <button type="button" class="ysp-client-card" data-checkout-booking="${b.id}">
                <span class="ysp-client-avatar">$</span>
                <span class="ysp-client-main">
                    <strong>${escapeHTML(b.customer_name || __('Appointment'))}</strong>
                    <span>${formatTime(b.start_time)} - ${escapeHTML(b.display_service_name || b.service_name || __('Service'))}</span>
                </span>
                <span class="ysp-client-meta">${escapeHTML(appointmentPriceLabel(b))}<br>${escapeHTML(paymentLabel(b.payment_status))}</span>
            </button>
        `).join('');
        wrap.querySelectorAll('[data-checkout-booking]').forEach(btn => {
            btn.addEventListener('click', () => {
                const booking = bookings.find(b => String(b.id) === String(btn.dataset.checkoutBooking));
                openCheckoutSheet(booking);
            });
        });
    }

    // Loyalty operation keys remain stable across retries.
    function loyaltyOperationId() {
        if (window.crypto && window.crypto.randomUUID) return window.crypto.randomUUID();
        return 'xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx'.replace(/[xy]/g, c => {
            const n = Math.floor(Math.random() * 16);
            return (c === 'x' ? n : ((n & 3) | 8)).toString(16);
        });
    }
    const loyaltySelections = new Map();
    function loyaltyRequest(data) {
        return jQuery.post(yspData.ajaxUrl, Object.assign({nonce: yspData.nonce, staff_id: state.staffId, portal_token: state.portalToken}, data));
    }
    function loyaltyRewardLabel(reward) {
        if (!reward.discount_type) return reward.name || __('Reward');
        const label = reward.discount_type === 'percent' ? Number(reward.discount_value) + '% off' : portalMoney(reward.discount_value, reward.currency || yspData.currency) + ' off';
        return reward.maximum_discount ? label + ' · ' + __('up to') + ' ' + portalMoney(reward.maximum_discount, reward.currency || yspData.currency) : label;
    }
    function loyaltyActivityHTML(rows) {
        const names = {earned: 'Points earned', manual: 'Points adjusted', manual_adjust: 'Points adjusted', square_manual: 'Points adjusted', accumulate_points: 'Points earned', accumulate_promotion_points: 'Bonus points earned', create_reward: 'Points reserved for reward', redeem_reward: 'Reward redeemed', redeemed: 'Reward redeemed', delete_reward: 'Reward points returned', expire_points: 'Points expired', adjust_points: 'Points adjusted', migrated_reward: 'Reward redeemed (imported)', square_payment: 'Purchase points', square_refund: 'Refund adjustment', square_loyalty: 'Square loyalty activity'};
        return rows.map(row => {
            const delta = Number(row.points_change) || 0;
            const rawDate = String(row.created_at || '');
            const date = new Date(rawDate.includes('T') ? rawDate : rawDate.replace(' ', 'T') + 'Z');
            const when = isNaN(date.getTime()) ? rawDate : date.toLocaleString([], {month: 'short', day: 'numeric', year: 'numeric', hour: 'numeric', minute: '2-digit'});
            return `<li class="ysp-loyalty-event"><span><strong>${escapeHTML(__(names[row.reason] || 'Loyalty activity'))}</strong><small>${escapeHTML(when)}${row.booking_id ? ' · #' + Number(row.booking_id) : ''}</small>${row.note ? `<small class="ysp-loyalty-note">${escapeHTML(row.note)}</small>` : ''}</span><b class="${delta > 0 ? 'positive' : ''}">${delta > 0 ? '+' : ''}${delta || '—'}${delta ? ' pts' : ''}</b></li>`;
        }).join('');
    }
    function openLoyaltyAdjustment(context, data, target) {
        if (!data.can_adjust && !data.can_redeem) return;
        let retryPayload = null;
        $('ysp-editor-body').innerHTML = `
            <div class="ysp-loyalty-editor-title">${escapeHTML(__('Adjust points'))}</div>
            <p class="ysp-sheet-muted">${escapeHTML(data.customer_name)} · ${Number(data.balance)} ${escapeHTML(__('points'))}</p>
            <div class="ysp-loyalty-modes" role="tablist" aria-label="${escapeHTML(__('Points action'))}"><button type="button" role="tab" data-loyalty-mode="add" ${!data.can_adjust ? 'disabled' : ''}>${escapeHTML(__('Add'))}</button><button type="button" role="tab" data-loyalty-mode="remove" ${!data.can_adjust ? 'disabled' : ''}>${escapeHTML(__('Remove'))}</button><button type="button" role="tab" data-loyalty-mode="redeem" ${!data.can_redeem ? 'disabled' : ''}>${escapeHTML(__('Redeem'))}</button></div>
            <div hidden><input name="ysp-points-direction" type="radio" value="add" checked><input name="ysp-points-direction" type="radio" value="remove"></div>
            <div id="ysp-manual-reward-options"></div>
            <form id="ysp-adjust-points-form">
                <label class="ysp-editor-label" for="ysp-adjust-amount">${escapeHTML(__('Points'))}</label>
                <input class="ysp-editor-input" id="ysp-adjust-amount" type="number" inputmode="numeric" min="1" max="2147483647" step="1" required>
                <div id="ysp-adjust-reasons"></div>
                <label class="ysp-editor-label" for="ysp-adjust-reason">${escapeHTML(__('Notes'))}</label>
                <textarea class="ysp-editor-textarea" id="ysp-adjust-reason" rows="2" maxlength="80" placeholder="${escapeHTML(__('Add details (required for Other)'))}"></textarea>
                <p id="ysp-adjust-preview" class="ysp-loyalty-preview" aria-live="polite"></p>
                <p class="ysp-sheet-muted">${escapeHTML(data.redemption_mode === 'square' ? __('This updates Square Loyalty and the customer’s activity. Changes may be blocked until pending Square activity is synchronized.') : __('This updates the customer’s Yatoon balance and activity.'))}</p>
                <p id="ysp-adjust-error" class="ysp-loyalty-error" role="alert"></p>
                <button type="submit" class="ysp-action-btn complete" id="ysp-adjust-save">${escapeHTML(__('Save adjustment'))}</button>
            </form>`;
        $('ysp-editor-overlay').classList.add('open');
        $('ysp-editor-sheet').scrollTop = 0;
        const form = $('ysp-adjust-points-form');
        const preview = () => {
            const amount = Number($('ysp-adjust-amount').value);
            const sign = $('ysp-editor-body').querySelector('[name="ysp-points-direction"]:checked').value === 'add' ? 1 : -1;
            const after = Number(data.balance) + amount * sign;
            $('ysp-adjust-preview').textContent = Number.isInteger(amount) && amount > 0 ? __('New balance: ') + after + ' ' + __('points') : '';
            return {amount, sign, after};
        };
        $('ysp-editor-body').querySelectorAll('input').forEach(input => input.addEventListener('input', preview));
        const reasonOptions = {
            add: [['complimentary', 'Complimentary points'], ['missing_transaction', 'Missing points from a transaction'], ['other', 'Other']],
            remove: [['accidental_award', 'Points were accidentally awarded'], ['refunded_transaction', 'Transaction was refunded'], ['suspicious_activity', 'Suspicious loyalty activity'], ['other', 'Other']]
        };
        const rewardOptions = (data.rewards || []).concat((data.imported_rewards || []).map(v => ({id: v.reward_key, name: __('Imported reward'), points_required: 0, discount_type: 'fixed', discount_value: v.discount_value, currency: v.currency, voucher: true})));
        const rewardIds = (data.available_reward_ids || []).map(String);
        const setMode = mode => {
            $('ysp-editor-body').querySelectorAll('[data-loyalty-mode]').forEach(button => button.setAttribute('aria-selected', String(button.dataset.loyaltyMode === mode)));
            form.hidden = mode === 'redeem';
            const wrap = $('ysp-manual-reward-options'); wrap.hidden = mode !== 'redeem';
            if (mode === 'redeem') {
                wrap.innerHTML = `<p class="ysp-sheet-muted">${escapeHTML(__('Redeeming points is separate from removing points. Choose a reward and an unpaid appointment; no points are deducted until reward use is confirmed at checkout.'))}</p>${rewardOptions.map((r,index) => `<article class="ysp-loyalty-reward"><div><strong>${escapeHTML(loyaltyRewardLabel(r))}</strong><span>${escapeHTML(r.name || '')}</span><small>${Number(r.points_required) ? Number(r.points_required) + ' ' + escapeHTML(__('points to redeem')) : escapeHTML(__('Points already reserved'))}</small></div><button type="button" class="ysp-loyalty-use" data-manual-reward="${index}" ${!data.can_redeem || data.checkout_reward || !(r.voucher || rewardIds.includes(String(r.id))) ? 'disabled' : ''}>${escapeHTML(__('Redeem'))}</button></article>`).join('') || `<p class="ysp-sheet-muted">${escapeHTML(__('No rewards configured yet. Ask the owner to configure reward tiers.'))}</p>`}`;
                wrap.querySelectorAll('[data-manual-reward]').forEach(button => button.onclick = () => {
                    const reward = rewardOptions[Number(button.dataset.manualReward)];
                    const select = [...target.querySelectorAll('[data-loyalty-select]')].find(element => element.dataset.loyaltyRewardId === String(reward.id));
                    if (!target.isConnected || !select || select.disabled) { toast(__('Refresh the customer’s points and rewards before redeeming.')); return; }
                    select.click(); closeEditor();
                    const checkoutLink = target.querySelector('[data-loyalty-checkout]');
                    if (checkoutLink) checkoutLink.click();
                    else { const notice = target.querySelector('.ysp-loyalty-selected'); if (notice) notice.scrollIntoView({block:'start',behavior:'smooth'}); }
                });
                return;
            }
            $('ysp-editor-body').querySelector('[name="ysp-points-direction"][value="' + mode + '"]').checked = true;
            $('ysp-adjust-reasons').innerHTML = `<label class="ysp-editor-label">${escapeHTML(__(mode === 'add' ? 'Reason for adding points' : 'Reason for removing points'))}</label><div class="ysp-loyalty-reasons">${reasonOptions[mode].map(([value,label],index) => `<label><span>${escapeHTML(__(label))}</span><input type="radio" name="ysp-reason-code" value="${value}" ${index === 0 ? 'checked' : ''}></label>`).join('')}</div>`;
            const updateNoteRequired = () => $('ysp-adjust-reason').required = form.querySelector('[name="ysp-reason-code"]:checked').value === 'other';
            form.querySelectorAll('[name="ysp-reason-code"]').forEach(input => input.onchange = updateNoteRequired);
            updateNoteRequired(); preview();
        };
        $('ysp-editor-body').querySelectorAll('[data-loyalty-mode]').forEach(button => button.onclick = () => setMode(button.dataset.loyaltyMode));
        setMode(data.can_adjust ? 'add' : 'redeem');
        form.addEventListener('submit', event => {
            event.preventDefault();
            const values = preview();
            if (!retryPayload && (!Number.isInteger(values.amount) || values.amount < 1 || values.after < 0 || values.after > 2147483647)) { $('ysp-adjust-error').textContent = __('Enter whole points. The balance cannot be negative.'); return; }
            const note = $('ysp-adjust-reason').value.trim();
            const reasonCode = form.querySelector('[name="ysp-reason-code"]:checked').value;
            if (reasonCode === 'other' && !note && !retryPayload) return;
            if (!retryPayload) retryPayload = {action: 'yatoon_staff_loyalty_adjust', client_id: data.client_id, delta: values.amount * values.sign, expected: data.balance, note, reason_code: reasonCode, operation_id: loyaltyOperationId()};
            const button = $('ysp-adjust-save'); button.disabled = true;
            $('ysp-editor-body').querySelectorAll('input,textarea,[data-loyalty-mode]').forEach(input => input.disabled = true);
            $('ysp-adjust-error').textContent = '';
            loyaltyRequest(retryPayload).done(resp => {
                if (resp.success) { closeEditor(); toast(resp.data.message); if (target.isConnected) loadLoyaltySection(context, target); }
                else { $('ysp-adjust-error').textContent = resp.data && resp.data.message || __('Adjustment could not be completed. Retry the same request or close and refresh.'); button.disabled = false; button.textContent = __('Retry same adjustment'); }
            }).fail(() => { $('ysp-adjust-error').textContent = __('Response not confirmed. Retry the same adjustment to avoid adding or removing points twice.'); button.disabled = false; button.textContent = __('Retry same adjustment'); });
        });
        if (data.can_adjust) $('ysp-adjust-amount').focus();
    }
    function loadLoyaltySection(context, target) {
        const section = target || $('ysp-sheet-body').querySelector('#ysp-loyalty-section');
        if (!section) return;
        // Each panel owns its request generation, so profile and checkout cannot invalidate one another.
        const generation = Number(section.dataset.loyaltyGeneration || 0) + 1;
        section.dataset.loyaltyGeneration = String(generation);
        section.style.display = '';
        section.innerHTML = `<p class="ysp-sheet-muted" role="status">${escapeHTML(__('Checking points and rewards…'))}</p>`;
        const current = () => section.isConnected && section.dataset.loyaltyGeneration === String(generation);
        const query = {action: 'yatoon_get_loyalty_balance', phone: context.customer_phone || '', email: context.customer_email || '', client_id: context.client_id || 0, booking_id: context.client_id ? 0 : context.id || 0};
        loyaltyRequest(query).done(resp => {
            if (!current()) return;
            if (!resp.success) { section.innerHTML = `<p class="ysp-loyalty-error">${escapeHTML(resp.data && resp.data.message || __('Could not check points.'))}</p><button type="button" class="ysp-loyalty-link" data-loyalty-refresh>${escapeHTML(__('Retry'))}</button>`; section.querySelector('[data-loyalty-refresh]').onclick = () => loadLoyaltySection(context, section); return; }
            const data = resp.data;
            if (!data.enabled) { section.textContent = __('Loyalty points are disabled. Ask the owner to enable them.'); return; }
            if (data.customer_found === false) { section.textContent = __('No unique customer found. Check saved contact details; shared contacts need owner review.'); return; }
            const balance = Number(data.balance) || 0;
            const rewards = data.rewards || [];
            const imported = data.imported_rewards || [];
            const ids = (data.available_reward_ids || []).map(String);
            const next = rewards.find(r => Number(r.points_required) > balance);
            const selected = loyaltySelections.get(String(data.client_id));
            const checkout = !context.client_id && Number(context.id) > 0;
            const receipt = data.checkout_reward;
            const pending = receipt && receipt.state === 'pending';
            const used = receipt && receipt.state === 'complete';
            const amountLabel = $('ysp-sheet-body').querySelector('.ysp-checkout-amount small');
            if (checkout && amountLabel) amountLabel.textContent = used ? __('Balance before loyalty') : __('Balance due');
            const options = rewards.concat(imported.map(v => ({id: v.reward_key, name: __('Imported reward'), points_required: 0, discount_type: 'fixed', discount_value: v.discount_value, currency: v.currency, voucher: true, scope: __('Points already reserved')})));
            section.classList.add('ysp-loyalty-panel');
            section.innerHTML = `
                <div class="ysp-loyalty-header"><h3>${escapeHTML(__('Loyalty'))}</h3><div>${data.can_adjust || data.can_redeem ? `<button type="button" class="ysp-loyalty-link" data-loyalty-adjust>${escapeHTML(__('Manage'))}</button>` : ''}<button type="button" class="ysp-loyalty-link" data-loyalty-refresh aria-label="${escapeHTML(__('Refresh loyalty'))}">${escapeHTML(__('Refresh'))}</button></div></div>
                <div class="ysp-loyalty-balance">${balance.toLocaleString()} <span>${escapeHTML(__('points'))}</span></div>
                <div class="ysp-loyalty-source">${escapeHTML(data.live ? __('Live from Square Loyalty') : __('Yatoon Loyalty'))}</div>
                <div id="ysp-loyalty-selected-${generation}" class="ysp-loyalty-selected"></div>
                ${next && !checkout ? `<div class="ysp-loyalty-progress"><div><span>${escapeHTML(__('Next reward'))}<strong>${escapeHTML(loyaltyRewardLabel(next))}</strong></span><b>${balance} / ${Number(next.points_required)} pts</b></div><progress max="${Number(next.points_required)}" value="${balance}" aria-label="${escapeHTML(__('Points towards next reward'))}"></progress><small>${Number(next.points_required) - balance} ${escapeHTML(__('more points to unlock'))}</small></div>` : ''}
                ${used ? `<div class="ysp-loyalty-notice">${escapeHTML(__('Payment and reward use confirmed. Mark this appointment paid to finish checkout.'))}</div>` : pending ? `<div class="ysp-loyalty-notice">${escapeHTML(__('Reward confirmation is pending. Resume the same request before marking this appointment paid.'))}<button type="button" class="ysp-loyalty-link" data-loyalty-resume>${escapeHTML(__('Resume confirmation'))}</button></div>` : ''}
                ${options.length ? `<h4>${escapeHTML(__('Rewards'))}</h4><div class="ysp-loyalty-rewards">${options.map((r, index) => {
                    const unlocked = r.voucher || ids.includes(String(r.id));
                    const marked = selected && selected.id === String(r.id);
                    return `<article class="ysp-loyalty-reward ${marked ? 'selected' : ''}"><div><strong>${escapeHTML(loyaltyRewardLabel(r))}</strong><span>${escapeHTML(r.name || '')}</span><small>${Number(r.points_required) > 0 ? Number(r.points_required) + ' pts · ' : ''}${escapeHTML(r.scope || __('Entire sale'))}</small></div><button type="button" class="ysp-loyalty-use" data-loyalty-select="${index}" data-loyalty-reward-id="${escapeHTML(r.id)}" ${!unlocked || used || pending || !data.can_redeem ? 'disabled' : ''}>${escapeHTML(unlocked ? !data.can_redeem ? __('View only') : marked ? __('Selected') : __('Use') : __('Locked'))}</button></article>`;
                }).join('')}</div>` : `<p class="ysp-sheet-muted">${escapeHTML(__('No rewards configured yet.'))}</p>`}
                <details class="ysp-loyalty-activity" ${context.client_id ? 'open' : ''}><summary>${escapeHTML(__('Points activity'))}</summary><ul></ul><button type="button" class="ysp-loyalty-link ysp-activity-more" data-activity-more hidden>${escapeHTML(__('Load more activity'))}</button></details>`;
            section.querySelector('[data-loyalty-refresh]').onclick = () => loadLoyaltySection(context, section);
            const adjust = section.querySelector('[data-loyalty-adjust]');
            if (adjust) adjust.onclick = () => openLoyaltyAdjustment(context, data, section);
            let offset = 20, cursor = data.activity_cursor || '', serverMore = !!data.activity_more;
            const activityRows = (data.activity || []).slice();
            let shown = 5;
            const activityList = section.querySelector('.ysp-loyalty-activity ul');
            const more = section.querySelector('[data-activity-more]');
            const paintActivity = () => {
                activityList.innerHTML = loyaltyActivityHTML(activityRows.slice(0, shown)) || `<li class="ysp-sheet-muted">${escapeHTML(__('No points activity yet.'))}</li>`;
                more.hidden = !(shown < activityRows.length || serverMore);
            };
            paintActivity();
            more.onclick = () => {
                if (shown < activityRows.length) { shown += 10; paintActivity(); return; }
                more.disabled = true;
                loyaltyRequest(Object.assign({}, query, {activity_offset: offset, activity_cursor: cursor})).done(result => {
                    if (!current()) return;
                    more.disabled = false;
                    if (!result.success) { toast(result.data && result.data.message || __('Could not load activity.')); return; }
                    const rows = result.data.activity || [];
                    activityRows.push.apply(activityRows, rows);
                    shown += 10;
                    offset += 20; cursor = result.data.activity_cursor || ''; serverMore = !!result.data.activity_more;
                    paintActivity();
                }).fail(() => { if (current()) { more.disabled = false; toast(__('Could not load activity. Try again.')); } });
            };
            const confirmReward = (reward, operation) => {
                if (!data.can_redeem) { toast(__('Ask the owner to enable loyalty reward permission.')); return; }
                const native = data.redemption_mode === 'square';
                const warning = native ? __('Confirm that a MANUAL discount has been applied in Square and the discounted payment has been collected. Do not also redeem this reward through Square POS Loyalty; that would use points twice. This confirmation redeems the points in Square.') : __('Confirm the discount has been applied and the discounted payment has been collected. This records reward use and deducts the points once.');
                if (!pending && !window.confirm(warning + '\n\n' + loyaltyRewardLabel(reward))) return;
                const button = section.querySelector('[data-loyalty-confirm], [data-loyalty-resume]');
                if (button) button.disabled = true;
                loyaltyRequest({action: native ? 'yatoon_staff_loyalty_square_redeem' : 'yatoon_redeem_loyalty_reward', reward_id: reward.id, voucher_key: reward.voucher ? reward.id : '', operation_id: operation, discount_applied: 1, payment_received: 1, phone: context.customer_phone || '', email: context.customer_email || '', booking_id: context.id}).done(result => {
                    if (!current()) return;
                    if (result.success) { loyaltySelections.delete(String(data.client_id)); toast(result.data.message || __('Reward use recorded.')); loadLoyaltySection(context, section); }
                    else { toast(result.data && result.data.message || __('Could not confirm reward use.')); if (button) button.disabled = false; }
                }).fail(() => { if (current()) { toast(__('Response not confirmed. Retry the same confirmation; do not apply the discount again.')); if (button) button.disabled = false; } });
            };
            const showSelection = reward => {
                const box = section.querySelector('.ysp-loyalty-selected');
                const amountLabel = $('ysp-sheet-body').querySelector('.ysp-checkout-amount small');
                if (checkout && amountLabel) amountLabel.textContent = __('Balance before loyalty');
                const operation = loyaltyOperationId();
                box.innerHTML = `<div class="ysp-loyalty-notice"><strong>${escapeHTML(__('Selected reward'))}: ${escapeHTML(loyaltyRewardLabel(reward))}</strong><p>${escapeHTML(checkout ? data.redemption_mode === 'square' ? __('Apply a manual discount in Square and collect payment, then confirm below. If you redeem through Square POS Loyalty instead, refresh this page; do not confirm again here.') : __('Apply this discount to the sale and collect payment, then confirm below.') : __('Points will be checked again at checkout. Selecting a reward does not deduct points.'))}</p>${checkout ? `<button type="button" class="ysp-action-btn complete" data-loyalty-confirm>${escapeHTML(__('Confirm paid with reward'))}</button>` : `<button type="button" class="ysp-loyalty-link" data-loyalty-checkout>${escapeHTML(__('Go to checkout'))}</button>`}<button type="button" class="ysp-loyalty-link" data-loyalty-clear>${escapeHTML(__('Clear selection'))}</button></div>`;
                box.querySelector('[data-loyalty-clear]').onclick = () => { loyaltySelections.delete(String(data.client_id)); loadLoyaltySection(context, section); };
                if (checkout) box.querySelector('[data-loyalty-confirm]').onclick = () => confirmReward(reward, operation);
                else box.querySelector('[data-loyalty-checkout]').onclick = () => {
                    const matches = groupBookingsForDisplay(Object.values(state.schedule).flat()).filter(b => !['paid','paid_square_pos','paid_gift_card','waived'].includes(b.payment_status) && !['cancelled','no_show'].includes(b.status) && ((context.customer_email && b.customer_email === context.customer_email) || (context.customer_phone && b.customer_phone === context.customer_phone)));
                    if (matches.length === 1) { openCheckoutSheet(matches[0]); return; }
                    if (!matches.length) { toast(__('No unpaid appointment for this customer in the loaded schedule. Open their appointment and choose Checkout.')); return; }
                    box.innerHTML = `<strong>${escapeHTML(__('Choose an appointment'))}</strong>${matches.map((b, index) => `<button type="button" class="ysp-loyalty-appointment" data-loyalty-appointment="${index}">${escapeHTML(formatDateValue(b.start_time))} · ${escapeHTML(formatTime(b.start_time))}<small>${escapeHTML(b.display_service_name || b.service_name || __('Service'))}</small></button>`).join('')}`;
                    box.querySelectorAll('[data-loyalty-appointment]').forEach(btn => btn.onclick = () => openCheckoutSheet(matches[Number(btn.dataset.loyaltyAppointment)]));
                };
            };
            section.querySelectorAll('[data-loyalty-select]').forEach(btn => btn.onclick = () => {
                const reward = options[Number(btn.dataset.loyaltySelect)];
                loyaltySelections.set(String(data.client_id), {id: String(reward.id), mode: data.redemption_mode});
                section.querySelectorAll('.ysp-loyalty-reward').forEach(el => el.classList.remove('selected'));
                section.querySelectorAll('[data-loyalty-select]').forEach(button => { if (!button.disabled) button.textContent = __('Use'); });
                btn.textContent = __('Selected');
                btn.closest('.ysp-loyalty-reward').classList.add('selected');
                showSelection(reward);
            });
            if (data.can_redeem && !used && !pending && selected && selected.mode === data.redemption_mode) {
                const reward = options.find(r => String(r.id) === selected.id && (r.voucher || ids.includes(String(r.id))));
                if (reward) showSelection(reward); else { loyaltySelections.delete(String(data.client_id)); section.querySelector('.ysp-loyalty-selected').textContent = __('The selected reward is no longer available. Choose another reward.'); }
            }
            if (pending && !data.can_redeem) { const resume = section.querySelector('[data-loyalty-resume]'); resume.disabled = true; resume.textContent = __('Ask an authorized employee to resume'); }
            if (pending && data.can_redeem) section.querySelector('[data-loyalty-resume]').onclick = () => confirmReward({id: receipt.tier_id}, loyaltyOperationId());
        }).fail(() => { if (current()) { section.innerHTML = `<p class="ysp-loyalty-error">${escapeHTML(__('Network error checking loyalty.'))}</p><button class="ysp-loyalty-link" data-retry>${escapeHTML(__('Retry'))}</button>`; section.querySelector('[data-retry]').onclick = () => loadLoyaltySection(context, section); } });
    }

    function checkoutPriceReviewRows(booking) {
        const group = booking.group_booking_id;
        const linked = group ? Object.values(state.schedule).flat().filter(row => row.group_booking_id === group) : [];
        const services = new Map([...linked, ...(booking._groupBookings || [booking])].map(row => [String(row.id), row]));
        return Array.from(services.values()).filter(row => row.price_needs_review);
    }

    function checkoutPriceReviewHTML(rows) {
        return `<section class="ysp-checkout-group">
            <div class="ysp-checkout-group-title">${escapeHTML(__('Confirm service prices'))}</div>
            <p class="ysp-sheet-muted">${escapeHTML(__('Enter the agreed service price before any tax added at checkout and before tips.'))}</p>
            ${rows.some(row => !row.price_can_confirm) ? `<p class="ysp-sheet-muted">${escapeHTML(__('Ask a manager to confirm appointments with existing payments in WordPress Bookings.'))}</p>` : ''}
            ${rows.filter(row => row.price_can_confirm).map(row => `<form class="ysp-price-review-form" data-confirm-service-price="${escapeHTML(row.id)}">
                <label for="ysp-price-${escapeHTML(row.id)}">${escapeHTML(row.display_service_name || [row.service_name, row.option_names].filter(Boolean).join(' — ') || __('Service'))} (${escapeHTML(row.balance_currency || yspData.currency || 'USD')})</label>
                <input id="ysp-price-${escapeHTML(row.id)}" class="ysp-input" type="number" inputmode="decimal" min="0" max="99999999.99" step="0.01" required>
                <button type="submit" class="ysp-action-btn complete">${escapeHTML(__('Confirm price'))}</button>
            </form>`).join('')}
        </section>`;
    }

    function bindCheckoutPriceReview(booking) {
        $('ysp-sheet-body').querySelectorAll('[data-confirm-service-price]').forEach(form => form.addEventListener('submit', event => {
            event.preventDefault();
            const button = form.querySelector('button');
            button.disabled = true;
            jQuery.ajax({
                url: yspData.ajaxUrl, type: 'POST', dataType: 'json', timeout: 15000,
                data: {
                    action: 'yatoon_staff_checkout', nonce: yspData.nonce, staff_id: state.staffId, portal_token: state.portalToken,
                    checkout_op: 'confirm_service_price', booking_id: form.dataset.confirmServicePrice, service_price: form.querySelector('input').value,
                },
            }).done(resp => {
                if (!form.isConnected) return;
                if (!resp || !resp.success) {
                    button.disabled = false;
                    toast((resp && resp.data && resp.data.message) || __('Could not confirm the price. Please try again.'), 4000);
                    return;
                }
                toast(resp.data.message, 3500);
                loadSchedule(true, refreshed => {
                    if (!form.isConnected) return;
                    if (!refreshed) {
                        closeDetail();
                        toast(__('Price saved. Refresh the schedule to continue.'), 4000);
                        return;
                    }
                    const updated = groupBookingsForDisplay(Object.values(state.schedule).flat()).find(row => String(row.id) === String(booking.id) ||
                        (row._groupBookings || []).some(service => String(service.id) === String(booking.id)));
                    if (updated) openCheckoutSheet(updated);
                    else closeDetail();
                });
            }).fail(() => {
                if (!form.isConnected) return;
                button.disabled = false;
                toast(__('Could not verify the price was saved. Refresh the visit before trying again.'), 4000);
            });
        }));
    }

    function openCheckoutSheet(booking) {
        if (!booking || !state.permissions.checkout) return;
        const priceRows = checkoutPriceReviewRows(booking);
        const needsPrice = priceRows.length > 0;
        const payUrl = checkoutPayUrl();
        const hasSquareCheckout = yspData.activePlatform === 'square' || !!(yspData.squareAppUrl || yspData.squareCheckoutUrl);
        const squareNote = hasSquareCheckout
            ? (yspData.squareCheckoutNote || __('Open Square App and use Tap to Pay, then return here and mark the appointment paid.')).trim()
            : __('Collect payment at the salon, then mark this appointment paid after receiving the money.');
        const showNoShowTools = squareNoShowFeeEnabled() && booking.status === 'no_show';
        $('ysp-detail-overlay').classList.remove('ysp-settings-overlay');
        $('ysp-sheet-body').innerHTML = `
            <div class="ysp-checkout-top">
                <button type="button" class="ysp-detail-close" data-ysp-close="detail" aria-label="${escapeHTML(__('Close'))}">&times;</button>
                <strong>${escapeHTML(__('Checkout'))}</strong>
                <span aria-hidden="true"></span>
            </div>

            <div class="ysp-checkout-hero">
                <div>
                    <div class="ysp-sheet-customer">${escapeHTML(booking.customer_name || __('Appointment'))}</div>
                    <div class="ysp-sheet-service">${escapeHTML(booking.display_service_name || booking.service_name || __('Service'))} - ${formatTime(booking.start_time)}</div>
                    <div class="ysp-status-row">${statusBadgeHTML(booking.status)} <span class="ysp-status-badge ${safeClassToken(booking.payment_status, 'unpaid')}">${escapeHTML(paymentLabel(booking.payment_status))}</span></div>
                </div>
                <strong class="ysp-checkout-amount">${needsPrice ? escapeHTML(__('Price to confirm')) : `<small>${escapeHTML(__('Balance due'))}</small> ${escapeHTML(portalMoney(booking.balance_due, booking.balance_currency))}`}</strong>
            </div>
            ${!needsPrice ? `<div class="ysp-checkout-help">
                <strong>${escapeHTML(__('In-person checkout'))}</strong>
                <span>${escapeHTML(squareNote)}</span>
            </div>` : ''}
            <div class="ysp-checkout-groups">
                ${needsPrice ? checkoutPriceReviewHTML(priceRows) : `
                <section class="ysp-checkout-group" id="ysp-loyalty-section" style="display:none;"></section>
                ${parseFloat(booking.balance_due || 0) > 0 ? takePaymentHTML(booking) : ''}
                <section class="ysp-checkout-group">
                    <div class="ysp-checkout-group-title">${escapeHTML(__('Collect now'))}</div>
                    <div class="ysp-sheet-actions ysp-checkout-actions">
                        ${yspData.squareAppUrl ? '<button class="ysp-action-btn ysp-checkout-primary" data-open-square-app="1">' + escapeHTML(__('Open Square App')) + '</button>' : ''}
                        ${hasSquareCheckout ? '<button class="ysp-action-btn complete" data-checkout-op="mark_square_pos">' + escapeHTML(__('Paid in Square POS')) + '</button>' : ''}
                        <button class="ysp-action-btn call" data-checkout-op="mark_cash">${escapeHTML(__('Mark paid manually'))}</button>
                    </div>
                </section>
                <section class="ysp-checkout-group">
                    <div class="ysp-checkout-group-title">${escapeHTML(__('Payment link'))}</div>
                    <div class="ysp-sheet-actions ysp-checkout-actions">
                        ${payUrl ? '<button class="ysp-action-btn call" data-open-pay-link="1">' + escapeHTML(__('Open link')) + '</button><button class="ysp-action-btn call" data-copy-pay-link="1">' + escapeHTML(__('Copy link')) + '</button>' : '<p class="ysp-sheet-muted">' + escapeHTML(__('No payment link configured yet.')) + '</p>'}
                        ${payUrl ? '<button class="ysp-action-btn call" data-checkout-op="send_request" data-channel="email">' + escapeHTML(__('Email link')) + '</button><button class="ysp-action-btn call" data-checkout-op="send_request" data-channel="sms">' + escapeHTML(__('SMS link')) + '</button><button class="ysp-action-btn call" data-checkout-op="send_request" data-channel="whatsapp">' + escapeHTML(__('WhatsApp link')) + '</button>' : ''}
                    </div>
                </section>
                `}
                <section class="ysp-checkout-group ysp-checkout-danger">
                    <button class="ysp-action-btn cancel" data-checkout-op="mark_unpaid">${escapeHTML(__('Mark unpaid'))}</button>
                </section>
                ${showNoShowTools ? `
                <section class="ysp-checkout-group ysp-checkout-danger">
                    <div class="ysp-checkout-group-title">${escapeHTML(__('Square no-show fee'))}</div>
                    <p class="ysp-sheet-muted">${escapeHTML(yspData.squareNoShowFeeNote || __('Open Square and charge the approved no-show or late-cancellation fee, then mark it here.'))}</p>
                    <div class="ysp-sheet-actions ysp-checkout-actions">
                        ${yspData.squareAppUrl ? '<button class="ysp-action-btn call" data-open-square-app="1">' + escapeHTML(__('Open Square App')) + '</button>' : ''}
                        ${payUrl ? '<button class="ysp-action-btn call" data-open-pay-link="1">' + escapeHTML(__('Open Square link')) + '</button>' : ''}
                        ${booking.square_booking_id ? '<button class="ysp-action-btn call" data-copy-square-booking="1">' + escapeHTML(__('Copy Square booking ID')) + '</button>' : ''}
                        <button class="ysp-action-btn complete" data-checkout-op="mark_no_show_fee_square">${escapeHTML(__('Mark fee charged'))} (${escapeHTML(portalMoney(squareNoShowFeeAmount()))})</button>
                        <button class="ysp-action-btn cancel" data-checkout-op="waive_no_show_fee">${escapeHTML(__('Waive no-show fee'))}</button>
                    </div>
                </section>` : ''}
            </div>
        `;
        $('ysp-sheet-body').querySelectorAll('[data-checkout-op]').forEach(btn => {
            btn.addEventListener('click', () => staffCheckout(booking.id, btn.dataset.checkoutOp, btn.dataset.channel || 'email', btn));
        });
        if (needsPrice) {
            bindCheckoutPriceReview(booking);
        } else {
            loadLoyaltySection(booking);
            bindTakePayment(booking);
        }
        const squareAppBtn = $('ysp-sheet-body').querySelector('[data-open-square-app]');
        if (squareAppBtn) {
            squareAppBtn.addEventListener('click', () => window.open(yspData.squareAppUrl, '_blank', 'noopener'));
        }
        const openPayBtn = $('ysp-sheet-body').querySelector('[data-open-pay-link]');
        if (openPayBtn) {
            openPayBtn.addEventListener('click', () => window.open(payUrl, '_blank', 'noopener'));
        }
        const copyPayBtn = $('ysp-sheet-body').querySelector('[data-copy-pay-link]');
        if (copyPayBtn) {
            copyPayBtn.addEventListener('click', () => copyText(payUrl));
        }
        const copySquareBookingBtn = $('ysp-sheet-body').querySelector('[data-copy-square-booking]');
        if (copySquareBookingBtn) {
            copySquareBookingBtn.addEventListener('click', () => copyText(booking.square_booking_id || ''));
        }
        forceCheckoutFullscreen();
        $('ysp-sheet-body').scrollTop = 0;
        $('ysp-detail-sheet').scrollTop = 0;
        $('ysp-detail-overlay').classList.add('open', 'ysp-checkout-overlay');
        document.body.classList.add('ysp-overlay-lock');
    }

    /* 4.9.0: take payment - tip and split tenders recorded in the ledger. */
    const checkoutMethods = [['cash', __('Cash')], ['card', __('Card')], ['gift_card', __('Gift card')], ['other', __('Other')]];

    function tenderRowHTML(amount, method) {
        const options = checkoutMethods.map(([key, label]) => `<option value="${key}"${key === method ? ' selected' : ''}>${escapeHTML(label)}</option>`).join('');
        return `<div class="ysp-tender-row">
            <select class="ysp-input" data-tender-method aria-label="${escapeHTML(__('Payment method'))}">${options}</select>
            <input class="ysp-input" type="number" inputmode="decimal" min="0" step="0.01" data-tender-amount value="${amount.toFixed(2)}" aria-label="${escapeHTML(__('Amount'))}">
            <button type="button" class="ysp-tender-remove" data-tender-remove aria-label="${escapeHTML(__('Remove'))}">&times;</button>
        </div>`;
    }

    function takePaymentHTML(booking) {
        const due = Math.max(0, parseFloat(booking.balance_due || 0));
        return `
            <section class="ysp-checkout-group ysp-take-payment" data-take-payment>
                <div class="ysp-checkout-group-title">${escapeHTML(__('Take payment'))}</div>
                <p class="ysp-sheet-muted ysp-record-only-note">${escapeHTML(__('This only records money you already collected. It does not charge a card. Run card payments on your terminal first, then record them here.'))}</p>
                <div class="ysp-tip-row" role="group" aria-label="${escapeHTML(__('Tip'))}">
                    <span>${escapeHTML(__('Tip'))}</span>
                    <button type="button" class="ysp-chip active" data-tip-pct="0">${escapeHTML(__('No tip'))}</button>
                    ${[15, 20, 25].map(p => `<button type="button" class="ysp-chip" data-tip-pct="${p}">${p}%</button>`).join('')}
                    <input class="ysp-input ysp-tip-custom" type="number" inputmode="decimal" min="0" step="0.01" placeholder="${escapeHTML(__('Custom'))}" data-tip-custom aria-label="${escapeHTML(__('Custom tip amount'))}">
                </div>
                <div class="ysp-pay-total"><span>${escapeHTML(__('Total to collect'))}</span><strong data-pay-total>${escapeHTML(portalMoney(due, booking.balance_currency))}</strong></div>
                <div data-tenders>${tenderRowHTML(due, 'card')}</div>
                <button type="button" class="ysp-link-btn" data-tender-add>${escapeHTML(__('+ Split payment'))}</button>
                <p class="ysp-sheet-muted" data-pay-hint role="status" aria-live="polite"></p>
                <div class="ysp-sheet-actions ysp-checkout-actions">
                    <button type="button" class="ysp-action-btn ysp-checkout-primary" data-record-payment>${escapeHTML(__('Record payment'))}</button>
                </div>
            </section>`;
    }

    function bindTakePayment(booking) {
        const box = $('ysp-sheet-body').querySelector('[data-take-payment]');
        if (!box) return;
        const due = Math.max(0, parseFloat(booking.balance_due || 0));
        const base = Math.max(0, parseFloat(booking.total_price || 0)) || due;
        const requestKey = 'sp' + Date.now().toString(36) + Math.random().toString(36).slice(2, 10);
        let tip = 0;
        const rows = () => Array.from(box.querySelectorAll('.ysp-tender-row'));
        const tendered = () => rows().reduce((sum, row) => sum + (parseFloat(row.querySelector('[data-tender-amount]').value) || 0), 0);
        const refresh = () => {
            const total = Math.round((due + tip) * 100) / 100;
            box.querySelector('[data-pay-total]').textContent = portalMoney(total, booking.balance_currency);
            const left = Math.round((total - tendered()) * 100) / 100;
            box.querySelector('[data-pay-hint]').textContent = left > 0.009
                ? __('%s left to collect').replace('%s', portalMoney(left, booking.balance_currency))
                : (left < -0.009 ? __('More than the total. Give change in cash and enter only what the visit costs.') : '');
            rows().forEach(row => { row.querySelector('[data-tender-remove]').hidden = rows().length < 2; });
        };
        const setTip = value => {
            const previous = tip;
            tip = Math.max(0, Math.round(value * 100) / 100);
            const first = rows()[0];
            if (first && rows().length === 1) {
                const input = first.querySelector('[data-tender-amount]');
                input.value = Math.max(0, (parseFloat(input.value) || 0) + tip - previous).toFixed(2);
            }
            refresh();
        };
        box.querySelectorAll('[data-tip-pct]').forEach(btn => btn.addEventListener('click', () => {
            box.querySelectorAll('[data-tip-pct]').forEach(b => b.classList.toggle('active', b === btn));
            box.querySelector('[data-tip-custom]').value = '';
            setTip(base * (parseFloat(btn.dataset.tipPct) || 0) / 100);
        }));
        box.querySelector('[data-tip-custom]').addEventListener('input', e => {
            box.querySelectorAll('[data-tip-pct]').forEach(b => b.classList.remove('active'));
            setTip(parseFloat(e.target.value) || 0);
        });
        box.querySelector('[data-tenders]').addEventListener('input', refresh);
        box.querySelector('[data-tenders]').addEventListener('click', e => {
            const remove = e.target.closest('[data-tender-remove]');
            if (remove && rows().length > 1) { remove.closest('.ysp-tender-row').remove(); refresh(); }
        });
        box.querySelector('[data-tender-add]').addEventListener('click', () => {
            if (rows().length >= 4) return;
            const left = Math.max(0, Math.round((due + tip - tendered()) * 100) / 100);
            box.querySelector('[data-tenders]').insertAdjacentHTML('beforeend', tenderRowHTML(left, 'cash'));
            refresh();
        });
        box.querySelector('[data-record-payment]').addEventListener('click', e => {
            if ($('ysp-sheet-body').querySelector('[data-loyalty-confirm], [data-loyalty-resume]')) { toast(__('Confirm the selected reward or clear it before marking this appointment paid.')); return; }
            const tenders = rows().map(row => ({ method: row.querySelector('[data-tender-method]').value, amount: parseFloat(row.querySelector('[data-tender-amount]').value) || 0 })).filter(t => t.amount > 0);
            if (!tenders.length) { toast(__('Enter the amount you collected.')); return; }
            const btn = e.currentTarget;
            btn.disabled = true;
            jQuery.post(yspData.ajaxUrl, {
                action: 'yatoon_staff_checkout',
                nonce: yspData.nonce,
                staff_id: state.staffId,
                portal_token: state.portalToken,
                booking_id: booking.id,
                checkout_op: 'record_payment',
                tenders: JSON.stringify(tenders),
                tip: tip.toFixed(2),
                request_key: requestKey,
            }, function(resp) {
                if (resp && resp.success) {
                    toast(resp.data.message || __('Payment recorded.'), 3200);
                    closeDetail();
                    loadSchedule(true);
                } else {
                    btn.disabled = false;
                    toast(resp && resp.data && resp.data.message ? resp.data.message : __('Payment could not be saved. Please try again.'), 3600);
                }
            }).fail(function() {
                btn.disabled = false;
                toast(__('Network error. Please try again.'));
            });
        });
        refresh();
    }

    function openNoShowFeeSheet(booking) {
        if (!booking || !squareNoShowFeeEnabled() || !state.permissions.checkout) return false;
        booking.status = 'no_show';
        openCheckoutSheet(booking);
        toast(__('No-show marked. Decide whether to charge the Square fee.'), 3200);
        return true;
    }

    function forceCheckoutFullscreen() {
        const overlay = $('ysp-detail-overlay');
        const sheet = $('ysp-detail-sheet');
        const body = $('ysp-sheet-body');
        if (!overlay || !sheet || !body) return;
        Object.assign(overlay.style, {
            position: 'fixed',
            inset: '0',
            left: '0',
            right: '0',
            top: '0',
            bottom: '0',
            width: '100vw',
            maxWidth: 'none',
            padding: '0',
            alignItems: 'stretch',
            justifyContent: 'stretch',
            transform: 'none',
        });
        Object.assign(sheet.style, {
            position: 'fixed',
            inset: '0',
            left: '0',
            right: '0',
            top: '0',
            bottom: '0',
            width: '100vw',
            maxWidth: 'none',
            height: '100dvh',
            maxHeight: 'none',
            minHeight: '100dvh',
            margin: '0',
            borderRadius: '0',
            transform: 'none',
            overflow: 'hidden',
        });
        Object.assign(body.style, {
            width: '100%',
            maxWidth: 'none',
            height: '100dvh',
            maxHeight: 'none',
            margin: '0',
            overflowX: 'hidden',
            overflowY: 'auto',
        });
    }

    function clearCheckoutFullscreen() {
        const overlay = $('ysp-detail-overlay');
        const sheet = $('ysp-detail-sheet');
        const body = $('ysp-sheet-body');
        [overlay, sheet, body].forEach(el => {
            if (!el) return;
            el.removeAttribute('style');
        });
    }

    function staffCheckout(bookingId, checkoutOp, channel, btn) {
        if (['mark_square_pos', 'mark_cash'].includes(checkoutOp) && $('ysp-sheet-body').querySelector('[data-loyalty-confirm], [data-loyalty-resume]')) { toast(__('Confirm the selected reward or clear it before marking this appointment paid.')); return; }
        if (btn) btn.disabled = true;
        jQuery.post(yspData.ajaxUrl, {
            action: 'yatoon_staff_checkout',
            nonce: yspData.nonce,
            staff_id: state.staffId,
            portal_token: state.portalToken,
            booking_id: bookingId,
            checkout_op: checkoutOp,
            expected_payment_status: (Object.values(state.schedule).flat().find(b => String(b.id) === String(bookingId)) || {}).payment_status || '',
            channel,
        }, function(resp) {
            if (btn) btn.disabled = false;
            if (resp.success) {
                if (resp.data.whatsapp_url) {
                    window.open(resp.data.whatsapp_url, '_blank', 'noopener');
                }
                toast(resp.data.message || __('Checkout updated'));
                closeDetail();
                loadSchedule(true);
                if (state.currentView === 'checkout') {
                    setTimeout(renderCheckoutView, 300);
                }
            } else {
                toast(resp.data && resp.data.message ? resp.data.message : __('Checkout failed'));
            }
        }).fail(function() {
            if (btn) btn.disabled = false;
            toast(__('Network error'));
        });
    }

    function openMessageComposer(client) {
        if (!client || !state.permissions.send_messages) return;
        state.messageBookingId = client.booking_id || 0;
        const defaultMsg = `Hi ${client.customer_name || ''}, this is ${yspData.bizName || __('Yatoon')} about your appointment.`;
        $('ysp-editor-body').innerHTML = `
            <div class="ysp-sheet-time">${escapeHTML(__('Message'))}</div>
            <div class="ysp-sheet-customer">${escapeHTML(client.customer_name || __('Unnamed client'))}</div>
            <div class="ysp-sheet-service">${escapeHTML(client.customer_phone || '')}</div>
            <div class="ysp-message-template-row">
                <button type="button" data-message-template="Hi ${escapeHTML(client.customer_name || '')}, this is ${escapeHTML(yspData.bizName || __('Yatoon'))} confirming your appointment.">${escapeHTML(__('Confirm'))}</button>
                <button type="button" data-message-template="Hi ${escapeHTML(client.customer_name || '')}, this is ${escapeHTML(yspData.bizName || __('Yatoon'))}. We have an opening soon if you would like to book.">${escapeHTML(__('Opening'))}</button>
                <button type="button" data-message-template="Hi ${escapeHTML(client.customer_name || '')}, this is ${escapeHTML(yspData.bizName || __('Yatoon'))}. Thank you for visiting today.">${escapeHTML(__('Thanks'))}</button>
            </div>
            <label class="ysp-editor-label" for="ysp-message-body">${escapeHTML(__('Message'))}</label>
            <textarea id="ysp-message-body" class="ysp-editor-textarea" rows="5">${escapeHTML(defaultMsg)}</textarea>
            <div class="ysp-sheet-actions">
                <button class="ysp-action-btn complete" id="ysp-send-sms">${escapeHTML(__('Send SMS'))}</button>
                <button class="ysp-action-btn call" id="ysp-send-whatsapp">${escapeHTML(__('WhatsApp'))}</button>
                <button class="ysp-action-btn cancel" id="ysp-cancel-message">${escapeHTML(__('Close'))}</button>
            </div>
        `;
        $('ysp-editor-overlay').classList.add('open');
        $('ysp-editor-body').querySelectorAll('[data-message-template]').forEach(btn => {
            btn.addEventListener('click', function() {
                $('ysp-message-body').value = this.dataset.messageTemplate || '';
            });
        });
        $('ysp-cancel-message').addEventListener('click', closeEditor);
        $('ysp-send-sms').addEventListener('click', () => sendClientMessage(client.id, 'sms'));
        $('ysp-send-whatsapp').addEventListener('click', () => sendClientMessage(client.id, 'whatsapp'));
    }

    function sendClientMessage(clientId, channel) {
        const btn = channel === 'sms' ? $('ysp-send-sms') : $('ysp-send-whatsapp');
        btn.disabled = true;
        jQuery.post(yspData.ajaxUrl, {
            action: 'yatoon_staff_send_message',
            nonce: yspData.nonce,
            staff_id: state.staffId,
            portal_token: state.portalToken,
            client_id: clientId,
            booking_id: state.messageBookingId || 0,
            channel,
            message: $('ysp-message-body').value,
        }, function(resp) {
            btn.disabled = false;
            if (resp.success) {
                if (resp.data.whatsapp_url) {
                    window.open(resp.data.whatsapp_url, '_blank', 'noopener');
                }
                toast(resp.data.message || __('Message ready'));
            } else {
                toast(resp.data && resp.data.message ? resp.data.message : __('Could not send message'));
            }
        }).fail(function() {
            btn.disabled = false;
            toast(__('Network error'));
        });
    }

    /* Detail sheet */
    let closeDesignPreview = null;

    function openDesignPreview(url) {
        if (!url) return;
        // The original link must never accept executable or non-web URLs.
        let imageUrl;
        try {
            imageUrl = new URL(url, window.location.href);
            if (!['https:', 'http:'].includes(imageUrl.protocol)) return;
        } catch (error) {
            return;
        }
        if (closeDesignPreview) closeDesignPreview();
        const trigger = document.activeElement;
        const safeUrl = escapeHTML(imageUrl.href);
        const lightbox = document.createElement('div');
        lightbox.className = 'ysp-design-lightbox';
        lightbox.innerHTML = `
            <div class="ysp-design-lightbox-panel" role="dialog" aria-modal="true" aria-labelledby="ysp-design-preview-title">
                <div class="ysp-design-lightbox-toolbar">
                    <div><strong id="ysp-design-preview-title">${escapeHTML(__('Design reference'))}</strong><span>${escapeHTML(__('Full-size image'))}</span></div>
                    <button type="button" class="ysp-design-lightbox-close" aria-label="${escapeHTML(__('Close image preview'))}"><svg viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M6 6l12 12M18 6L6 18"/></svg></button>
                </div>
                <div class="ysp-design-lightbox-stage">
                    <img src="${safeUrl}" alt="${escapeHTML(__('Customer design reference'))}">
                    <p class="ysp-design-lightbox-status" role="status">${escapeHTML(__('Loading image…'))}</p>
                </div>
                <div class="ysp-design-lightbox-footer"><a href="${safeUrl}" target="_blank" rel="noopener noreferrer">${escapeHTML(__('Open original'))}<svg viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M14 4h6v6M20 4L10 14M10 4H4v16h16v-6"/></svg></a></div>
            </div>
        `;
        const image = lightbox.querySelector('img');
        const status = lightbox.querySelector('.ysp-design-lightbox-status');
        image.addEventListener('load', () => { status.hidden = true; });
        image.addEventListener('error', () => {
            image.hidden = true;
            status.hidden = false;
            status.textContent = __('Image could not be loaded. Try Open original.');
        });
        // Keep the underlying sheet and its scroll position, but remove it from
        // keyboard and assistive-technology navigation until the image closes.
        const sheets = Array.from(document.querySelectorAll('.ysp-overlay.open'))
            .map(sheet => ({ sheet, inert: sheet.hasAttribute('inert') }));
        sheets.forEach(({ sheet }) => sheet.setAttribute('inert', ''));
        document.body.classList.add('ysp-design-preview-lock');
        document.body.appendChild(lightbox);
        const closeButton = lightbox.querySelector('.ysp-design-lightbox-close');
        const originalLink = lightbox.querySelector('a');
        const close = () => {
            document.removeEventListener('keydown', onKeydown, true);
            lightbox.remove();
            document.body.classList.remove('ysp-design-preview-lock');
            sheets.forEach(({ sheet, inert }) => { if (!inert) sheet.removeAttribute('inert'); });
            closeDesignPreview = null;
            if (trigger && trigger.isConnected) trigger.focus({ preventScroll: true });
        };
        const onKeydown = e => {
            if (e.key === 'Escape') {
                e.preventDefault();
                e.stopImmediatePropagation();
                close();
            } else if (e.key === 'Tab') {
                if (e.shiftKey && document.activeElement === closeButton) {
                    e.preventDefault();
                    originalLink.focus();
                } else if (!e.shiftKey && document.activeElement === originalLink) {
                    e.preventDefault();
                    closeButton.focus();
                }
            }
        };
        closeDesignPreview = close;
        closeButton.addEventListener('click', close);
        lightbox.addEventListener('click', e => { if (e.target === lightbox) close(); });
        document.addEventListener('keydown', onKeydown, true);
        closeButton.focus({ preventScroll: true });
    }
    function openGroupEditPicker(booking) {
        const items = booking._groupBookings.map(sub => {
            const subDuration = Math.round((new Date(sub.end_time) - new Date(sub.start_time)) / 60000);
            return `
                <button type="button" class="ysp-client-card ysp-visit-card" data-edit-sub="${sub.id}">
                    <span class="ysp-visit-time">${visitTimeChip(sub.start_time)}</span>
                    <span class="ysp-client-main">
                        <strong>${escapeHTML(sub.service_name || __('Service'))}</strong>
                        <span>${subDuration} ${escapeHTML(__('min'))} - ${escapeHTML(appointmentPriceLabel(sub))}</span>
                    </span>
                    <span class="ysp-client-meta">${escapeHTML(__('Edit'))}</span>
                </button>
            `;
        }).join('');

        $('ysp-sheet-body').innerHTML = `
            <div class="ysp-detail-top">
                <button type="button" class="ysp-detail-close" data-ysp-close="detail" aria-label="${escapeHTML(__('Close'))}">&times;</button>
            </div>
            <h2 style="margin:4px 0 4px;">${escapeHTML(__('Which service?'))}</h2>
            <p style="color:#6b7280;font-size:13px;margin:0 0 16px;">This visit has ${booking._groupBookings.length} services. Pick one to edit its time, staff, or notes.</p>
            <div class="ysp-client-list">${items}</div>
            <div class="ysp-sheet-actions" style="margin-top:16px;">
                <button class="ysp-action-btn cancel" data-back-to-detail="1">${escapeHTML(__('Back'))}</button>
            </div>
        `;
        $('ysp-sheet-body').querySelectorAll('[data-edit-sub]').forEach(btn => {
            btn.addEventListener('click', () => {
                const sub = booking._groupBookings.find(s => String(s.id) === String(btn.dataset.editSub));
                if (sub) openBookingEditor(sub);
            });
        });
        const backBtn = $('ysp-sheet-body').querySelector('[data-back-to-detail]');
        if (backBtn) backBtn.addEventListener('click', () => openDetail(booking));
    }

    /** "10:45 AM" as a tidy two-line chip: big time, small AM/PM (24-hour clocks show the time only). */
    function visitTimeChip(value) {
        const text = String(formatTime(value) || '').trim();
        // "10:45 AM", "10:45 a.m." or "上午10:45": keep the clock big and the day-period small.
        const match = text.match(/^(\D*?)\s*(\d{1,2}[:.]\d{2})\s*(\D*)$/);
        if (!match) return '<b>' + escapeHTML(text) + '</b>';
        const period = (match[1] + ' ' + match[3]).trim();
        return '<b>' + escapeHTML(match[2]) + '</b>' + (period ? '<small>' + escapeHTML(period) + '</small>' : '');
    }

    function openDetail(booking) {
        state.activeBooking = booking;
        const duration = Math.round((new Date(booking.end_time) - new Date(booking.start_time)) / 60000);
        const endTime = formatTime(booking.end_time);
        const staffLabel = state.permissions.view_all_schedules && booking.staff_name ? ' - ' + escapeHTML(booking.staff_name) : '';
        const startTime = businessWallDate(booking.start_time);
        const showNoShow = Date.now() >= startTime.getTime();
        const bookingDate = booking._date || state.weekDays[state.tab];
        const editAction = state.permissions.edit_booking ? '<button type="button" class="ysp-detail-edit" data-edit-booking="1">' + escapeHTML(__('Edit')) + '</button>' : '';
        const paymentDue = appointmentPriceLabel(booking);
        const designReferences = (booking._isGroup ? booking._groupBookings : [booking])
            .filter(item => item && item.design_image_url);
        const designReferenceHtml = designReferences.length ? `
            <section class="ysp-square-section ysp-design-reference">
                <h3>${escapeHTML(_n('Design reference', 'Design references', designReferences.length))}</h3>
                <div class="ysp-design-reference-list">
                    ${designReferences.map((item, index) => `
                        <article class="ysp-design-reference-item">
                            <div class="ysp-design-reference-label">
                                <strong>${designReferences.length > 1 ? (index + 1) + '. ' : ''}${escapeHTML(item.service_name || __('Service'))}</strong>
                                ${item.option_names ? `<span>${escapeHTML(item.option_names)}</span>` : ''}
                                ${state.permissions.view_all_schedules && item.staff_name ? `<span>${escapeHTML(__('Staff: %s').replace('%s', item.staff_name))}</span>` : ''}
                            </div>
                            <button type="button" data-preview-design="${escapeHTML(item.design_image_url)}">
                                <img src="${escapeHTML(item.design_image_url)}" alt="${escapeHTML(__('Design reference for %s').replace('%s', item.service_name || __('Service')))}">
                                <span>${escapeHTML(__('Preview full-size image'))}</span>
                            </button>
                        </article>
                    `).join('')}
                </div>
            </section>` : '';
        const nextAction = state.permissions.update_status ? visitNextAction(booking) : null;
        const checkoutButton = state.permissions.checkout ? '<button type="button" class="ysp-d2-btn primary" data-checkout-booking="1">' + escapeHTML(__('Review & checkout')) + '</button>' : '';
        const nextButton = nextAction ? `<button type="button" class="ysp-d2-btn ${checkoutButton ? 'secondary' : 'primary'}" data-action="${escapeHTML(nextAction.status)}">${escapeHTML(nextAction.label)}</button>` : '';
        const actionBar = (checkoutButton || nextButton) ? `<div class="ysp-d2-bar">${nextButton}${checkoutButton}</div>` : '';
        const noShowRow = (state.permissions.update_status && showNoShow) ? `<button type="button" class="ysp-d2-row danger" data-action="no_show"><span><strong>${escapeHTML(__('No-show'))}</strong><em>${escapeHTML(__('Appointment time has started'))}</em></span></button>` : '';
        const squareRows = (state.permissions.update_status ? (booking._isGroup ? booking._groupBookings : [booking]) : [])
            .filter(sub => Array.isArray(sub.square_addon_choices) && sub.square_addon_choices.length)
            .map(sub => `<button type="button" class="ysp-d2-row" data-square-addons="${escapeHTML(String(sub.id))}"><span><strong>${escapeHTML(__('Record Square add-ons'))}</strong><em>${escapeHTML([booking._isGroup ? sub.service_name : '', sub.square_extra_note].filter(Boolean).join(' · '))}</em></span></button>`).join('');
        const moreRows = [
            squareRows,
            noShowRow,
            state.permissions.cancel_booking ? `<button type="button" class="ysp-d2-row danger" data-cancel-booking="1"><span><strong>${escapeHTML(__('Cancel appointment'))}</strong></span></button>` : '',
        ].filter(Boolean).join('');
        const totalValue = paymentDue;
        const staffName = booking.staff_name || state.staffName || '';
        const clientCount = parseInt(booking.client_booking_count || 0, 10);
        const hasContext = !!(booking.client_allergies || booking.client_preferences || booking.client_notes || clientCount);
        let runningStart = new Date(booking.start_time);
        const serviceLines = booking._isGroup ? booking._groupBookings.map(sub => {
            // Start time is a running offset from the visit start so every
            // line shows when it begins even when stored rows are not staggered.
            const subDuration = Math.round((new Date(sub.end_time) - new Date(sub.start_time)) / 60000) || duration;
            const itemStart = new Date(runningStart);
            runningStart = new Date(runningStart.getTime() + subDuration * 60000);
            const subStaff = state.permissions.view_all_schedules && sub.staff_name ? ' &middot; ' + escapeHTML(sub.staff_name) : '';
            return `<div class="ysp-d2-line"><span><strong>${escapeHTML(sub.service_name || __('Service'))}</strong>${sub.option_names ? `<em>${escapeHTML(sub.option_names)}</em>` : ''}${sub.square_extra_note ? `<em>${escapeHTML(sub.square_extra_note)}</em>` : ''}<em>${formatTime(itemStart)} &middot; ${escapeHTML(__('%d min').replace('%d', subDuration))}${subStaff}</em></span><b>${escapeHTML(appointmentPriceLabel(sub))}</b></div>`;
        }).join('') : `<div class="ysp-d2-line"><span><strong>${escapeHTML(booking.service_name || booking.display_service_name || __('Service'))}</strong>${booking.option_names ? `<em>${escapeHTML(booking.option_names)}</em>` : ''}${booking.square_extra_note ? `<em>${escapeHTML(booking.square_extra_note)}</em>` : ''}<em>${escapeHTML(__('%d min').replace('%d', duration))}${staffLabel}</em></span><b>${escapeHTML(paymentDue)}</b></div>`;
        const contactButtons = [
            booking.customer_phone ? '<button type="button" class="ysp-d2-chip" data-call-customer="1">' + escapeHTML(__('Call customer')) + '</button>' : '',
            booking.customer_phone && state.permissions.send_messages ? '<button type="button" class="ysp-d2-chip" data-message-booking="1">' + escapeHTML(__('Message customer')) + '</button>' : '',
        ].filter(Boolean).join('');

        $('ysp-sheet-body').innerHTML = `
            <div class="ysp-detail-top">
                <button type="button" class="ysp-detail-close" data-ysp-close="detail" aria-label="${escapeHTML(__('Close'))}">&times;</button>
                <span class="ysp-d2-title">${escapeHTML(__('Appointment'))}</span>
                ${editAction || '<span class="ysp-d2-spacer"></span>'}
            </div>
            <div class="ysp-d2">
                <section class="ysp-d2-card ysp-d2-hero">
                    <div class="ysp-d2-badges">${statusBadgeHTML(booking.status)}<span class="ysp-status-badge ${safeClassToken(booking.payment_status, 'unpaid')}">${escapeHTML(paymentLabel(booking.payment_status))}</span>${isNewClient(booking) ? `<span class="ysp-status-badge arrived">${escapeHTML(__('New client'))}</span>` : ''}</div>
                    <button type="button" class="ysp-d2-customer" data-open-client-profile="1">
                        <span><strong>${escapeHTML(booking.customer_name || __('Appointment'))}</strong>${booking.customer_phone ? `<em>${escapeHTML(booking.customer_phone)}</em>` : ''}</span>
                        <i aria-hidden="true">&rsaquo;</i>
                    </button>
                    ${contactButtons ? `<div class="ysp-d2-contact">${contactButtons}</div>` : ''}
                    <div class="ysp-d2-when">
                        <div><span>${escapeHTML(__('Date and time'))}</span><strong>${formatDate(bookingDate)}</strong><em>${formatTime(booking.start_time)} - ${endTime} &middot; ${escapeHTML(__('%d min').replace('%d', duration))}</em></div>
                        ${staffName ? `<div><span>${escapeHTML(__('Staff'))}</span><strong>${escapeHTML(staffName)}</strong>${booking.created_at ? `<em>${escapeHTML(__('Booked on %s').replace('%s', formatDateValue(booking.created_at)))}</em>` : ''}</div>` : ''}
                    </div>
                </section>

                ${booking.client_allergies ? `<section class="ysp-d2-alert"><span>${escapeHTML(__('Allergies'))}</span><strong>${escapeHTML(booking.client_allergies)}</strong></section>` : ''}

                <section class="ysp-d2-card">
                    <h3>${escapeHTML(__('Services and items'))}</h3>
                    ${serviceLines}
                    <div class="ysp-d2-total"><span>${escapeHTML(__('Total'))}</span><strong>${escapeHTML(totalValue)}</strong></div>
                </section>

                ${booking.notes ? `<section class="ysp-d2-card"><h3>${escapeHTML(__('Appointment note'))}</h3><div class="ysp-d2-note">${escapeHTML(booking.notes)}</div></section>` : ''}

                ${designReferenceHtml}

                ${hasContext ? `
                <section class="ysp-d2-card">
                    <h3>${escapeHTML(__('Client context'))}</h3>
                    <div class="ysp-d2-facts">
                        <div><span>${escapeHTML(__('Visit history'))}</span><strong>${escapeHTML(_n('%d appointment', '%d appointments', clientCount).replace('%d', clientCount))}</strong>${booking.client_last_booking ? `<em>${escapeHTML(__('Last visit %s').replace('%s', businessWallDate(Number(booking.client_last_booking)).toLocaleDateString(window.yspLocale || undefined, { month: 'short', day: 'numeric', year: 'numeric' })))}</em>` : ''}</div>
                        ${booking.client_preferences ? `<div><span>${escapeHTML(__('Preferences'))}</span><strong>${escapeHTML(booking.client_preferences)}</strong></div>` : ''}
                        ${booking.client_notes ? `<div><span>${escapeHTML(__('Recent notes'))}</span><strong>${escapeHTML(booking.client_notes)}</strong></div>` : ''}
                    </div>
                </section>` : ''}

                ${moreRows ? `<section class="ysp-d2-list">${moreRows}</section>` : ''}
                ${actionBar}
            </div>
        `;

        $('ysp-sheet-body').querySelectorAll('[data-action]').forEach(btn => {
            btn.addEventListener('click', () => {
                if (btn.dataset.action === 'no_show' && !window.confirm(__('Mark this appointment as no-show?'))) {
                    return;
                }
                const ids = booking._isGroup ? booking._groupBookings.map(s => s.id) : booking.id;
                updateStatus(ids, btn.dataset.action);
            });
        });
        const profileBtn = $('ysp-sheet-body').querySelector('[data-open-client-profile]');
        if (profileBtn) profileBtn.addEventListener('click', e => {
            e.preventDefault();
            e.stopPropagation();
            if (!state.permissions.view_clients) {
                showClientAccessDenied();
                return;
            }
            openClientDetail(clientFromBooking(booking));
        });
        $('ysp-sheet-body').querySelectorAll('[data-call-customer]').forEach(btn => {
            btn.addEventListener('click', () => {
                if (booking.customer_phone) window.location.href = 'tel:' + booking.customer_phone;
            });
        });
        const editBtn = $('ysp-sheet-body').querySelector('[data-edit-booking]');
        if (editBtn) editBtn.addEventListener('click', () => {
            if (booking._isGroup) {
                openGroupEditPicker(booking);
            } else {
                openBookingEditor(booking);
            }
        });
        $('ysp-sheet-body').querySelectorAll('[data-preview-design]').forEach(designPreviewBtn => {
            designPreviewBtn.addEventListener('click', e => {
                e.preventDefault();
                e.stopPropagation();
                openDesignPreview(designPreviewBtn.dataset.previewDesign || '');
            });
        });
        const cancelBtn = $('ysp-sheet-body').querySelector('[data-cancel-booking]');
        if (cancelBtn) cancelBtn.addEventListener('click', () => cancelBooking(booking.id));
        $('ysp-sheet-body').querySelectorAll('[data-square-addons]').forEach(btn => {
            btn.addEventListener('click', e => {
                e.preventDefault();
                const sub = (booking._isGroup ? booking._groupBookings : [booking]).find(x => String(x.id) === btn.dataset.squareAddons);
                if (sub) openSquareAddons(btn, sub);
            });
        });
        $('ysp-sheet-body').querySelectorAll('[data-checkout-booking]').forEach(btn => {
            btn.addEventListener('click', e => {
                e.preventDefault();
                e.stopPropagation();
                openCheckoutSheet(booking);
            });
        });
        const messageBookingBtn = $('ysp-sheet-body').querySelector('[data-message-booking]');
        if (messageBookingBtn) {
            messageBookingBtn.addEventListener('click', () => openMessageComposer({
                id: 0,
                booking_id: booking.id,
                customer_name: booking.customer_name,
                customer_phone: booking.customer_phone,
                customer_email: booking.customer_email,
            }));
        }

        $('ysp-detail-overlay').classList.add('open');
        document.body.classList.add('ysp-overlay-lock');
    }

    function closeDetail() {
        $('ysp-detail-overlay').classList.remove('open');
        $('ysp-detail-overlay').classList.remove('ysp-settings-overlay');
        $('ysp-detail-overlay').classList.remove('ysp-checkout-overlay');
        clearCheckoutFullscreen();
        document.body.classList.remove('ysp-overlay-lock');
        state.activeBooking = null;
        setBottomNavActive(state.currentView);
    }

    function closeEditor() {
        $('ysp-editor-overlay').classList.remove('open');
    }

    function renderMoreMenu() {
        document.querySelectorAll('.ysp-bottom-nav-btn').forEach(btn => btn.classList.remove('active'));
        if ($('ysp-bottom-more-btn')) $('ysp-bottom-more-btn').classList.add('active');
        $('ysp-sheet-body').innerHTML = `
            <div class="ysp-settings-panel">
                <div class="ysp-settings-head">
                    <button type="button" class="ysp-settings-close" data-ysp-close="detail" aria-label="${escapeHTML(__('Close'))}">&times;</button>
                    <strong>${escapeHTML(__('More'))}</strong>
                    <span></span>
                </div>
                <section class="ysp-more-actions">
                    ${yspData.timeClockEnabled ? '<button type="button" data-more-action="timeclock"><span>' + escapeHTML(__('Time clock')) + '</span><b>' + escapeHTML(__('Clock in and out, and your hours')) + '</b></button>' : ''}
                    <button type="button" data-more-action="profile"><span>${escapeHTML(__('My profile'))}</span><b>${escapeHTML(__('Name, bio and calendar color'))}</b></button>
                    ${yspData.earningsEnabled ? '<button type="button" data-more-action="earnings"><span>' + escapeHTML(__('My earnings')) + '</span><b>' + escapeHTML(__('Sales, commission and tips')) + '</b></button>' : ''}
                    <button type="button" data-more-action="calendar"><span>${escapeHTML(__('Calendar settings'))}</span><b>${escapeHTML(__('View and employee filters'))}</b></button>
                    ${(state.permissions.request_time_off || state.permissions.approve_time_off) ? '<button type="button" data-more-action="timeoff"><span>' + escapeHTML(__('Time off')) + '</span><b>' + escapeHTML(__('Requests and approvals')) + '</b></button>' : ''}
                    ${!pushSupported() && isIos() && !isStandaloneDisplay() ? `<button type="button" data-more-action="install"><span>${escapeHTML(__('Booking alerts'))}</span><b>${escapeHTML(__('On iPhone, install the app first to get alerts'))}</b></button>` : ''}
                    ${pushSupported() ? `<button type="button" data-more-action="push"><span>${escapeHTML(__('Booking alerts'))}</span><b>${escapeHTML(state.pushOn ? __('On for this device. Tap to turn off') : __('Get notified about new, moved and cancelled bookings'))}</b></button>` : ''}
                    <button type="button" data-more-action="refresh"><span>${escapeHTML(__('Refresh'))}</span><b>${escapeHTML(__('Sync the latest appointments'))}</b></button>
                    ${canOfferInstall() ? '<button type="button" data-more-action="install"><span>' + escapeHTML(__('Install app')) + '</span><b>' + escapeHTML(__('Opens full screen, straight from your Home Screen')) + '</b></button>' : ''}
                    <button type="button" data-more-action="logout" class="danger"><span>${escapeHTML(__('Sign out'))}</span><b>${escapeHTML(__('End this staff session'))}</b></button>
                </section>
            </div>
        `;
        $('ysp-detail-overlay').classList.add('open', 'ysp-settings-overlay');
        document.body.classList.add('ysp-overlay-lock');
        $('ysp-sheet-body').querySelectorAll('[data-more-action]').forEach(btn => {
            btn.addEventListener('click', () => {
                const action = btn.dataset.moreAction;
                if (action === 'profile') renderStaffProfile();
                if (action === 'calendar') renderCalendarSettings();
                if (action === 'earnings') renderEarnings('today');
                if (action === 'timeclock') renderTimeClock();
                if (action === 'timeoff') renderTimeOff();
                if (action === 'install') runInstallFlow();
                if (action === 'push') {
                    closeDetail();
                    if (state.pushOn) {
                        disableStaffPush().then(() => toast(__('Booking alerts are off for this device.')));
                    } else {
                        enableStaffPush(true).then(r => toast((r && r.data && r.data.message) || __('Notifications are on for this device.')))
                            .catch(err => toast(err && err.message === 'denied' ? __('Notifications are blocked for this site in your phone settings.') : __('Notifications are not available here. On iPhone, add the app to the Home Screen first.'), 3600));
                    }
                }
                if (action === 'refresh') {
                    closeDetail();
                    loadSchedule(false);
                }
                if (action === 'logout') {
                    closeDetail();
                    logout();
                }
            });
        });
    }

    function renderStaffProfileError(message) {
        $('ysp-sheet-body').innerHTML = `
            <div class="ysp-settings-panel">
                <div class="ysp-settings-head">
                    <button type="button" class="ysp-settings-close" data-ysp-close="detail" aria-label="${escapeHTML(__('Close'))}">&times;</button>
                    <strong>${escapeHTML(__('My profile'))}</strong><span></span>
                </div>
                <p class="ysp-sheet-muted">${escapeHTML(message || __('Unable to load profile'))}</p>
                <div class="ysp-sheet-actions"><button type="button" class="ysp-action-btn primary" id="ysp-profile-retry">${escapeHTML(__('Try again'))}</button></div>
            </div>`;
        $('ysp-profile-retry').addEventListener('click', renderStaffProfile);
    }

    function renderStaffProfile() {
        $('ysp-sheet-body').innerHTML = '<div class="ysp-loading-wrap"><div class="ysp-spinner"></div></div>';
        jQuery.post(yspData.ajaxUrl, {
            action: 'yatoon_staff_get_profile',
            nonce: yspData.nonce,
            staff_id: state.staffId,
            portal_token: state.portalToken,
        }, function(resp) {
            if (!resp.success) {
                renderStaffProfileError((resp.data && resp.data.message) || __('Unable to load profile'));
                return;
            }
            const profile = resp.data.profile || {};
            $('ysp-sheet-body').innerHTML = `
                <div class="ysp-settings-panel">
                    <div class="ysp-settings-head">
                        <button type="button" class="ysp-settings-close" data-ysp-close="detail" aria-label="${escapeHTML(__('Close'))}">&times;</button>
                        <strong>${escapeHTML(__('My profile'))}</strong><span></span>
                    </div>
                    <label class="ysp-editor-label" for="ysp-profile-name">${escapeHTML(__('Display name'))}</label>
                    <input class="ysp-editor-input" id="ysp-profile-name" maxlength="120" value="${escapeHTML(profile.name || '')}">
                    <label class="ysp-editor-label" for="ysp-profile-bio">${escapeHTML(__('Bio or specialty'))}</label>
                    <textarea class="ysp-editor-textarea" id="ysp-profile-bio" rows="5" maxlength="1000">${escapeHTML(profile.bio || '')}</textarea>
                    <label class="ysp-editor-label" for="ysp-profile-color">${escapeHTML(__('Calendar color'))}</label>
                    <input class="ysp-editor-input ysp-profile-color" id="ysp-profile-color" type="color" value="${escapeHTML(profile.calendar_color || '#ec4899')}">
                    <p class="ysp-sheet-muted">${escapeHTML(__('Your email and access permissions are managed by an administrator.'))}</p>
                    <div class="ysp-sheet-actions"><button type="button" class="ysp-action-btn primary" id="ysp-profile-save">${escapeHTML(__('Save profile'))}</button></div>
                </div>`;
            $('ysp-profile-save').addEventListener('click', function() {
                const button = this;
                const originalLabel = button.textContent;
                button.disabled = true;
                button.textContent = __('Saving...');
                jQuery.post(yspData.ajaxUrl, {
                    action: 'yatoon_staff_save_profile',
                    nonce: yspData.nonce,
                    staff_id: state.staffId,
                    portal_token: state.portalToken,
                    name: $('ysp-profile-name').value,
                    bio: $('ysp-profile-bio').value,
                    calendar_color: $('ysp-profile-color').value,
                }, function(saveResp) {
                    button.disabled = false;
                    button.textContent = originalLabel;
                    if (!saveResp.success) {
                        toast((saveResp.data && saveResp.data.message) || __('Unable to save profile'));
                        return;
                    }
                    state.staffName = saveResp.data.profile.name;
                    if ($('ysp-staff-name')) $('ysp-staff-name').textContent = state.staffName;
                    toast(saveResp.data.message || __('Profile saved'));
                    closeDetail();
                }).fail(function() {
                    button.disabled = false;
                    button.textContent = originalLabel;
                    toast(__('Network error'));
                });
            });
        }).fail(function() {
            renderStaffProfileError(__('Network error. Check your connection and try again.'));
        });
    }

    /* 4.12.0: the signed-in employee's own sales, commission and tips. */
    function renderEarnings(period) {
        const periods = [['today', __('Today')], ['week', __('This week')], ['last_week', __('Last week')], ['month', __('This month')], ['last_month', __('Last month')]];
        $('ysp-sheet-body').innerHTML = '<div class="ysp-loading-wrap"><div class="ysp-spinner"></div></div>';
        $('ysp-detail-overlay').classList.add('open', 'ysp-settings-overlay');
        document.body.classList.add('ysp-overlay-lock');
        jQuery.post(yspData.ajaxUrl, {
            action: 'yatoon_staff_get_earnings',
            nonce: yspData.nonce,
            staff_id: state.staffId,
            portal_token: state.portalToken,
            period,
        }, function(resp) {
            if (!resp || !resp.success) {
                toast(resp && resp.data && resp.data.message ? resp.data.message : __('Could not load earnings.'));
                closeDetail();
                return;
            }
            const d = resp.data;
            const t = d.totals || {};
            const rows = d.rows || [];
            const tile = (value, label) => `<div class="ysp-earn-tile"><strong>${escapeHTML(value)}</strong><span>${escapeHTML(label)}</span></div>`;
            $('ysp-sheet-body').innerHTML = `
                <div class="ysp-settings-panel ysp-earn">
                    <div class="ysp-settings-head">
                        <button type="button" class="ysp-settings-close" data-ysp-close="detail" aria-label="${escapeHTML(__('Close'))}">&times;</button>
                        <strong>${escapeHTML(__('My earnings'))}</strong>
                        <span></span>
                    </div>
                    <div class="ysp-earn-periods" role="tablist">
                        ${periods.map(([key, label]) => `<button type="button" role="tab" class="ysp-chip${key === d.period ? ' active' : ''}" aria-selected="${key === d.period ? 'true' : 'false'}" data-earn-period="${key}">${escapeHTML(label)}</button>`).join('')}
                    </div>
                    <p class="ysp-sheet-muted ysp-earn-range">${escapeHTML(d.range || '')}</p>
                    <div class="ysp-earn-tiles">
                        ${tile(t.earned || '', d.commission_available ? __('Commission + tips') : __('Tips'))}
                        ${d.commission_available ? tile(t.commission || '', __('Commission')) : ''}
                        ${tile(t.tips || '', __('Tips'))}
                        ${tile(t.sales || '', __('Service sales'))}
                        ${tile(String(t.count || 0), __('Appointments'))}
                    </div>
                    ${t.upcoming_count ? `<p class="ysp-earn-upcoming">${escapeHTML(__('Still booked: %1$s appointments, %2$s').replace('%1$s', t.upcoming_count).replace('%2$s', t.upcoming_sales))}</p>` : ''}
                    <section class="ysp-earn-list">
                        ${rows.length ? rows.map(r => `
                            <article class="ysp-earn-row${r.upcoming ? ' is-upcoming' : ''}">
                                <div><b>${escapeHTML(r.when)}</b><span>${escapeHTML([r.service, r.client].filter(Boolean).join(' · '))}</span><em>${escapeHTML(r.state)}</em></div>
                                <div class="ysp-earn-amounts"><b>${escapeHTML(r.sale)}</b>${r.commission ? `<span>${escapeHTML(__('Commission'))} ${escapeHTML(r.commission)}</span>` : ''}${r.tip ? `<span>${escapeHTML(__('Tip'))} ${escapeHTML(r.tip)}</span>` : ''}</div>
                            </article>`).join('') : `<p class="ysp-sheet-muted">${escapeHTML(__('No appointments in this period.'))}</p>`}
                    </section>
                    <p class="ysp-sheet-muted">${escapeHTML(d.commission_available ? __('Commission is added when an appointment is marked completed. Tips show once payment is recorded. Final pay is confirmed by the owner.') : __('Tips show once payment is recorded. Final pay is confirmed by the owner.'))}</p>
                </div>`;
            $('ysp-sheet-body').querySelectorAll('[data-earn-period]').forEach(btn => btn.addEventListener('click', () => renderEarnings(btn.dataset.earnPeriod)));
        }).fail(function() {
            toast(__('Network error'));
            closeDetail();
        });
    }

    /* 4.13.0: clock in and out, and this week's hours. */
    function renderTimeClock(prefetched) {
        $('ysp-detail-overlay').classList.add('open', 'ysp-settings-overlay');
        document.body.classList.add('ysp-overlay-lock');
        const paint = function(d) {
            const rows = d.rows || [];
            $('ysp-sheet-body').innerHTML = `
                <div class="ysp-settings-panel ysp-clock">
                    <div class="ysp-settings-head">
                        <button type="button" class="ysp-settings-close" data-ysp-close="detail" aria-label="${escapeHTML(__('Close'))}">&times;</button>
                        <strong>${escapeHTML(__('Time clock'))}</strong>
                        <span></span>
                    </div>
                    <div class="ysp-clock-status${d.clocked_in ? ' is-in' : ''}">
                        <span>${escapeHTML(d.clocked_in ? __('Clocked in since %s').replace('%s', d.since) : __('Not clocked in'))}</span>
                        <button type="button" class="ysp-clock-btn" id="ysp-clock-btn" data-op="${d.clocked_in ? 'out' : 'in'}">${escapeHTML(d.clocked_in ? __('Clock out') : __('Clock in'))}</button>
                    </div>
                    ${(d.missing || []).length ? `<p class="ysp-sheet-notice">${escapeHTML(__('No clock-out recorded on %s. Ask the owner to fix it.').replace('%s', d.missing.join(', ')))}</p>` : ''}
                    <div class="ysp-earn-tiles ysp-clock-tiles">
                        <div class="ysp-earn-tile"><strong>${escapeHTML(d.today || '')}</strong><span>${escapeHTML(__('Today'))}</span></div>
                        <div class="ysp-earn-tile"><strong>${escapeHTML(d.week || '')}</strong><span>${escapeHTML(__('This week'))}</span></div>
                    </div>
                    <p class="ysp-sheet-muted ysp-earn-range">${escapeHTML(d.range || '')}</p>
                    <section class="ysp-earn-list">
                        ${rows.length ? rows.map(r => `
                            <article class="ysp-earn-row${r.state === 'missing' ? ' is-missing' : ''}">
                                <div><b>${escapeHTML(r.date)}</b><span>${escapeHTML(r.in)} – ${escapeHTML(r.state === 'closed' ? r.out : (r.state === 'open' ? __('now') : __('no clock-out')))}</span>${r.edited ? `<em>${escapeHTML(__('Changed by the owner'))}</em>` : ''}</div>
                                <div class="ysp-earn-amounts"><b>${escapeHTML(r.hours || '—')}</b></div>
                            </article>`).join('') : `<p class="ysp-sheet-muted">${escapeHTML(__('No hours this week yet.'))}</p>`}
                    </section>
                    <p class="ysp-sheet-muted">${escapeHTML(__('Clocking in also puts you on today’s turn list. Hours are confirmed by the owner.'))}</p>
                </div>`;
            const btn = $('ysp-clock-btn');
            btn.addEventListener('click', function() {
                const op = btn.dataset.op;
                btn.disabled = true;
                jQuery.post(yspData.ajaxUrl, {
                    action: 'yatoon_staff_clock',
                    nonce: yspData.nonce,
                    staff_id: state.staffId,
                    portal_token: state.portalToken,
                    op,
                }, function(resp) {
                    if (!resp || !resp.success) {
                        btn.disabled = false;
                        toast(resp && resp.data && resp.data.message ? resp.data.message : __('Could not save. Please try again.'));
                        return;
                    }
                    if (resp.data.message) toast(resp.data.message);
                    paint(resp.data);
                }).fail(function() {
                    btn.disabled = false;
                    toast(__('Network error'));
                });
            });
        };
        if (prefetched) {
            paint(prefetched);
            return;
        }
        $('ysp-sheet-body').innerHTML = '<div class="ysp-loading-wrap"><div class="ysp-spinner"></div></div>';
        jQuery.post(yspData.ajaxUrl, {
            action: 'yatoon_staff_time_clock',
            nonce: yspData.nonce,
            staff_id: state.staffId,
            portal_token: state.portalToken,
        }, function(resp) {
            if (!resp || !resp.success) {
                toast(resp && resp.data && resp.data.message ? resp.data.message : __('Could not load your hours.'));
                closeDetail();
                return;
            }
            paint(resp.data);
        }).fail(function() {
            toast(__('Network error'));
            closeDetail();
        });
    }

    function renderTimeOff() {
        $('ysp-sheet-body').innerHTML = '<div class="ysp-loading-wrap"><div class="ysp-spinner"></div></div>';
        $('ysp-detail-overlay').classList.add('open', 'ysp-settings-overlay');
        document.body.classList.add('ysp-overlay-lock');
        jQuery.post(yspData.ajaxUrl, {
            action: 'yatoon_staff_get_time_off',
            nonce: yspData.nonce,
            staff_id: state.staffId,
            portal_token: state.portalToken,
        }, function(resp) {
            if (!resp.success) {
                toast(resp.data && resp.data.message ? resp.data.message : __('Could not load time off'));
                return;
            }
            const requests = resp.data.requests || [];
            const canApprove = !!resp.data.can_approve;
            const tomorrow = new Date();
            tomorrow.setDate(tomorrow.getDate() + 1);
            const defaultDate = tomorrow.getFullYear() + '-' + String(tomorrow.getMonth() + 1).padStart(2, '0') + '-' + String(tomorrow.getDate()).padStart(2, '0');
            $('ysp-sheet-body').innerHTML = `
                <div class="ysp-settings-panel ysp-timeoff-panel">
                    <div class="ysp-settings-head">
                        <button type="button" class="ysp-settings-close" data-ysp-close="detail" aria-label="${escapeHTML(__('Close'))}">&times;</button>
                        <strong>${escapeHTML(__('Time off'))}</strong>
                        <span></span>
                    </div>
                    ${state.permissions.request_time_off ? `
                    <section>
                        <h3>${escapeHTML(__('New request'))}</h3>
                        <label class="ysp-editor-label" for="ysp-timeoff-date">${escapeHTML(__('Date'))}</label>
                        <input class="ysp-editor-input" id="ysp-timeoff-date" type="date" value="${defaultDate}">
                        <label class="ysp-timeoff-all"><input id="ysp-timeoff-all-day" type="checkbox"> ${escapeHTML(__('All day'))}</label>
                        <div class="ysp-editor-grid" id="ysp-timeoff-hours">
                            <div><label class="ysp-editor-label" for="ysp-timeoff-start">${escapeHTML(__('Start'))}</label><input class="ysp-editor-input" id="ysp-timeoff-start" type="time" value="09:00"></div>
                            <div><label class="ysp-editor-label" for="ysp-timeoff-end">${escapeHTML(__('End'))}</label><input class="ysp-editor-input" id="ysp-timeoff-end" type="time" value="17:00"></div>
                        </div>
                        <label class="ysp-editor-label" for="ysp-timeoff-reason">${escapeHTML(__('Reason'))}</label>
                        <input class="ysp-editor-input" id="ysp-timeoff-reason" type="text" maxlength="255" placeholder="${escapeHTML(__('Vacation, appointment, personal'))}">
                        <button type="button" class="ysp-small-primary ysp-timeoff-submit" id="ysp-timeoff-submit">${escapeHTML(__('Send request'))}</button>
                    </section>` : ''}
                    <section>
                        <h3>${canApprove ? __('Requests to review') : __('My requests')}</h3>
                        <div class="ysp-timeoff-list">
                            ${requests.length ? requests.map(r => `
                                <article class="ysp-timeoff-request ${escapeHTML(r.status)}">
                                    <div><strong>${canApprove ? escapeHTML(r.staff_name || __('Staff')) : escapeHTML(String(r.start_at).slice(0, 10))}</strong><span>${canApprove ? escapeHTML(String(r.start_at).slice(0, 10)) + ' - ' : ''}${parseInt(r.is_all_day || 0, 10) ? __('All day') : escapeHTML(String(r.start_at).slice(11, 16) + ' - ' + String(r.end_at).slice(11, 16))}</span></div>
                                    <p>${escapeHTML(r.reason || __('No reason provided'))}</p>
                                    <span class="ysp-timeoff-status">${escapeHTML(r.status)}</span>
                                    ${canApprove && r.status === 'pending' ? `<div class="ysp-timeoff-review"><button type="button" data-review="${r.id}" data-decision="approved">${escapeHTML(__('Approve'))}</button><button type="button" data-review="${r.id}" data-decision="rejected" class="danger">${escapeHTML(__('Reject'))}</button></div>` : ''}
                                </article>
                            `).join('') : '<div class="ysp-today-open"><strong>' + escapeHTML(__('No requests')) + '</strong><span>' + escapeHTML(__('Time off requests will appear here.')) + '</span></div>'}
                        </div>
                    </section>
                </div>
            `;
            const allDay = $('ysp-timeoff-all-day');
            if (allDay) allDay.addEventListener('change', () => {
                $('ysp-timeoff-hours').style.display = allDay.checked ? 'none' : '';
            });
            const submit = $('ysp-timeoff-submit');
            if (submit) submit.addEventListener('click', () => submitTimeOff(submit));
            $('ysp-sheet-body').querySelectorAll('[data-review]').forEach(btn => {
                btn.addEventListener('click', () => reviewTimeOff(btn.dataset.review, btn.dataset.decision, btn));
            });
        }).fail(function() {
            toast(__('Network error'));
        });
    }

    function submitTimeOff(button) {
        button.disabled = true;
        jQuery.post(yspData.ajaxUrl, {
            action: 'yatoon_staff_request_time_off',
            nonce: yspData.nonce,
            staff_id: state.staffId,
            portal_token: state.portalToken,
            date: $('ysp-timeoff-date').value,
            all_day: $('ysp-timeoff-all-day').checked ? 1 : 0,
            start: $('ysp-timeoff-start').value,
            end: $('ysp-timeoff-end').value,
            reason: $('ysp-timeoff-reason').value.trim(),
        }, function(resp) {
            button.disabled = false;
            toast(resp.success ? (resp.data.message || __('Request sent')) : (resp.data && resp.data.message ? resp.data.message : __('Could not send request')));
            if (resp.success) renderTimeOff();
        }).fail(function() {
            button.disabled = false;
            toast(__('Network error'));
        });
    }

    function reviewTimeOff(requestId, decision, button) {
        button.disabled = true;
        jQuery.post(yspData.ajaxUrl, {
            action: 'yatoon_staff_review_time_off',
            nonce: yspData.nonce,
            staff_id: state.staffId,
            portal_token: state.portalToken,
            request_id: requestId,
            decision,
        }, function(resp) {
            toast(resp.success ? (resp.data.message || __('Updated')) : (resp.data && resp.data.message ? resp.data.message : __('Could not update request')));
            if (resp.success) renderTimeOff();
            else button.disabled = false;
        }).fail(function() {
            button.disabled = false;
            toast(__('Network error'));
        });
    }

    function renderCalendarSettings() {
        const staff = state.permissions.view_all_schedules && state.staffRoster.length ? state.staffRoster : [{ id: String(state.staffId), name: state.staffName || 'Staff', color: '' }];
        const selected = state.selectedStaffIds && state.selectedStaffIds.length ? state.selectedStaffIds.map(String) : staff.map(s => String(s.id));
        const modeLabels = { month: __('Month'), week: __('Week'), day: __('Day'), list: __('List') };
        const fallbackColors = ['#e58b16', '#84cc16', '#a855f7', '#1677ff', '#22c55e'];
        const staffColorChoices = ['#ec4899', '#ef4444', '#f97316', '#d97706', '#65a30d', '#16a34a', '#0d9488', '#0284c7', '#2563eb', '#6366f1', '#9333ea', '#78716c'];
        $('ysp-sheet-body').innerHTML = `
            <div class="ysp-settings-panel ysp-cs">
                <div class="ysp-settings-head">
                    <button type="button" class="ysp-settings-close" data-ysp-close="detail" aria-label="${escapeHTML(__('Close'))}">&times;</button>
                    <strong>${escapeHTML(__('Calendar'))}</strong>
                    <button type="button" class="ysp-settings-done" data-ysp-close="detail">${escapeHTML(__('Done'))}</button>
                </div>
                <section class="ysp-cs-card">
                    <h3>${escapeHTML(__('Calendar view'))}</h3>
                    <div class="ysp-cs-seg" role="radiogroup">
                        ${['month', 'week', 'day', 'list'].map(mode => `
                        <label class="ysp-cs-seg-opt">
                            <input type="radio" name="ysp-calendar-mode" value="${mode}" ${state.calendarMode === mode ? 'checked' : ''}>
                            <span>${escapeHTML(modeLabels[mode])}</span>
                        </label>`).join('')}
                    </div>
                </section>
                <section class="ysp-cs-card">
                    <h3>${escapeHTML(__('Employees'))}</h3>
                    ${staff.length > 1 ? `<p class="ysp-cs-hint">${escapeHTML(__('Employees are shown in the order you select them. Turn one off and on again to move it to the end. Tap a color dot to change that employee\'s calendar color.'))}</p>` : ''}
                    <div class="ysp-cs-list">
                    ${staff.map((s, i) => `
                        <div class="ysp-cs-emp" data-staff-id="${escapeHTML(s.id)}">
                            <label class="ysp-settings-row employee">
                                <span><button type="button" class="ysp-cs-swatch" data-color-for="${escapeHTML(s.id)}" style="--c:${validStaffColor(s.color) || fallbackColors[i % 5]}" aria-label="${escapeHTML(__('Change calendar color'))}: ${escapeHTML(s.name)}"></button>${escapeHTML(s.name)}</span>
                                <b class="ysp-cs-order" aria-hidden="true"></b>
                                <input type="checkbox" value="${escapeHTML(s.id)}" ${selected.includes(String(s.id)) ? 'checked' : ''}>
                            </label>
                            <div class="ysp-cs-palette" hidden>
                                ${staffColorChoices.map(c => `<button type="button" class="ysp-cs-chip" data-pick-color="${c}" style="--c:${c}" aria-label="${c}"></button>`).join('')}
                            </div>
                        </div>
                    `).join('')}
                    </div>
                </section>
            </div>
        `;
        $('ysp-detail-overlay').classList.add('open', 'ysp-settings-overlay');
        document.body.classList.add('ysp-overlay-lock');
        const rows = Array.from($('ysp-sheet-body').querySelectorAll('.ysp-settings-row.employee'));
        const paintOrder = () => {
            const order = orderedStaffRoster().map(s => String(s.id));
            const checkedIds = rows.map(r => r.querySelector('input')).filter(i => i.checked).map(i => String(i.value));
            const shownOrder = order.filter(id => checkedIds.includes(id));
            rows.forEach(row => {
                const input = row.querySelector('input');
                const badge = row.querySelector('.ysp-cs-order');
                const n = shownOrder.indexOf(String(input.value)) + 1;
                badge.textContent = input.checked && staff.length > 1 ? String(n) : '';
            });
        };
        paintOrder();
        const applyStaffColor = (id, color) => {
            const row = (state.staffRoster || []).find(x => String(x.id) === String(id));
            if (row) row.color = color;
            const entry = staff.find(x => String(x.id) === String(id));
            if (entry) entry.color = color;
            const swatch = $('ysp-sheet-body').querySelector('.ysp-cs-swatch[data-color-for="' + id + '"]');
            if (swatch) swatch.style.setProperty('--c', color || '');
            Object.keys(state.schedule || {}).forEach(day => (state.schedule[day] || []).forEach(b => {
                if (String(b.staff_id || state.staffId) === String(id)) b.staff_color = color;
            }));
        };
        $('ysp-sheet-body').querySelectorAll('.ysp-cs-swatch').forEach(btn => {
            btn.addEventListener('click', event => {
                event.preventDefault();
                event.stopPropagation();
                const emp = btn.closest('.ysp-cs-emp');
                const palette = emp.querySelector('.ysp-cs-palette');
                const open = palette.hidden;
                $('ysp-sheet-body').querySelectorAll('.ysp-cs-palette').forEach(p => { p.hidden = true; });
                palette.hidden = !open;
                const current = String(btn.style.getPropertyValue('--c')).trim().toLowerCase();
                palette.querySelectorAll('.ysp-cs-chip').forEach(chip => chip.classList.toggle('is-current', chip.dataset.pickColor === current));
            });
        });
        $('ysp-sheet-body').querySelectorAll('.ysp-cs-chip').forEach(chip => {
            chip.addEventListener('click', () => {
                const emp = chip.closest('.ysp-cs-emp');
                const id = emp.dataset.staffId;
                const color = chip.dataset.pickColor;
                const swatch = emp.querySelector('.ysp-cs-swatch');
                const previous = String(swatch.style.getPropertyValue('--c')).trim();
                applyStaffColor(id, color);
                emp.querySelector('.ysp-cs-palette').hidden = true;
                renderStaffTabs();
                renderSchedule();
                jQuery.post(yspData.ajaxUrl, {
                    action: 'yatoon_staff_set_color',
                    nonce: yspData.nonce,
                    staff_id: state.staffId,
                    portal_token: state.portalToken,
                    target_staff_id: id,
                    calendar_color: color
                }, function(resp) {
                    if (resp && resp.success) return;
                    applyStaffColor(id, previous);
                    renderStaffTabs();
                    renderSchedule();
                    toast((resp && resp.data && resp.data.message) || __('The color could not be saved.'));
                }).fail(function() {
                    applyStaffColor(id, previous);
                    renderStaffTabs();
                    renderSchedule();
                    toast(__('Network error'));
                });
            });
        });
        $('ysp-sheet-body').querySelectorAll('input[name="ysp-calendar-mode"]').forEach(input => {
            input.addEventListener('change', () => {
                setCalendarMode(input.value);
            });
        });
        $('ysp-sheet-body').querySelectorAll('.ysp-settings-row.employee input').forEach(input => {
            input.addEventListener('change', () => {
                const checked = Array.from($('ysp-sheet-body').querySelectorAll('.ysp-settings-row.employee input:checked')).map(el => el.value);
                if (!checked.length) {
                    input.checked = true;
                    return;
                }
                const order = orderedStaffRoster().map(s => String(s.id));
                if (input.checked) {
                    const at = order.indexOf(String(input.value));
                    if (at > -1) order.splice(at, 1);
                    order.push(String(input.value));
                }
                state.staffOrder = order;
                saveStaffOrder();
                state.selectedStaffIds = checked.length === staff.length ? null : order.filter(id => checked.map(String).includes(id));
                saveStaffFilter();
                paintOrder();
                renderStaffTabs();
                renderDayTabs();
                renderSchedule();
            });
        });
    }

    function editorField(id, label, type, value) {
        return `<label class="ysp-editor-label" for="${id}">${escapeHTML(__(label))}</label>
            <input id="${id}" class="ysp-editor-input" type="${type}" value="${escapeHTML(value || '')}">`;
    }

    function loadEditorData(done) {
        jQuery.post(yspData.ajaxUrl, {
            action: 'yatoon_staff_get_booking_form_data',
            nonce: yspData.nonce,
            staff_id: state.staffId,
            portal_token: state.portalToken,
        }, function(resp) {
            if (!resp.success) {
                toast(resp.data && resp.data.message ? resp.data.message : __('Could not load form'));
                return;
            }
            done(resp.data || {});
        }).fail(function() {
            toast(__('Network error'));
        });
    }

    function openBookingEditor(booking, preset = {}) {
        if (booking && !state.permissions.edit_booking) {
            toast(__('You do not have permission to edit appointments.'));
            return;
        }
        if (!booking && !state.permissions.create_booking) {
            toast(__('You do not have permission to add appointments.'));
            return;
        }
        loadEditorData(function(data) {
            const services = data.services || [];
            const staff = data.staff || [];
            const start = businessWallDate(booking ? booking.start_time : (preset.start_time || Date.now()));
            const dateVal = start.getFullYear() + '-' + String(start.getMonth() + 1).padStart(2, '0') + '-' + String(start.getDate()).padStart(2, '0');
            const timeVal = String(start.getHours()).padStart(2, '0') + ':' + String(start.getMinutes()).padStart(2, '0');
            const serviceOptions = services.map(s => `<option value="${s.id}" data-duration="${s.duration_minutes}" ${booking && String(booking.service_id) === String(s.id) ? 'selected' : ''}>${escapeHTML(s.category ? s.category + ' - ' + s.name : s.name)}</option>`).join('');
            const selectedOptionIds = booking && booking.option_ids ? String(booking.option_ids).split(',').map(String) : [];
            const optionPicker = (serviceId) => {
                const svc = services.find(s => String(s.id) === String(serviceId));
                const opts = svc && Array.isArray(svc.options) ? svc.options : [];
                if (!opts.length) return '<p class="ysp-editor-help">' + escapeHTML(__('No variations or add-ons for this service.')) + '</p>';
                return opts.map(o => {
                    const isAddon = String(o.group_name || '') === 'Add-on';
                    const checked = selectedOptionIds.includes(String(o.id));
                    return `<label class="ysp-service-option ${isAddon ? 'is-addon' : 'is-main'}">
                        <input type="${isAddon ? 'checkbox' : 'radio'}" name="${isAddon ? 'ysp-addon-options[]' : 'ysp-main-option'}" value="${o.id}" data-duration="${o.duration_minutes || 0}" ${checked ? 'checked' : ''}>
                        <span><strong>${escapeHTML(o.name)}</strong><small>${isAddon ? escapeHTML(__('Add-on')) + ' · ' : ''}${escapeHTML(__('%d min').replace('%d', parseInt(o.duration_minutes || 0, 10)))}</small></span>
                    </label>`;
                }).join('');
            };
            const selectedStaff = booking ? booking.staff_id : (preset.staff_id || state.staffId);
            const staffOptions = staff.map(s => `<option value="${s.id}" ${String(selectedStaff) === String(s.id) ? 'selected' : ''}>${escapeHTML(s.name)}</option>`).join('');

            $('ysp-editor-body').innerHTML = `
                <div class="ysp-ed">
                <div class="ysp-sheet-time">${booking ? __('Edit appointment') : __('Add appointment')}</div>
                <section class="ysp-ed-card">
                    <h3>${escapeHTML(__('Customer'))}</h3>
                    ${editorField('ysp-customer-search', __('Search existing client'), 'search', '')}
                    <div id="ysp-client-results" class="ysp-client-results"></div>
                    ${editorField('ysp-edit-name', __('Customer name'), 'text', booking ? booking.customer_name : '')}
                    <div class="ysp-editor-grid"${booking && booking.contact_hidden ? ' hidden' : ''}>
                        <div>${editorField('ysp-edit-phone', 'Phone', 'tel', booking ? booking.customer_phone : '')}</div>
                        <div>${editorField('ysp-edit-email', 'Email', 'email', booking ? booking.customer_email : '')}</div>
                    </div>
                </section>
                <section class="ysp-ed-card">
                    <h3>${escapeHTML(__('Service'))}</h3>
                    ${booking && booking.square_edit_notice ? `<p class="ysp-editor-help ysp-square-edit-note">${escapeHTML(booking.square_edit_notice)}</p>` : ''}
                    <label class="ysp-editor-label" for="ysp-edit-service">${escapeHTML(__('Service'))}</label>
                    <select id="ysp-edit-service" class="ysp-editor-select">${serviceOptions}</select>
                    <div class="ysp-editor-label">${escapeHTML(__('Service details'))}</div>
                    <div id="ysp-edit-options" class="ysp-service-options">${optionPicker(booking ? booking.service_id : (services[0] && services[0].id))}</div>
                    <label class="ysp-editor-label" for="ysp-edit-staff">${escapeHTML(__('Staff'))}</label>
                    <select id="ysp-edit-staff" class="ysp-editor-select">${staffOptions}</select>
                </section>
                <section class="ysp-ed-card">
                    <h3>${escapeHTML(__('Date and time'))}</h3>
                    <div class="ysp-editor-grid ysp-editor-datetime">
                        <div>${editorField('ysp-edit-date', 'Date', 'date', dateVal)}</div>
                        <div>${editorField('ysp-edit-time', 'Time', 'time', timeVal)}</div>
                    </div>
                    <label class="ysp-editor-label" for="ysp-edit-duration">${escapeHTML(__('Duration (minutes)'))}</label>
                    <input id="ysp-edit-duration" class="ysp-editor-input" type="number" min="5" max="600" step="5" value="${(function () {
                        if (booking) return Math.max(5, Math.round((new Date(booking.end_time) - new Date(booking.start_time)) / 60000));
                        const sel = services.find(s => String(s.id) === String(services[0] && services[0].id));
                        return sel ? sel.duration_minutes : 60;
                    })()}">
                </section>
                <section class="ysp-ed-card">
                    <h3>${escapeHTML(__('Notes'))}</h3>
                    <textarea id="ysp-edit-notes" class="ysp-editor-textarea" rows="3" aria-label="${escapeHTML(__('Notes'))}">${escapeHTML(booking ? booking.notes : '')}</textarea>
                </section>
                <div class="ysp-sheet-actions ysp-ed-bar">
                    <button class="ysp-action-btn cancel" id="ysp-cancel-editor">${escapeHTML(__('Close'))}</button>
                    <button class="ysp-action-btn complete" id="ysp-save-booking">${booking ? __('Save changes') : __('Add appointment')}</button>
                </div>
                </div>
            `;
            $('ysp-editor-overlay').classList.add('open');
            $('ysp-cancel-editor').addEventListener('click', closeEditor);
            $('ysp-save-booking').addEventListener('click', function() { saveBooking(booking ? booking.id : 0); });
            $('ysp-customer-search').addEventListener('input', debounce(searchClients, 250));
            $('ysp-edit-options').addEventListener('change', function() {
                const svc = services.find(s => String(s.id) === String($('ysp-edit-service').value));
                let duration = parseInt(svc && svc.duration_minutes || 30, 10);
                let addons = 0;
                this.querySelectorAll('input:checked').forEach(input => {
                    const minutes = parseInt(input.dataset.duration || 0, 10);
                    if (input.type === 'radio' && minutes > 0) duration = minutes;
                    else if (input.type === 'checkbox') addons += minutes;
                });
                $('ysp-edit-duration').value = Math.min(600, Math.max(5, duration + addons));
            });
            $('ysp-edit-service').addEventListener('change', function() {
                const opt = this.options[this.selectedIndex];
                const dur = opt ? parseInt(opt.dataset.duration, 10) : 0;
                if (dur) $('ysp-edit-duration').value = dur;
                selectedOptionIds.length = 0;
                $('ysp-edit-options').innerHTML = optionPicker(this.value);
            });
        });
    }

    function debounce(fn, wait) {
        let timer = null;
        return function() {
            clearTimeout(timer);
            timer = setTimeout(fn, wait);
        };
    }

    function searchClients() {
        const term = $('ysp-customer-search').value.trim();
        if (term.length < 2) {
            clientSearchRequest++;
            $('ysp-client-results').innerHTML = '';
            return;
        }
        const requestId = ++clientSearchRequest;
        jQuery.post(yspData.ajaxUrl, {
            action: 'yatoon_staff_search_clients',
            nonce: yspData.nonce,
            staff_id: state.staffId,
            portal_token: state.portalToken,
            term,
        }, function(resp) {
            const search = $('ysp-customer-search');
            const results = $('ysp-client-results');
            if (requestId !== clientSearchRequest || !search || !results || search.value.trim() !== term) return;
            const clients = resp.success ? (resp.data.clients || []) : [];
            results.innerHTML = clients.map(c => `
                <button type="button" class="ysp-client-pick" data-name="${escapeHTML(c.customer_name)}" data-phone="${escapeHTML(c.customer_phone)}" data-email="${escapeHTML(c.customer_email)}">
                    <strong>${escapeHTML(c.customer_name || c.customer_phone || c.customer_email)}</strong>
                    <span>${escapeHTML(c.customer_phone || '')} ${escapeHTML(c.customer_email || '')}</span>
                </button>`).join('');
            results.querySelectorAll('.ysp-client-pick').forEach(btn => {
                btn.addEventListener('click', function() {
                    $('ysp-edit-name').value = this.dataset.name || '';
                    $('ysp-edit-phone').value = this.dataset.phone || '';
                    $('ysp-edit-email').value = this.dataset.email || '';
                    $('ysp-client-results').innerHTML = '';
                });
            });
        });
    }

    function saveBooking(bookingId, override, confirmSquareAddons) {
        const btn = $('ysp-save-booking');
        btn.disabled = true;
        editorNotice('');
        jQuery.ajax({
            url: yspData.ajaxUrl,
            type: 'POST',
            timeout: 70000,
            data: {
            action: 'yatoon_staff_save_booking',
            client_reference: btn.dataset.yatoonRequest || (btn.dataset.yatoonRequest = (window.crypto && crypto.randomUUID ? crypto.randomUUID() : 'ys-' + Date.now() + '-' + Math.random().toString(16).slice(2))),
            nonce: yspData.nonce,
            staff_id: state.staffId,
            portal_token: state.portalToken,
            booking_id: bookingId || 0,
            customer_name: $('ysp-edit-name').value.trim(),
            customer_phone: $('ysp-edit-phone').value.trim(),
            customer_email: $('ysp-edit-email').value.trim(),
            service_id: $('ysp-edit-service').value,
            booking_staff_id: $('ysp-edit-staff').value,
            date: $('ysp-edit-date').value,
            time: $('ysp-edit-time').value,
            duration_minutes: $('ysp-edit-duration').value,
            option_ids: JSON.stringify(Array.from(document.querySelectorAll('#ysp-edit-options input:checked')).map(el => parseInt(el.value, 10))),
            notes: $('ysp-edit-notes').value,
            override_availability: override ? 1 : 0,
            confirm_square_addons: confirmSquareAddons ? 1 : 0,
            },
        }).done(function(resp) {
            btn.disabled = false;
            if (resp && resp.success) {
                toast((resp.data && resp.data.message) || __('Saved'), 4200);
                closeEditor();
                closeDetail();
                loadSchedule(true);
            } else if (!override && resp && resp.data && resp.data.can_override && window.confirm(resp.data.message + '\n\n' + __('Book it anyway? Only managers can do this.'))) {
                saveBooking(bookingId, true, confirmSquareAddons);
            } else if (!confirmSquareAddons && resp && resp.data && resp.data.code === 'square_addons_confirm' && window.confirm(resp.data.message + '\n\n' + __('Change it anyway?'))) {
                saveBooking(bookingId, override, true);
            } else {
                const message = resp && resp.data && resp.data.message ? resp.data.message
                    : (resp === 0 || resp === '0' || resp === -1 || resp === '-1' ? __('Your session expired. Sign out, sign in again and retry.') : __('Could not save'));
                if (!editorNotice(message)) toast(message, 4200);
            }
        }).fail(function(xhr, status) {
            btn.disabled = false;
            const message = 'timeout' === status
                ? __('The server did not answer in time. The appointment may have been saved: check the schedule before trying again.')
                : (xhr && xhr.status ? __('The site returned an error (%d). Nothing was confirmed as saved; try again, and tell the administrator if it repeats.').replace('%d', xhr.status) : __('Network error'));
            if (!editorNotice(message)) toast(message, 4200);
        });
    }

    // Square's API never sends the add-ons a client picks on Square's own booking page.
    // Staff tick what they see in Square; it is saved here only.
    function openSquareAddons(anchor, sub) {
        const existing = anchor.parentNode.querySelector('.ysp-sq-addons');
        if (existing) { existing.remove(); return; }
        const box = document.createElement('div');
        box.className = 'ysp-sq-addons';
        const items = sub.square_addon_choices.map(c => {
            const price = c.price === null ? __('price varies') : portalMoney(c.price);
            return `<label class="ysp-sq-addon"><input type="checkbox" value="${escapeHTML(c.id)}"${c.single ? ` data-single-list="${escapeHTML(c.list_id)}"` : ''}${c.suggested ? ' checked' : ''}><span><strong>${escapeHTML(c.name)}</strong><em>+${parseInt(c.minutes, 10) || 0} min · ${escapeHTML(price)} · ${escapeHTML(c.list || '')}</em></span></label>`;
        }).join('');
        box.innerHTML = `<p class="ysp-sq-help">${escapeHTML(__('Tick what the client chose in Square. This is saved here only; nothing is sent to Square.'))}</p>${items}<button type="button" class="ysp-d2-btn primary ysp-sq-save">${escapeHTML(__('Save add-ons'))}</button>`;
        anchor.insertAdjacentElement('afterend', box);
        box.querySelectorAll('input[data-single-list]').forEach(input => input.addEventListener('change', () => {
            if (!input.checked) return;
            box.querySelectorAll('input[data-single-list]').forEach(other => { if (other !== input && other.dataset.singleList === input.dataset.singleList) other.checked = false; });
        }));
        box.querySelector('.ysp-sq-save').addEventListener('click', () => {
            const save = box.querySelector('.ysp-sq-save');
            save.disabled = true;
            jQuery.post(yspData.ajaxUrl, {
                action: 'yatoon_staff_confirm_square_addons',
                nonce: yspData.nonce,
                staff_id: state.staffId,
                portal_token: state.portalToken,
                booking_id: sub.id,
                modifier_ids: Array.from(box.querySelectorAll('input:checked')).map(i => i.value),
            }, function (resp) {
                if (resp && resp.success) {
                    toast(resp.data.message || __('Saved'));
                    closeDetail();
                    loadSchedule(true);
                } else {
                    save.disabled = false;
                    toast(resp && resp.data && resp.data.message ? resp.data.message : __('Could not save'), 4000);
                }
            }).fail(function () { save.disabled = false; toast(__('Network error. Refresh before trying again.'), 4000); });
        });
    }

    /* Errors must be visible inside the open appointment sheet; the toast alone can sit behind it. */
    function sheetNotice(msg) {
        const body = $('ysp-sheet-body');
        if (!body) return;
        let n = body.querySelector('.ysp-sheet-notice');
        if (!n) {
            n = document.createElement('div');
            n.className = 'ysp-sheet-notice';
            n.setAttribute('role', 'alert');
            body.insertBefore(n, body.firstChild);
        }
        n.textContent = msg;
        if (n.scrollIntoView) n.scrollIntoView({ block: 'nearest' });
    }

    let cancelInFlight = false;
    function cancelBooking(bookingId) {
        if (cancelInFlight) return;
        if (!state.permissions.cancel_booking) {
            const denied = __('You do not have permission to cancel this appointment.');
            toast(denied, 4000); sheetNotice(denied);
            return;
        }
        if (!window.confirm(__('Cancel this appointment? If this is a group appointment, related guest appointments will be cancelled too.'))) return;
        const btn = $('ysp-sheet-body').querySelector('[data-cancel-booking]');
        const label = btn ? btn.querySelector('strong') : null;
        const labelText = label ? label.textContent : '';
        cancelInFlight = true;
        if (btn) btn.disabled = true;
        if (label) label.textContent = __('Cancelling…');
        const fail = function (msg) { toast(msg, 6000); sheetNotice(msg); };
        jQuery.post(yspData.ajaxUrl, {
            action: 'yatoon_staff_cancel_booking',
            nonce: yspData.nonce,
            staff_id: state.staffId,
            portal_token: state.portalToken,
            booking_id: bookingId,
        }).done(function(resp) {
            if (resp && resp.success) {
                toast((resp.data && resp.data.message) || __('Cancelled'));
                closeDetail();
                loadSchedule(true);
                return;
            }
            fail(resp && resp.data && resp.data.message ? resp.data.message : __('Could not cancel'));
            if (resp && resp.data && (resp.data.partial || resp.data.refresh_required)) {
                closeDetail();
                loadSchedule(true);
            }
        }).fail(function (xhr) {
            fail(xhr && (xhr.status === 403 || xhr.status === 401)
                ? __('Your session expired. Reload the app and sign in again.')
                : __('Network error. Refresh before trying again.') + (xhr && xhr.status ? ' (HTTP ' + xhr.status + ')' : ''));
        }).always(function () {
            cancelInFlight = false;
            if (btn) btn.disabled = false;
            if (label && labelText) label.textContent = labelText;
        });
    }
    /* Update status */
    const statusUpdates = new Set();
    function updateStatus(bookingIds, newStatus) {
        const ids = Array.isArray(bookingIds) ? bookingIds : [bookingIds];
        if (ids.some(id => statusUpdates.has(String(id)))) return;
        ids.forEach(id => statusUpdates.add(String(id)));
        const btns = $('ysp-sheet-body').querySelectorAll('[data-action]');
        btns.forEach(b => b.disabled = true);

        let remaining = ids.length;
        let anyFailed = false;

        ids.forEach(bookingId => {
            const current = Object.values(state.schedule).flat().find(b => String(b.id) === String(bookingId));
            jQuery.post(yspData.ajaxUrl, {
                action:     'yatoon_staff_update_booking_status',
                nonce:      yspData.nonce,
                staff_id:   state.staffId,
                portal_token: state.portalToken,
                booking_id: bookingId,
                status:     newStatus,
                expected_status: current ? current.status : '',
            }, function (resp) {
                statusUpdates.delete(String(bookingId));
                remaining -= 1;
                if (resp.success) {
                    Object.keys(state.schedule).forEach(date => {
                        state.schedule[date].forEach(b => {
                            if (String(b.id) === String(bookingId)) b.status = newStatus;
                        });
                    });
                } else {
                    anyFailed = true;
                }
                if (remaining === 0) {
                    if (anyFailed) {
                        toast(__('Some services could not be updated.'));
                        btns.forEach(b => b.disabled = false);
                        loadSchedule(true);
                    } else {
                        const shouldOpenFeeSheet = newStatus === 'no_show' && openNoShowFeeSheet(state.activeBooking || null);
                        if (!shouldOpenFeeSheet) {
                            toast(__('Status updated'));
                            closeDetail();
                        }
                    }
                    if (state.currentView === 'today') {
                        renderToday();
                    } else {
                        renderSchedule();
                    }
                }
            }).fail(function () {
                statusUpdates.delete(String(bookingId));
                remaining -= 1;
                anyFailed = true;
                if (remaining === 0) {
                    toast(__('Network error'));
                    btns.forEach(b => b.disabled = false);
                    loadSchedule(true);
                }
            });
        });
    }

    /* 4.11.0: an installed (home screen) app keeps its old page when it is reopened.
       Ask the site which build is live and reload when it is newer. */
    function watchForNewVersion() {
        if (!yspData.build || !window.fetch) { return; }
        let busy = false;
        let last = 0;
        let bannerShown = false;
        function sheetOpen() {
            return !!document.querySelector('#ysp-detail-overlay.open, #ysp-editor-overlay.open');
        }
        function reloadFresh() {
            const jobs = [];
            try {
                if (window.caches) {
                    jobs.push(caches.keys().then(keys => Promise.all(
                        keys.filter(k => k.indexOf('yatoon-') === 0).map(k => caches.delete(k))
                    )));
                }
                if (navigator.serviceWorker && navigator.serviceWorker.getRegistration) {
                    jobs.push(navigator.serviceWorker.getRegistration().then(r => r && r.update()).catch(() => {}));
                }
            } catch (e) {}
            Promise.all(jobs).catch(() => {}).then(() => window.location.reload());
        }
        function showBanner(newBuild) {
            if (bannerShown) { return; }
            bannerShown = true;
            const bar = document.createElement('button');
            bar.type = 'button';
            bar.className = 'ysp-update-bar';
            bar.textContent = __('A new version is ready. Tap to update.');
            bar.addEventListener('click', () => { markReloaded(newBuild); reloadFresh(); });
            document.body.appendChild(bar);
        }
        function markReloaded(b) { try { sessionStorage.setItem('ysp_reloaded_for', b); } catch (e) {} }
        function alreadyTried(b) { try { return sessionStorage.getItem('ysp_reloaded_for') === b; } catch (e) { return false; } }
        function check(force) {
            if (busy || document.visibilityState === 'hidden') { return; }
            if (!force && Date.now() - last < 60000) { return; }
            busy = true; last = Date.now();
            try {
                if (navigator.serviceWorker && navigator.serviceWorker.getRegistration) {
                    navigator.serviceWorker.getRegistration().then(r => r && r.update()).catch(() => {});
                }
            } catch (e) {}
            fetch(yspData.ajaxUrl + '?action=yatoon_staff_build&_=' + Date.now(), { cache: 'no-store', credentials: 'same-origin' })
                .then(r => r.json())
                .then(j => {
                    const b = j && j.data && j.data.build;
                    if (!b || b === yspData.build || alreadyTried(b)) { return; }
                    if (sheetOpen()) { showBanner(b); return; }
                    markReloaded(b);
                    reloadFresh();
                })
                .catch(() => {})
                .then(() => { busy = false; });
        }
        document.addEventListener('visibilitychange', () => { if (document.visibilityState === 'visible') { check(false); } });
        window.addEventListener('pageshow', () => check(false));
        window.addEventListener('focus', () => check(false));
        window.addEventListener('online', () => check(true));
        setInterval(() => check(false), 5 * 60 * 1000);
        setTimeout(() => check(true), 3000);
    }

    /* Service Worker */
    function registerSW() {
        if ('serviceWorker' in navigator) {
            navigator.serviceWorker.getRegistrations().then(registrations => {
                registrations.forEach(registration => {
                    const worker = registration.active || registration.waiting || registration.installing;
                    if (registration.scope === window.location.origin + '/' && worker && worker.scriptURL.includes('yatoon-')) {
                        registration.unregister();
                    }
                });
            }).finally(() => {
                navigator.serviceWorker.register(yspData.swUrl, { scope: yspData.swScope || window.location.pathname })
                    .catch(() => {}); // silent fail, SW is optional
            });
        }
    }

    /* Utils */
    function escapeHTML(str) {
        return String(str || '').replace(/[&<>"']/g, m => ({
            '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;',
        })[m]);
    }

    function safeClassToken(value, fallback) {
        const token = String(value == null ? '' : value).toLowerCase().replace(/[^a-z0-9_-]/g, '');
        return token || fallback;
    }

    /* Init */
    function init() {
        try {
            const savedMode = localStorage.getItem('ysp_calendar_mode');
            if (['day', 'week', 'list', 'month'].includes(savedMode)) {
                state.calendarMode = savedMode;
                state.hasSavedCalendarMode = true;
            }
        } catch (e) {}
        updateCalendarControls();
        // Numpad
        document.querySelectorAll('.ysp-numpad-btn[data-digit]').forEach(btn => {
            btn.addEventListener('click', () => handleDigit(btn.dataset.digit));
        });
        $('ysp-backspace').addEventListener('click', handleBackspace);

        // Logout
        $('ysp-logout-btn').addEventListener('click', logout);

        // Refresh
        $('ysp-refresh-btn').addEventListener('click', () => {
            refreshCurrentView();
            toast(__('Refreshing...'), 1000);
        });
        if ($('ysp-add-booking-btn')) {
            $('ysp-add-booking-btn').addEventListener('click', () => openBookingEditor(null));
        }
        document.querySelectorAll('.ysp-bottom-nav-btn[data-view]').forEach(btn => {
            btn.addEventListener('click', () => switchPortalView(btn.dataset.view));
        });
        if ($('ysp-bottom-more-btn')) {
            $('ysp-bottom-more-btn').addEventListener('click', renderMoreMenu);
        }
        document.querySelectorAll('[data-calendar-mode]').forEach(btn => {
            btn.addEventListener('click', () => setCalendarMode(btn.dataset.calendarMode));
        });
        if ($('ysp-calendar-options-btn')) {
            $('ysp-calendar-options-btn').addEventListener('click', renderCalendarSettings);
        }
        if ($('ysp-bottom-refresh-btn')) {
            $('ysp-bottom-refresh-btn').addEventListener('click', () => {
                refreshCurrentView();
                toast(__('Refreshing...'), 1000);
            });
        }
        if ($('ysp-bottom-logout-btn')) {
            $('ysp-bottom-logout-btn').addEventListener('click', logout);
        }

        // Overlay close (tap backdrop)
        $('ysp-detail-overlay').addEventListener('click', function (e) {
            if (e.target === this) closeDetail();
        });
        $('ysp-editor-overlay').addEventListener('click', function (e) {
            if (e.target === this) closeEditor();
        });
        document.addEventListener('click', function(e) {
            const closeTarget = e.target.closest('[data-ysp-close]');
            if (!closeTarget) return;
            e.preventDefault();
            e.stopPropagation();
            if (closeTarget.dataset.yspClose === 'editor') {
                closeEditor();
            } else {
                closeDetail();
            }
        }, true);

        const handoffPending = initAlternativeLogin();

        // Session restore
        const savedId   = sessionStorage.getItem('ysp_staff_id');
        const savedName = sessionStorage.getItem('ysp_staff_name');
        const savedRole = sessionStorage.getItem('ysp_staff_role');
        const savedToken = sessionStorage.getItem('ysp_portal_token');
        if (savedId && savedName && !handoffPending) {
            state.staffId   = savedId;
            state.staffName = savedName;
            state.staffRole = savedRole || 'staff';
            state.portalToken = savedToken || '';
            try {
                state.permissions = Object.assign({}, state.permissions, JSON.parse(sessionStorage.getItem('ysp_permissions') || '{}'));
            } catch (e) {}
            updatePermissionUI();
            applyDefaultCalendarModeForRole();
            enterPortal();
        }

        // PWA install prompt (Android/Chrome via beforeinstallprompt, iOS via
        // manual Add to Home Screen instructions - see initInstallPrompt()).
        initInstallPrompt();
        watchForNewVersion();
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }

})();

})();
