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

/**
 * Context-aware translation, for msgids that are ambiguous on their own.
 *
 * "Sun" is the case that forced this: as a bare msgid several locales had
 * already translated it as the star, so the weekday row of the date picker
 * read "太阳 Mon Tue...". The PHP side and the .po/.mo/.json catalogues use
 * msgctxt "weekday abbreviation"; this is the browser half of that.
 *
 * 4.6.1 V4: this shim was missing entirely -- _x() was called seven times in
 * the month view and defined nowhere, so opening the month view threw
 * ReferenceError and the calendar never rendered. Same fallback contract as
 * __(): return the original English rather than take the booking form down.
 */
var _x = (function () {
    var d = 'yatoon-booking-system';
    if (typeof window !== 'undefined' && window.wp && window.wp.i18n && typeof window.wp.i18n._x === 'function') {
        return function (s, c) { return window.wp.i18n._x(s, c, d); };
    }
    return function (s) { return s; };
})();

(function($) {
    'use strict';
    // Yatoon booking frontend.

    /**
     * "Now", expressed in the SALON's timezone.
     *
     * FIX (4.4.3): the date picker used plain `new Date()`, i.e. the visitor's
     * clock, to decide which day is "today", which week to show, and what
     * "Today"/"Tomorrow" mean. The calendar being sold belongs to the salon,
     * so those must follow the WordPress timezone instead. With a UTC+8 salon
     * viewed from a UTC-4 browser the picker opened on the wrong day and the
     * customer's first impression was "This date has already passed."
     *
     * Returns a Date shifted so that its LOCAL getters (getFullYear,
     * getMonth, getDate, getHours...) report the salon's wall clock. The
     * picker only ever uses local getters and setDate arithmetic, so this is
     * a drop-in replacement for `new Date()`.
     *
     * getTimezoneOffset() is minutes BEHIND UTC (UTC-4 gives +240), while the
     * server sends minutes EAST of UTC (UTC+8 gives +480), hence the addition.
     *
     * Falls back to the visitor's clock when the offset was not supplied, so
     * an older cached config cannot break the picker.
     */
    function ysSiteNow() {
        // NOTE: wp_localize_script() casts every scalar to a STRING, so this
        // arrives as "480" rather than 480. An earlier revision tested
        // `typeof === 'number'` here, which silently failed that check and
        // fell back to the visitor's clock -- the exact bug this function
        // exists to fix. Coerce and range-check instead of type-checking.
        var raw = (typeof yatoonData !== 'undefined' && yatoonData) ? yatoonData.siteUtcOffsetMin : null;
        if (raw === null || raw === undefined || raw === '') return new Date();

        var off = Number(raw);
        // Real world offsets run from -12:00 to +14:00.
        if (!isFinite(off) || off < -840 || off > 840) return new Date();

        return new Date(Date.now() + (off + new Date().getTimezoneOffset()) * 60000);
    }
    window.ysSiteNow = ysSiteNow;

    /**
     * The salon's UTC offset in minutes east of UTC, or null when unknown.
     *
     * Used to stamp the persisted booking cart: cart entries carry absolute
     * ISO start_at values ("2026-08-10T16:00:00+08:00"). If the site timezone
     * changes while a cart is still in sessionStorage, replaying those values
     * submits the wrong instant and the server rejects it with a confusing
     * "that time slot is no longer available".
     */
    function ysSiteOffsetMin() {
        var raw = (typeof yatoonData !== 'undefined' && yatoonData) ? yatoonData.siteUtcOffsetMin : null;
        if (raw === null || raw === undefined || raw === '') return null;
        var off = Number(raw);
        if (!isFinite(off) || off < -840 || off > 840) return null;
        return off;
    }
    window.ysSiteOffsetMin = ysSiteOffsetMin;

    /**
     * Format money with the site's configured ISO currency and the visitor's
     * locale. Keep a readable fallback for older browsers or an invalid
     * currency code instead of assuming every salon charges US dollars.
     */
    function ysFormatMoney(amount) {
        const value = Number(amount) || 0;
        const currency = (typeof yatoonData !== 'undefined' && yatoonData && yatoonData.currency)
            ? String(yatoonData.currency).toUpperCase()
            : 'USD';
        try {
            // 4.6.2: dropped the hardcoded minimumFractionDigits/maximumFractionDigits: 2.
            // Forcing two decimals is only correct for the two-decimal currencies.
            // A JPY salon saw every price rendered as "¥1,234.00" and a KWD salon
            // lost its third decimal. Intl already knows the right number of minor
            // units per ISO code, so letting it decide is both shorter and correct.
            return new Intl.NumberFormat((window.yatoonData && yatoonData.customerLocale) || undefined, {
                style: 'currency',
                currency: currency
            }).format(value);
        } catch (e) {
            return currency + ' ' + value.toFixed(2);
        }
    }
    window.ysFormatMoney = ysFormatMoney;

    /**
     * 4.6.3: does this option / service carry a price that is not final?
     *
     * A salon prices nail art, custom design and similar work by the design
     * itself, so those options are stored with no amount and the option card
     * renders them as "Price varies". Everything downstream then added zero for
     * them and printed a hard total - a customer who picked a $45 fill-in plus
     * "Standard Nail Art (Price varies by design)" was shown "$45.00" on the
     * summary, at checkout and on the confirmation page, and had every reason
     * to believe $45 was the price.
     *
     * The test is deliberately the SAME one the option card uses (see
     * _renderServiceOptionsPayload): no positive amount, or the "price varies"
     * marker in the name. So anything the customer read as "Price varies" on
     * the card also makes the totals it feeds into a starting price. A
     * genuinely free add-on is caught by that rule too - it already showed
     * "Price varies" on its own card, so the two agree.
     */
    function ysPriceVaries(entry) {
        if (!entry) return false;
        if (entry.price_mode === 'fixed') return false;
        if (entry.price_mode === 'varies') return true;
        if (/price\s*varies/i.test(String(entry.name || ''))) return true;
        return !(Number(entry.price) > 0);
    }
    window.ysPriceVaries = ysPriceVaries;

    function ysSelectionPriceVaries(service, options) {
        const selected = options || [];
        return selected.some(ysPriceVaries)
            || (!selected.some(option => option && !option.is_addon) && ysPriceVaries(service));
    }

    /**
     * Format an amount that may be a STARTING price rather than the price.
     *
     * Marked amounts get a "+" suffix ("$45.00+"). It is short enough for a
     * mobile bar and a summary row, and the note that accompanies the totals
     * (see _variesNoteHtml) carries the explanation, so the "+" never has to be
     * self-explanatory. An amount of zero has nothing to start from, so it
     * falls back to the words - matching what the option card shows.
     */
    function ysMoneyFrom(amount, varies) {
        const value = Number(amount) || 0;
        if (value <= 0) return varies ? __('Price varies') : ysFormatMoney(0);
        return varies ? ysFormatMoney(value) + '+' : ysFormatMoney(value);
    }
    window.ysMoneyFrom = ysMoneyFrom;

    /**
     * What the customer will actually be charged up front, for a given total.
     *
     * 4.6.2: the booking form could only say "Deposit ready" on the service
     * cards. The real figure did not appear until the checkout step, and a cost
     * that only surfaces at the end is one of the most reliable ways to lose a
     * booking that was otherwise finished.
     *
     * Mirrors Yatoon_Stripe::calculate_deposit_cents(): the gateway minimum
     * is applied first, then capped at the order total so an inexpensive
     * booking can never display a deposit greater than its amount due.
     *
     * yatoonData.depositMinimum arrives in major units and is already resolved
     * for zero-decimal currencies, so there is no currency table here.
     *
     * @param {number} total Order total in major units.
     * @returns {number} Amount due now, or 0 when deposits are not in play.
     */
    function ysCalcDeposit(total) {
        if (typeof yatoonData === 'undefined' || !yatoonData || !(yatoonData.depositEnabled || yatoonData.paypalPaymentsEnabled)) return 0;
        const varies = ysVariesDeposit();
        const gross = Number(total);
        if (!isFinite(gross) || gross <= 0) return varies;
        if (yatoonData.nativePaymentMode === 'full') return gross + varies;
        const amount = Number(yatoonData.depositAmount);
        if (!isFinite(amount) || amount <= 0) return varies;

        let deposit = (yatoonData.depositType === 'percent') ? gross * (amount / 100) : amount;
        const floor = Number(yatoonData.depositMinimum);
        if (isFinite(floor) && floor > 0) deposit = Math.max(floor, deposit);
        return Math.min(deposit, gross) + varies;
    }

    /**
     * Deposit for "price varies" services in the appointment being booked
     * (YATOON_Service_Pricing::request_varies_deposit() charges the same).
     * Their price is agreed at the appointment, so only this deposit is due now.
     */
    function ysVariesDeposit() {
        const form = window._sbsFormInstance;
        const each = Number(yatoonData.variesDeposit);
        if (!form || !isFinite(each) || each <= 0) return 0;
        const pending = form.pendingServices || [];
        const count = pending.length
            ? pending.filter((s) => ysSelectionPriceVaries(s.service, s.options)).length
            : (form.selectedService && ysSelectionPriceVaries(form.selectedService, form.selectedOptions) ? 1 : 0);
        return each * count;
    }
    window.ysCalcDeposit = ysCalcDeposit;

    // -- Multi-location: inject yatoon_location_id into every AJAX POST -------
    // yatoonData.locationId is set by wp_localize_script when [yatoon_booking location="N"] is used.
    if ( typeof yatoonData !== 'undefined' && yatoonData.locationId ) {
        $.ajaxSetup({
            beforeSend: function(xhr, settings) {
                if ( settings.type === 'POST' && settings.data ) {
                    if ( typeof settings.data === 'string' ) {
                        settings.data += '&yatoon_location_id=' + encodeURIComponent(yatoonData.locationId);
                    } else if ( typeof settings.data === 'object' ) {
                        settings.data.yatoon_location_id = yatoonData.locationId;
                    }
                }
            }
        });
    }

    // -- US Phone number validation (hoisted to IIFE scope so class methods can access) --
    function validateBookingPhone(raw) {
        const mode = (window.yatoonData && yatoonData.phoneMode) || 'us_only';
        const value = String(raw || '').trim();
        if (!value) return '';
        if (!/^\+?[0-9\s().-]+$/.test(value)) return __('Please enter a valid phone number.');
        if (mode === 'us_only') return validateUSPhone(value);
        // Numbers without + or 00 are read as numbers of the business country (dial code added, trunk 0 dropped).
        const prof = (window.yatoonData && yatoonData.phoneProfile) || { dial: '1', trunk: false, min: 6, max: 15 };
        const compact = (value.startsWith('+') ? value.replace(/\(\s*0\s*\)/g, '') : value).replace(/[\s().-]/g, '');
        let digits = compact.replace(/\D/g, '');
        let number;
        if (compact.startsWith('+') || compact.startsWith('00')) {
            digits = compact.startsWith('+') ? digits : digits.slice(2);
            if (prof.trunk && digits.indexOf(prof.dial + '0') === 0) digits = prof.dial + digits.slice(prof.dial.length + 1);
            number = '+' + digits;
        } else if (prof.trunk && digits.charAt(0) === '0') {
            number = '+' + prof.dial + digits.slice(1);
        } else {
            const rest = digits.length - prof.dial.length;
            number = (digits.indexOf(prof.dial) === 0 && rest >= prof.min && rest <= prof.max) ? '+' + digits : '+' + prof.dial + digits;
        }
        if (!/^\+[1-9][0-9]{5,14}$/.test(number)) return __('Include the country code, starting with +, and 6 to 15 digits.');
        if (number.indexOf('+' + prof.dial) === 0) {
            const national = number.length - 1 - prof.dial.length;
            if (national < prof.min || national > prof.max) return __('Please enter a valid phone number.');
            if (prof.dial === '1' && !/^\+1[2-9][0-9]{2}[2-9][0-9]{6}$/.test(number)) return __('Please enter a valid phone number.');
        }
        return '';
    }

    function validateUSPhone(raw) {
        const digits = (raw || '').replace(/\D/g, '');
        if (String(raw || '').trim().startsWith('+') && !/^1[0-9]{10}$/.test(digits)) return __('Please enter a valid 10-digit US phone number.');
        const d = (digits.length === 11 && digits[0] === '1') ? digits.slice(1) : digits;
        if (d.length !== 10) return __('Please enter a 10-digit US phone number.');
        const area     = d.slice(0, 3);
        const exchange = d.slice(3, 6);
        if (area[0] === '0' || area[0] === '1')     return __('Invalid area code. US area codes cannot start with 0 or 1.');
        // 4.4.3: this used to say only "Invalid phone number format.", which
        // gives the customer no idea WHICH digits are wrong -- they can retype
        // the same number repeatedly and never find it. The rule is the North
        // American numbering plan: the three digits after the area code (the
        // central office code) cannot begin with 0 or 1. Say so.
        if (exchange[0] === '0' || exchange[0] === '1') {
            return __('The 3 digits after the area code cannot start with 0 or 1. Please check the number.');
        }
        if (new Set(d).size === 1) return __('Please enter a valid phone number.');
        const fake = ['1234567890','0123456789','9876543210','5555555555','1231231234'];
        if (fake.includes(d)) return __('Please enter a valid phone number.');
        return '';
    }

    /**
     * 4.6.2: generic inline field error, extracted from showPhoneError().
     *
     * Before this, phone was the ONLY step-5 field with an inline error, and its
     * markup/aria wiring lived inline in showPhoneError(). Name and email had
     * nothing at all -- a typo'd email only surfaced as a native validation
     * bubble after the customer pressed Confirm, which is the worst possible
     * moment to send them back up the form.
     *
     * The error node is created next to the input, given role="alert" so a
     * screen reader announces it the moment it appears, and pointed at from the
     * input via aria-describedby. aria-invalid mirrors the same state, so an
     * assistive technology reports the field as invalid rather than relying on
     * the red border alone.
     *
     * @param {string} inputId Field id, without '#'.
     * @param {string} msg     Error text, or '' to clear.
     */
    function showFieldError(inputId, msg) {
        const $input = $('#' + inputId);
        if (!$input.length) return;
        const errId = inputId + '-error';
        let $err = $('#' + errId);
        if (!$err.length) {
            // Keep the inline style: this node is created by JS and must stay
            // legible on a theme that stripped or never loaded the plugin CSS.
            $err = $('<p class="sbs-field-error" role="alert" aria-live="assertive" style="color:#dc2626;font-size:12px;margin-top:4px;"></p>')
                .attr('id', errId);
            $input.after($err);
        }
        $err.text(msg).toggle(!!msg);
        $input
            .css('border-color', msg ? '#dc2626' : '')
            .attr('aria-invalid', msg ? 'true' : 'false');
        const describedBy = String($input.attr('aria-describedby') || '').split(/\s+/).filter(id => id && id !== errId);
        if (msg) describedBy.push(errId);
        if (describedBy.length) $input.attr('aria-describedby', describedBy.join(' '));
        else $input.removeAttr('aria-describedby');
    }

    function showPhoneError(msg) {
        // 4.6.2: this built its own node with the id "sbs-phone-error";
        // showFieldError() derives "sbs-customer-phone-error" from the input id
        // instead. Nothing else in the plugin referenced the old id, and the
        // styling hook is now the shared .sbs-field-error class.
        showFieldError(document.getElementById('sbs-phone-display') ? 'sbs-phone-display' : 'sbs-customer-phone', msg);
    }

    /**
     * 4.6.2: name/email validators for step 5, mirroring validateUSPhone().
     *
     * Return '' when valid, or a translated message. Kept deliberately loose:
     * the goal is catching the typo the customer can see and fix ("gmail.con",
     * an empty surname), not rejecting exotic-but-legal addresses. Anything
     * stricter turns a conversion aid into a conversion blocker.
     */
    function validateCustomerName(raw) {
        const val = (raw || '').trim();
        if (val.length < 2) return __('Please enter your name.');
        return '';
    }

    /**
     * Corrected address when the domain is a well-known typo (gmail.con,
     * gmial.com ...), else ''. Keep in step with YATOON_Phone::email_typo_suggestion().
     */
    function ysEmailTypoSuggestion(val) {
        const at = val.lastIndexOf('@');
        if (at < 0) return '';
        const local = val.slice(0, at);
        const domain = val.slice(at + 1).toLowerCase();
        const tldTypos = {"con": "com", "cmo": "com", "ocm": "com", "comm": "com", "vom": "com", "xom": "com", "cim": "com", "coom": "com", "cpm": "com", "ney": "net", "nte": "net", "ogr": "org", "rog": "org"};
        const domainTypos = {"gmial.com": "gmail.com", "gmai.com": "gmail.com", "gmal.com": "gmail.com", "gamil.com": "gmail.com", "gnail.com": "gmail.com", "gmaill.com": "gmail.com", "gmail.co": "gmail.com", "gmail.cm": "gmail.com", "gmail.om": "gmail.com", "gmil.com": "gmail.com", "gmali.com": "gmail.com", "gmeil.com": "gmail.com", "hotmial.com": "hotmail.com", "hotmal.com": "hotmail.com", "hotmai.com": "hotmail.com", "hotmil.com": "hotmail.com", "hotnail.com": "hotmail.com", "hotmail.co": "hotmail.com", "hotmaill.com": "hotmail.com", "yaho.com": "yahoo.com", "yahooo.com": "yahoo.com", "yahho.com": "yahoo.com", "yahou.com": "yahoo.com", "yhoo.com": "yahoo.com", "yahoo.co": "yahoo.com", "yaoo.com": "yahoo.com", "outlok.com": "outlook.com", "outlool.com": "outlook.com", "outloook.com": "outlook.com", "outlook.co": "outlook.com", "outllok.com": "outlook.com", "iclod.com": "icloud.com", "icoud.com": "icloud.com", "icolud.com": "icloud.com", "icloud.co": "icloud.com", "iclould.com": "icloud.com"};
        if (Object.prototype.hasOwnProperty.call(domainTypos, domain)) return local + '@' + domainTypos[domain];
        const dot = domain.lastIndexOf('.');
        const tld = domain.slice(dot + 1);
        if (dot >= 0 && Object.prototype.hasOwnProperty.call(tldTypos, tld)) return local + '@' + domain.slice(0, dot + 1) + tldTypos[tld];
        return '';
    }

    function validateCustomerEmail(raw) {
        const val = (raw || '').trim();
        // One @, something either side, and a dotted TLD of 2+ chars. This is
        // the same shape the browser's type="email" check uses, minus the parts
        // that only matter to a mail server.
        if (!/^[^\s@]+@[^\s@]+\.[^\s@]{2,}$/.test(val)) {
            return __('Please enter a valid email address.');
        }
        const suggestion = ysEmailTypoSuggestion(val);
        if (suggestion) return __('This email looks misspelled. Did you mean %s?').replace('%s', suggestion);
        return '';
    }

    /**
     * 4.6.2: minimal focus trap for the plugin's JS-built modal overlays.
     *
     * The duplicate-service dialog already carried role="dialog"
     * aria-modal="true", which PROMISES a keyboard user that focus is contained
     * -- but nothing implemented it. Tab walked straight out of the dialog into
     * the page behind it, which is still fully interactive, and there was no
     * Escape handler, so a keyboard-only customer could end up operating the
     * service list underneath a dialog they could neither see past nor dismiss.
     *
     * Returns a release function; call it when the overlay is removed. Focus is
     * returned to whatever was focused before the overlay opened, so the
     * customer lands back on the card they tapped rather than at the top of the
     * document.
     *
     * @param {jQuery}   $overlay The overlay element.
     * @param {Function} onEscape Called when Escape is pressed (usually close).
     * @returns {Function}        Release/cleanup function.
     */
    function ysFocusTrap($overlay, onEscape) {
        if (!$overlay || !$overlay.length) return function () {};
        const opener = document.activeElement;
        const SELECTOR = 'a[href], button:not([disabled]), input:not([disabled]):not([type="hidden"]), select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"])';

        function focusable() {
            return $overlay.find(SELECTOR).filter(':visible');
        }

        const ns = 'keydown.ysFocusTrap';
        $(document).on(ns, function (e) {
            if (!$.contains(document, $overlay[0])) return;
            if (e.key === 'Escape' || e.key === 'Esc') {
                e.preventDefault();
                if (typeof onEscape === 'function') onEscape();
                return;
            }
            if (e.key !== 'Tab') return;
            const $items = focusable();
            if (!$items.length) {
                // Nothing tabbable inside: pin focus on the dialog rather than
                // letting Tab escape to the page behind it.
                e.preventDefault();
                return;
            }
            const first = $items.first()[0];
            const last  = $items.last()[0];
            const inside = $.contains($overlay[0], document.activeElement);
            if (e.shiftKey && (document.activeElement === first || !inside)) {
                e.preventDefault();
                last.focus();
            } else if (!e.shiftKey && (document.activeElement === last || !inside)) {
                e.preventDefault();
                first.focus();
            }
        });

        const $initial = focusable().first();
        if ($initial.length) {
            $initial.trigger('focus');
        } else {
            $overlay.attr('tabindex', '-1').trigger('focus');
        }

        return function releaseFocusTrap() {
            $(document).off(ns);
            if (opener && typeof opener.focus === 'function' && document.contains(opener)) {
                try { opener.focus(); } catch (e) {}
            }
        };
    }

    class SquareBookingForm {
	        constructor() {
            this._stateVersion = '4.6.3-option-groups';
	            this.currentStep = 1;
            this.selectedService = null;
            this.selectedCategory = null; // FIX: track parent category
            this.selectedOptions = [];
            this.selectedStaff = null;
            this.selectedDateTime = null;
            this.bookingConfirmed = false;
            this.designUploadAttachmentId = 0;
            this.designUploadToken = '';
            this.designUploadInProgress = false;
            this.designUploadImageUrl = '';
            this.designUploadFileName = '';
            
            // Cart: stores completed appointments (each with its own time)
            this.bookingCart = [];

            // pendingServices: multiple services+staff being built into ONE appointment
            // e.g. [{service, options, staff, guestLabel}, ...]
            // They all share the same start time chosen in step 4
            this.pendingServices = [];

            // Guest booking: label for the NEXT person being added (null = 'Me')
            this._nextGuestLabel = null;    // e.g. 'Me', 'Guest', 'Guest 2'
            this._guestCount     = 0;       // how many guests added so far
            this._staffCache     = {};      // service_id -> [{id,name,image_url}]

            // Track removed items to prevent re-adding them
            this._pendingAdd = false;
            this._optionsRequest = null;
            this._staffRequest = null;
            this._timesRequest = null;
            this._optionsSeq = 0;
            this._staffSeq = 0;
            this._timesSeq = 0;
            this._dateAvailability = {};

            // 4.6.2: availability-density state (calendar heat map).
            // Same sequence-number + abort pattern as the three lookups above,
            // so a slow response for last month cannot overwrite the density of
            // the month the customer is actually looking at.
            this._densityRequest = null;
            this._densitySeq = 0;
            this._densityKey = '';
            this._externalDensityRequests = [];
            this._externalDensitySeq = 0;

            // 4.6.2: debounce timer for loadAvailableTimes(). See the comment on
            // that method for which call sites debounce and which run at once.
            this._timesDebounceTimer = null;
            // Delayed refresh scheduled when entering Step 4. Keep a handle so
            // leaving the step before the 150ms render window cannot refresh
            // hidden/stale time-slot state.
            this._step4RefreshTimer = null;

            // 4.6.2: auto-advance bookkeeping for steps 2 and 3.
            // _autoAdvanceTimer is the pending "commit this choice" timer;
            // _autoAdvanceBlockedUntil is the back-navigation guard.
            this._autoAdvanceTimer = null;
            this._autoAdvanceBlockedUntil = 0;

            // 4.6.2: focus-trap release handle for the duplicate-service dialog.
            this._dupDialogRelease = null;
            this._textModalRelease = null;
            this._waitlistModalRelease = null;

            this.init();
        }

        // -- Scroll Helper ----------------------------------------------------
        _topObstructionHeight() {
            // Seasonal effects are fixed over the whole viewport, but they do
            // not cover controls. Counting them as headers cancels scrolling.
            const decorativeLayers = '.yatoon-effect-viewport-layer,.yatoon-snowfall-layer,.yatoon-bat-layer,.yatoon-pumpkin-layer,.yatoon-leaf-layer';
            let topBarH = 0;
            const adminBar = document.getElementById('wpadminbar');
            if (adminBar) {
                const rect = adminBar.getBoundingClientRect();
                if (rect.top <= 8 && rect.bottom > 0) topBarH = rect.bottom;
            }

            // Treat the configured offset as a minimum. A taller visible
            // mobile header must still be accounted for.
            const manualOffset = (yatoonData && yatoonData.headerOffset) ? parseInt(yatoonData.headerOffset, 10) : 0;
            if (manualOffset > 0) topBarH += window.innerWidth <= 768 ? Math.min(manualOffset, 90) : manualOffset;

            const considerHeader = (el, probe) => {
                if (!el || el === document.body || el === document.documentElement || el.closest(decorativeLayers)) return;
                const rect = el.getBoundingClientRect();
                const style = window.getComputedStyle(el);
                const identity = ((el.tagName || '') + ' ' + (el.id || '') + ' ' + (el.className || '')).toLowerCase();
                const headerLike = /header|masthead|navbar|site-nav/.test(identity);
                const anchored = style.position === 'fixed' || style.position === 'sticky';
                if (!anchored && !(probe && headerLike)) return;
                if (!headerLike && rect.height >= window.innerHeight * 0.8) return;
                if (rect.top <= topBarH + 12 && rect.bottom > 20 && rect.width >= window.innerWidth * 0.45) {
                    topBarH = Math.max(topBarH, rect.bottom);
                }
            };
            document.querySelectorAll('*').forEach(el => considerHeader(el, false));

            // Transformed theme headers may anchor a child while their visible
            // wrapper is positioned normally. Probe both sides of the admin bar.
            if (document.elementsFromPoint) {
                const probeX = Math.max(1, Math.floor(window.innerWidth / 2));
                [6, Math.min(window.innerHeight - 1, topBarH + 6)].forEach(y => {
                    document.elementsFromPoint(probeX, y).forEach(node => {
                        let el = node;
                        for (let depth = 0; el && depth < 6; depth++, el = el.parentElement) considerHeader(el, true);
                    });
                });
            }
            return Math.max(0, topBarH);
        }

        _scrollToTarget($target, gap) {
            if (!$target || !$target.length) return;
            const target = $target.get(0);

            // Step changes can render preloaded/AJAX content and update the
            // sidebar in the same tick. Coalesce every request into one final
            // scroll after layout, otherwise the page visibly moves up, down,
            // then up again while competing timers target different anchors.
            if (this._stepScrollFrame) window.cancelAnimationFrame(this._stepScrollFrame);
            this._stepScrollFrame = window.requestAnimationFrame(() => {
                this._stepScrollFrame = null;
                if (!target || !document.documentElement.contains(target)) return;
                const topBarH = this._topObstructionHeight();
                const scrollTo = Math.max(0, $(target).offset().top - topBarH - gap);
                if (Math.abs(window.scrollY - scrollTo) < 2) return;
                $('html, body').stop(true, true);
                window.scrollTo({ top: scrollTo, behavior: 'auto' });
            });
        }

        _scrollToFormTop() {
            const mobileExtraGap = window.innerWidth <= 768 ? 28 : 0;
            this._scrollToTarget($('.sbs-booking-container'), 12 + mobileExtraGap);
        }

        // Keep custom booking requirements discoverable on submit. Native
        // required-field validation does this for ordinary inputs, but the
        // policy/consent checks below are intentionally handled before the
        // AJAX request and therefore need the same small focus/scroll cue.
        _focusBookingValidation($field, $container) {
            if (!$field || !$field.length) return;
            const field = $field.get(0);
            try {
                if (field && typeof field.focus === 'function') field.focus({ preventScroll: true });
            } catch (e) {
                try { if (field && typeof field.focus === 'function') field.focus(); } catch (ignore) {}
            }
            this._scrollToTarget(($container && $container.length) ? $container : $field, 16);
        }

        // "Pick a time" was tapped before a time exists: close the cart sheet, bring the date or
        // time choices into view, outline them briefly and say what to do next.
        _promptForTime() {
            this._closeDrawer();
            const $slots = $('.sbs-step-4 .sbs-time-slots').first();
            const $open = $slots.find('.sbs-time-slot:not(.sbs-time-slot-unavail)');
            const hasTimes = $open.length > 0;
            const $target = hasTimes ? $slots : $('.sbs-step-4 .sbs-date-shortcuts').first().parent();
            $('.sbs-step-4 .sbs-time-prompt').removeClass('sbs-time-prompt');
            if ($target.length) {
                $target.addClass('sbs-time-prompt');
                clearTimeout(this._timePromptTimer);
                this._timePromptTimer = setTimeout(function() { $target.removeClass('sbs-time-prompt'); }, 2400);
            }
            this._showToast(hasTimes ? __('Choose a time to continue') : __('Choose a date, then a time'), 'info');
            const $focus = hasTimes ? $open.first() : $('.sbs-step-4 .sbs-date-shortcut').first();
            this._focusBookingValidation($focus, $target);
        }

        _scrollToStaffChoices() {
            // 4.11.0: the gender-preference choice sits just above the cards.
            // Land on it when it is shown, otherwise customers arrive below it,
            // never see it, and keep the default "No preference".
            const $preference = $('.sbs-step-3 .sbs-gender-preference').first();
            if ($preference.length) {
                const $heading = $('.sbs-step-3 > h2').first();
                this._scrollToTarget($heading.length ? $heading : $preference, 12);
                return;
            }
            const $target = $('.sbs-step-3 .sbs-staff-grid');
            if (!$target.length) {
                this._scrollToFormTop();
                return;
            }

            // Go directly to the final anchor. Scrolling to the form first and
            // the staff cards second caused the visible vertical bounce.
            this._scrollToTarget($target, 32);
        }

        _esc(value) {
            return String(value || '').replace(/[&<>"']/g, function(ch) {
                return {
                    '&': '&amp;',
                    '<': '&lt;',
                    '>': '&gt;',
                    '"': '&quot;',
                    "'": '&#039;'
                }[ch];
            });
        }

        // -- Session Persistence ----------------------------------------------
        _saveSession() {
            try {
	                const state = {
	                    version:          this._stateVersion,
	                    // 4.4.3: staleness guards -- see _restoreSession().
	                    tzOffset:         ysSiteOffsetMin(),
	                    savedAt:          Date.now(),
	                    currentStep:      this.currentStep,
                    selectedService:  this.selectedService,
                    selectedCategory: this.selectedCategory,
                    selectedOptions:  this.selectedOptions,
                    selectedStaff:    this.selectedStaff,
                    selectedDateTime: this.selectedDateTime,
                    bookingCart:      this.bookingCart,
                    bookingReference: this._bookingAttemptReference || '',
                    bookingFingerprint: this._bookingAttemptFingerprint || '',
                    bookingRecovery: this._bookingRecoveryState || null,
                    pendingServices:  this.pendingServices,
                    _nextGuestLabel:  this._nextGuestLabel,
                    _guestCount:      this._guestCount,
                    groupIntent:     !!window._sbsGroupIntent,
                };
                sessionStorage.setItem('yatoon_booking_state', JSON.stringify(state));
            } catch(e) {}
        }

        _restoreSession() {
            try {
                const raw = sessionStorage.getItem('yatoon_booking_state');
                if (!raw) return false;
	                const state = JSON.parse(raw);
	                if (!state || (!state.selectedService && !(state.pendingServices || []).length && !(state.bookingCart || []).length)) return false;
	                if (state.version !== this._stateVersion) {
	                    this._clearSession();
	                    return false;
	                }
	                // 4.4.3: the cart stores ABSOLUTE start_at strings carrying the
	                // site's UTC offset at the moment the slot was picked. Replaying
	                // them after the salon's timezone changed submits the wrong
	                // instant, and the only feedback the customer gets is a generic
	                // "that time slot is no longer available". Drop the cart instead.
	                const _curOff = ysSiteOffsetMin();
	                if (_curOff !== null && state.tzOffset !== _curOff) {
	                    this._clearSession();
	                    return false;
	                }
	                // Absolute times also rot with age: a tab left open overnight
	                // restores a cart whose slots are already in the past.
	                if (!state.savedAt || (Date.now() - state.savedAt) > 12 * 60 * 60 * 1000) {
	                    this._clearSession();
	                    return false;
	                }
                this.currentStep      = state.currentStep      || 1;
                this.selectedService  = state.selectedService  || null;
                this.selectedCategory = state.selectedCategory || null;
                this.selectedOptions  = state.selectedOptions  || [];
                this.selectedStaff    = state.selectedStaff    || null;
                this.selectedDateTime = state.selectedDateTime || null;
                this.bookingCart      = state.bookingCart      || [];
                this._bookingAttemptReference = state.bookingReference || '';
                this._bookingAttemptFingerprint = state.bookingFingerprint || '';
                this._bookingRecoveryState = state.bookingRecovery || null;
                this.pendingServices  = state.pendingServices  || [];
                this._nextGuestLabel  = state._nextGuestLabel  || null;
                this._guestCount      = state._guestCount      || 0;
                window._sbsGroupIntent = !!state.groupIntent;
                if (this.bookingCart.length && !this.selectedService && !this.pendingServices.length && this.currentStep < 5) {
                    this.currentStep = 5;
                }
                return true;
            } catch(e) { return false; }
        }

        _consumeRebookRequest() {
            try {
                const raw = window.yatoonWaitlistSelection ? JSON.stringify(window.yatoonWaitlistSelection) : sessionStorage.getItem('yatoon_rebook_request');
                window.yatoonWaitlistSelection = null;
                if (!raw) return false;
                sessionStorage.removeItem('yatoon_rebook_request');

                const request = JSON.parse(raw);
                const isFresh = request && request.createdAt && (Date.now() - request.createdAt) <= 10 * 60 * 1000;
                if (!isFresh || request.version !== 1 || !Array.isArray(request.services)) return false;

                const selections = request.services.filter(function (item) {
                    return item && item.service && parseInt(item.service.id, 10) > 0;
                }).map(function (item) {
                    return {
                        service: Object.assign({}, item.service),
                        options: Array.isArray(item.options) ? item.options.map(function (option) { return Object.assign({}, option); }) : [],
                        optionsComplete: item.optionsComplete !== false,
                        staff: item.staff ? Object.assign({}, item.staff) : null,
                        eligibleStaffIds: Array.isArray(item.eligibleStaffIds) ? item.eligibleStaffIds.slice() : [],
                        guestLabel: item.guestLabel || __('Me'),
                        groupAppointment: false,
                        design: null
                    };
                });
                if (!selections.length) return false;

                this._clearSession();
                this.selectedService = null;
                this.selectedCategory = null;
                this.selectedOptions = [];
                this.selectedStaff = null;
                this.selectedDateTime = null;
                this.bookingCart = [];
                this.pendingServices = [];
                this._nextGuestLabel = null;
                this._guestCount = 0;
                window._sbsGroupIntent = false;

                const needsOptionsIndex = selections.findIndex(function (item) { return !item.optionsComplete; });
                const needsStaffIndex = selections.findIndex(function (item) { return !item.staff; });
                if (needsOptionsIndex !== -1) {
                    const current = selections[needsOptionsIndex];
                    this.selectedService = current.service;
                    this.selectedCategory = current.service.category || null;
                    this.selectedOptions = current.options;
                    this.selectedStaff = null;
                    this.pendingServices = selections.filter(function (item, index) {
                        return index !== needsOptionsIndex && item.optionsComplete;
                    }).map(function (item) {
                        if (item.staff) return item;
                        item.staff = { id: 0, name: __('Any professional'), price_override: null };
                        return item;
                    });
                    this.currentStep = 2;
                } else if (needsStaffIndex === -1) {
                    this.pendingServices = selections;
                    this.currentStep = 4;
                } else {
                    const current = selections[needsStaffIndex];
                    this.selectedService = current.service;
                    this.selectedCategory = current.service.category || null;
                    this.selectedOptions = current.options;
                    this.selectedStaff = null;
                    this.pendingServices = selections.filter(function (item, index) {
                        return index !== needsStaffIndex;
                    }).map(function (item) {
                        if (item.staff) return item;
                        item.staff = { id: 0, name: __('Any professional'), price_override: null };
                        return item;
                    });
                    this.currentStep = 3;
                }

                this._saveSession();
                return true;
            } catch(e) {
                try { sessionStorage.removeItem('yatoon_rebook_request'); } catch(ignore) {}
                return false;
            }
        }

        _clearSession() {
            try { sessionStorage.removeItem('yatoon_booking_state'); } catch(e) {}
        }

        _abortLookupRequests() {
            // 4.6.2: a pending debounce timer is an in-flight lookup that has
            // not left the browser yet. Cancelling the XHRs but leaving the
            // timer armed would fire a request for state we just tore down.
            if (this._timesDebounceTimer) {
                clearTimeout(this._timesDebounceTimer);
                this._timesDebounceTimer = null;
            }
            if (this._step4RefreshTimer) {
                clearTimeout(this._step4RefreshTimer);
                this._step4RefreshTimer = null;
            }
            ['_optionsRequest', '_staffRequest', '_timesRequest', '_densityRequest'].forEach((key) => {
                const req = this[key];
                if (req && req.readyState !== 4 && typeof req.abort === 'function') {
                    try { req.abort(); } catch(e) {}
                }
                this[key] = null;
            });
            this._externalDensitySeq++;
            (this._externalDensityRequests || []).forEach((req) => {
                if (req && req.readyState !== 4 && typeof req.abort === 'function') {
                    try { req.abort(); } catch(e) {}
                }
            });
            this._externalDensityRequests = [];
        }

        /** Load an interaction chunk only when its feature is reached. */
        _loadFeatureChunk(name) {
            const chunks = (typeof yatoonData !== 'undefined' && yatoonData.featureChunks)
                ? yatoonData.featureChunks
                : {};
            const url = chunks[name] || '';
            if (!url) return Promise.reject(new Error(__('A booking component is unavailable. Please refresh and try again.')));
            window._yatoonFeatureChunkPromises = window._yatoonFeatureChunkPromises || {};
            if (window._yatoonFeatureChunkPromises[name]) return window._yatoonFeatureChunkPromises[name];

            window._yatoonFeatureChunkPromises[name] = new Promise(function(resolve, reject) {
                const script = document.createElement('script');
                script.src = url;
                script.async = true;
                script.dataset.yatoonFeatureChunk = name;
                script.onload = resolve;
                script.onerror = function() {
                    reject(new Error(__('A booking component could not be loaded. Check your connection and try again.')));
                };
                document.head.appendChild(script);
            }).catch(function(error) {
                delete window._yatoonFeatureChunkPromises[name];
                throw error;
            });
            return window._yatoonFeatureChunkPromises[name];
        }

        /** Load a page/step stylesheet without making it render-blocking. */
        _loadFeatureStyle(name) {
            const styles = (typeof yatoonData !== 'undefined' && yatoonData.featureStyles)
                ? yatoonData.featureStyles
                : {};
            const url = styles[name] || '';
            // SCRIPT_DEBUG already enqueues every readable component file.
            if (!url) return Promise.resolve();
            window._yatoonFeatureStylePromises = window._yatoonFeatureStylePromises || {};
            if (window._yatoonFeatureStylePromises[name]) return window._yatoonFeatureStylePromises[name];

            window._yatoonFeatureStylePromises[name] = new Promise(function(resolve, reject) {
                const existing = document.querySelector(`link[data-yatoon-feature-style="${name}"]`);
                if (existing && existing.dataset.loaded === '1') {
                    resolve();
                    return;
                }
                const link = existing || document.createElement('link');
                link.rel = 'stylesheet';
                link.href = url;
                link.dataset.yatoonFeatureStyle = name;
                link.onload = function() {
                    link.dataset.loaded = '1';
                    resolve();
                };
                link.onerror = function() {
                    reject(new Error(__('Booking styles could not be loaded. Check your connection and try again.')));
                };
                if (!existing) {
                    // Keep the dedicated final-override layer last in the
                    // cascade even though this chunk arrives later.
                    const finalStyle = document.getElementById('yatoon-booking-final-css');
                    if (finalStyle && finalStyle.parentNode) finalStyle.parentNode.insertBefore(link, finalStyle);
                    else document.head.appendChild(link);
                }
            }).catch(function(error) {
                delete window._yatoonFeatureStylePromises[name];
                throw error;
            });
            return window._yatoonFeatureStylePromises[name];
        }

        /** Lightweight provider check kept in the core; provider SDK logic is lazy. */
        _paymentProviderEnabled(provider) {
            if (typeof yatoonData === 'undefined') return false;
            if (provider === 'square') return !!yatoonData.squarePaymentsEnabled;
            if (provider === 'paypal') return !!yatoonData.paypalPaymentsEnabled;
            if (provider === 'stripe') return !!yatoonData.depositEnabled;
            return false;
        }

        _paymentsConfigured() {
            return this._paymentProviderEnabled('square')
                || this._paymentProviderEnabled('paypal')
                || this._paymentProviderEnabled('stripe');
        }
        // --------------------------------------------------------------------

        /**
         * 4.6.3: reconcile self.selectedOptions with what the option cards on
         * screen actually show.
         *
         * The Continue button on step 2 is driven entirely by
         * self.selectedOptions. Any navigation path that changes that array
         * without repainting the cards - or repaints the cards without telling
         * the array - leaves the customer looking at a selected option beside a
         * dead Continue button, with no way out: the main option is a radio, so
         * tapping an already-checked one fires no 'change' event and nothing
         * ever pushes it back into the array.
         *
         * This is deliberately ADDITIVE. Removing a selection is already handled
         * correctly by the 'change' handler; all this does is make sure that
         * anything ticked on screen is also known to the widget, so the step can
         * never trap the customer.
         *
         * @returns {boolean} true if something was recovered.
         */
        _syncOptionSelectionFromDom() {
            const $container = $('.sbs-options-container');
            // Only run against a fully rendered step - during loading the
            // container holds a spinner and has no groups to read.
            if (!$container.find('.sbs-option-group').length) return false;
            // ...and only when those cards belong to the service currently being
            // configured. Edit flows land on step 2 while the previous service's
            // cards are still on screen; adopting those would be worse than the
            // bug this guards against.
            const renderedServiceId = String($container.attr('data-service-id') || '');
            const activeServiceId = String((this.selectedService && this.selectedService.id) || '');
            if (!renderedServiceId || !activeServiceId || renderedServiceId !== activeServiceId) return false;

            const self = this;
            if (!Array.isArray(self.selectedOptions)) self.selectedOptions = [];
            let recovered = false;

            $container.find('.sbs-option-checkbox').each(function() {
                const $cb = $(this);
                const optId = parseInt($cb.val(), 10);
                if (!optId) return;
                const $item = $cb.closest('.sbs-option-item');
                if (!$cb.is(':checked')) return;
                $item.addClass('selected');
                if (self.selectedOptions.some(function(o) { return o.id === optId; })) return;
                self.selectedOptions.push(self._optionFromCard($item));
                recovered = true;
            });

            if (recovered) {
                $('#sbs-selected-options').val(JSON.stringify(self.selectedOptions.map(function(o) { return o.id; })));
                if (self.selectedOptions.some(function(o) { return !o.is_addon; })) {
                    self._clearMainOptionRequired();
                }
                self._saveSession();
                self._updateMobileCartBar();
            }
            return recovered;
        }

        _optionFromCard($item) {
            return {
                id: parseInt($item.find('.sbs-option-checkbox').val(), 10),
                // Keep the catalog name/price type even when the visible badge
                // replaces a parenthetical. Summaries must not lose "varies".
                name: $item.attr('data-option-name') || $item.find('.sbs-option-name').text(),
                price: parseFloat($item.data('absolute-price')),
                price_modifier: parseFloat($item.data('price')) || 0,
                duration: parseInt($item.data('duration')) || 0,
                group: $item.data('group') || '',
                option_group_id: $item.attr('data-option-group-id') || '',
                price_mode: $item.attr('data-price-mode') || 'auto',
                is_addon: $item.hasClass('sbs-option-addon'),
                linked_service_id: parseInt($item.data('linked-service-id')) || null,
                allowDesignUpload: parseInt($item.data('allow-design-upload')) === 1,
                square_id: ($item.data('square-id') || '').toString().trim()
            };
        }

        _optionSelectionIssue() {
            if (String(this._optionRulesServiceId || '') !== String((this.selectedService || {}).id || '')) {
                return { message: __('Please wait for the service options to load.') };
            }
            const selected = this.selectedOptions || [];
            for (const rule of (this._optionGroupRules || [])) {
                const count = selected.filter(o => rule.ids.includes(Number(o.id))).length;
                if (count < (rule.min || 0) || (rule.max > 0 && count > rule.max)) return { id: rule.id, message: __('Please review the selection limits for %s.').replace('%s', rule.label) };
                if (rule.required && !count) return { id: rule.id, message: __('Please select an option in') + ' ' + rule.label + '.' };
                if (rule.mode === 'single' && count > 1) return { id: rule.id, message: __('Please select only one option in') + ' ' + rule.label + '.' };
            }
            return null;
        }

        _validateOptionGroups() {
            const issue = this._optionSelectionIssue();
            $('.sbs-option-section').removeClass('sbs-option-group-invalid');
            $('.sbs-option-group-error').remove();
            if (!issue) return true;
            this._showToast(issue.message, 'error');
            const $group = $('.sbs-step-2 .sbs-option-group').filter(function() { return $(this).attr('data-option-group-id') === issue.id; }).closest('.sbs-option-section').first();
            if ($group.length) {
                this._setOptionGroupExpanded($group, true);
                const $error = $('<p class="sbs-option-group-error" role="alert"></p>').text(issue.message);
                $group.addClass('sbs-option-group-invalid');
                const $heading = $group.find('.sbs-option-section-head').first();
                if ($heading.length) $heading.after($error);
                else $group.prepend($error);
                $group.attr('tabindex', '-1');
                this._focusBookingValidation($group, $group);
            }
            return false;
        }

        _setOptionGroupExpanded($section, expanded) {
            const $toggle = $section.find('.sbs-option-group-toggle');
            if (!$toggle.length) return;
            $toggle.attr('aria-expanded', expanded ? 'true' : 'false');
            $section.find('.sbs-option-group-body').prop('hidden', !expanded);
            $section.toggleClass('is-collapsed', !expanded);
            const serviceId = String((this.selectedService || {}).id || '');
            const key = $section.find('.sbs-option-group').attr('data-option-group-id');
            this._optionExpansion = this._optionExpansion || {};
            this._optionExpansion[serviceId] = this._optionExpansion[serviceId] || {};
            this._optionExpansion[serviceId][key] = expanded;
        }

        _refreshOptionGroupSummaries() {
            $('.sbs-option-section').each(function() {
                const $section = $(this);
                const names = $section.find('.sbs-option-checkbox:checked').map(function() { return $(this).closest('.sbs-option-item').find('.sbs-option-name').text(); }).get();
                $section.find('.sbs-option-group-selected').text(names.length ? names.join(', ') : __('View options'));
                $section.toggleClass('has-selection', names.length > 0);
                $section.find('.sbs-clear-option-group').prop('disabled', !names.length).prop('hidden', !names.length);
            });
        }

        _updateOptionActionSummary() {
            this._refreshOptionGroupSummaries();
            const $step = $('.sbs-step-2');
            const $summary = $step.find('.sbs-option-action-summary');
            const $next = $step.find('.sbs-btn-next');
            if (!$summary.length || !$next.length) return;

            const selected = this.selectedOptions || [];
            const mainSelected = selected.filter(o => !o.is_addon);
            const addonSelected = selected.filter(o => o.is_addon);
            const requiresMain = !!this._optionHasMainGroup;
            const issue = this._optionSelectionIssue();
            const canContinue = !issue;
            const price = this._optionsPrice(this.selectedService, selected);
            const duration = this._serviceDuration({ service: this.selectedService, options: selected, staff: this.selectedStaff });
            const addonText = addonSelected.length
                ? ` + ${addonSelected.length} add-on${addonSelected.length > 1 ? 's' : ''}`
                : '';
            const title = canContinue
                ? `${mainSelected.length ? mainSelected[0].name : ((this.selectedService || {}).name || __('Service'))}${addonText}`
                : issue.message;
            const meta = canContinue
                ? `${duration || 0} min - ${ysMoneyFrom(price, this._priceVaries(this.selectedService, selected))}`
                : __('Complete the required choices to continue.');

            $summary.html(`
                <div class="sbs-option-action-title">${this._esc(title)}</div>
                <div class="sbs-option-action-meta">${this._esc(meta)}</div>
            `).toggleClass('is-ready', canContinue);
            $next
                .prop('disabled', false)
                .attr('aria-disabled', canContinue ? 'false' : 'true')
                .toggleClass('is-disabled', !canContinue);
        }

        // -- 4.6.2: single-choice auto-advance (step 2 only since 4.6.3) ----------
        //
        // Step 2 (Options) ended with its own Continue button even when the step
        // offered exactly one decision to make. The customer tapped their
        // choice, saw it highlight, and then had to tap Continue to confirm a
        // decision they had already communicated - two taps for one intent, on
        // the narrowest part of the funnel.
        //
        // Auto-advance removes the second tap for the single-choice case only.
        // Multi-select stays on Continue: with add-ons the customer may want
        // several, so advancing on the first tick would be actively wrong.
        //
        // 4.6.3 removed step 3 (Staff) from this treatment. A photo grid of
        // people is easy to mis-tap, and there the cost of a wrong tap is not a
        // wrong highlight but being carried into the next step before you can
        // see what you hit. Staff is confirmed with Continue again.
        //
        // THE RISK THIS GUARDS AGAINST: the classic failure of this pattern is
        // "user presses Back, lands on step 3 where a staff member is still
        // selected, and is instantly bounced forward to step 4 again" - Back
        // becomes impossible to use. Two independent defences:
        //
        //   1. Auto-advance is scheduled ONLY from the user's own click/change
        //      event handlers, never from _selectStaffCard() or the option
        //      restore loop. Coming back re-selects the previous choice
        //      programmatically through exactly those functions, which no
        //      longer schedule anything, so nothing fires.
        //   2. goToStep() calls _blockAutoAdvance() whenever the new step is
        //      LOWER than the current one, which cancels any pending timer and
        //      refuses new ones for a short window. That covers the Back button,
        //      browser Back, the progress bar, the summary "Edit" links, the
        //      accordion, and any backwards path added later, because they all
        //      funnel through goToStep().

        _blockAutoAdvance() {
            if (this._autoAdvanceTimer) {
                clearTimeout(this._autoAdvanceTimer);
                this._autoAdvanceTimer = null;
            }
            // Long enough to outlive the re-selection that happens while a step
            // re-renders after Back, short enough that a customer who lands on
            // step 3 and immediately taps a different person still gets the
            // fast path.
            this._autoAdvanceBlockedUntil = Date.now() + 900;
        }

        /**
         * Schedule an auto-advance out of `step`.
         *
         * The delay is the point, not an implementation detail: advancing on the
         * same tick as the tap makes the selected state flash by before the
         * customer can register that their choice landed, which reads as the
         * form jumping on its own. ~260ms is long enough to see the selection
         * confirmed and short enough not to feel like waiting.
         *
         * @param {number}   step Step this advance belongs to.
         * @param {Function} run  What to do when it fires.
         */
        _scheduleAutoAdvance(step, run) {
            const self = this;
            if (self._autoAdvanceTimer) {
                clearTimeout(self._autoAdvanceTimer);
                self._autoAdvanceTimer = null;
            }
            if (Date.now() < self._autoAdvanceBlockedUntil) return;
            if (self.currentStep !== step) return;
            self._autoAdvanceTimer = setTimeout(function() {
                self._autoAdvanceTimer = null;
                // Re-check on fire: during the delay the customer may have hit
                // Back, tapped a different card, or navigated away entirely.
                if (Date.now() < self._autoAdvanceBlockedUntil) return;
                if (self.currentStep !== step) return;
                run();
            }, 260);
        }

        /**
         * Is step 2 a single-choice step (one required pick, nothing optional)?
         *
         * Only then is auto-advance right. Anything else - an add-on group the
         * customer can multi-select, several groups to work through, or a design
         * photo they may want to attach - needs Continue, because leaving the
         * step is not implied by the tap that just happened.
         */
        _isSingleChoiceOptionStep() {
            const $groups = $('.sbs-options-container .sbs-option-group');
            if ($groups.length !== 1) return false;
            if (String($groups.first().attr('data-multi')) === '1') return false;
            if (String($groups.first().attr('data-required')) !== '1') return false;
            // A reference-photo upload lives on this step; advancing past it
            // would silently drop a feature the customer was about to use.
            if (this.selectedService && this.selectedService.allowDesignUpload) return false;
            if ((this.selectedOptions || []).some(function(o) { return !!o.allowDesignUpload; })) return false;
            return true;
        }

        _ensureOptionActionSummary() {
            const $nav = $('.sbs-step-2 .sbs-navigation-buttons');
            if (!$nav.length) return;
            if (!$nav.find('.sbs-option-action-summary').length) {
                $nav.prepend('<div class="sbs-option-action-summary" aria-live="polite"></div>');
            }
            this._updateOptionActionSummary();
        }

        _filterServiceCatalog() {
            const normalize = value => String(value || '').normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLocaleLowerCase();
            const query = normalize($('#sbs-service-search').val()).trim();
            const terms = query.split(/\s+/).filter(Boolean);
            const $items = $('.sbs-services-list .sbs-service-item');
            const $headings = $('.sbs-services-list .sbs-category-title');
            let category = '';
            $('.sbs-services-list').children().each(function() {
                const $item = $(this);
                if ($item.hasClass('sbs-category-title')) category = $item.text();
                if (!$item.hasClass('sbs-service-item')) return;
                const haystack = normalize([$item.attr('data-service-name'), $item.attr('data-service-desc'), $item.attr('data-category'), category].join(' '));
                $item.toggleClass('sbs-search-hidden', !terms.every(term => haystack.includes(term)));
            });
            $headings.each(function() {
                const visible = $(this).nextUntil('.sbs-category-title', '.sbs-service-item').not('.sbs-search-hidden').length;
                $(this).toggleClass('sbs-search-hidden', query.length > 0 && visible === 0);
            });
            const count = $items.not('.sbs-search-hidden').length;
            $('#sbs-service-search-clear').toggle(query.length > 0);
            $('#sbs-service-search-empty').toggle(query.length > 0 && count === 0);
            let $status = $('#sbs-service-search-status');
            if (!$status.length && $('#sbs-service-search').length) {
                $status = $('<p id="sbs-service-search-status" class="sbs-service-search-status" role="status" aria-live="polite" aria-atomic="true"></p>');
                $('.sbs-service-search-wrap').first().after($status);
            }
            const message = query ? __('Services found: %s').replace('%s', count) : '';
            // Avoid repeated live announcements when the same result count remains.
            if ($status.text() !== message) $status.text(message);
            $status.toggleClass('is-empty', count === 0).prop('hidden', !query);
        }

        _stepCopy(step) {
            const map = {
                1: { title: __('Choose service'), hint: __('Pick a service, then customize it if options are available.') },
                2: { title: __('Customize service'), hint: __('Select the option that fits your visit.') },
                3: { title: this._staffSelectHeading('Choose'), hint: __('Choose any available %s for the most availability, or select your preferred person.').replace('%s', this._staffTitle('plural')) },
                4: { title: __('Choose time'), hint: __('Pick a date and available time.') },
                5: { title: __('Review your booking'), hint: __('Check your appointment and enter your details.') }
            };
            return map[step] || map[1];
        }

        _publicStepMeta(step) {
            // Review is the final step; completion follows successful booking submission.
            const progressByStep = { 1: 0, 2: 20, 3: 40, 4: 60, 5: 80 };
            return { current: step, total: 5, progress: progressByStep[step] ?? 0 };
        }

        _formatSelectedDateTime() {
            if (!this.selectedDateTime || !this.selectedDateTime.date) return '';
            const parts = String(this.selectedDateTime.date).split('-');
            const dt = new Date(parts[0], (parseInt(parts[1], 10) || 1) - 1, parts[2]);
            const dateLabel = dt.toLocaleDateString((window.yatoonData && yatoonData.customerLocale) || undefined, { weekday: 'short', month: 'short', day: 'numeric' });
            return dateLabel + (this.selectedDateTime.display ? ' ' + __('at') + ' ' + this.selectedDateTime.display : '');
        }

        _stepAccordionData() {
            const bookingConfirmed = !!this.bookingConfirmed || $('.sbs-step-success:visible').length > 0;
            const hasService = !!this.selectedService || this.pendingServices.length > 0 || this.bookingCart.length > 0;
            const hasOptions = (this.selectedOptions || []).length > 0 || this.pendingServices.some(s => (s.options || []).length > 0);
            const hasStaff = !!this.selectedStaff || this.pendingServices.some(s => !!s.staff) || this.bookingCart.length > 0;
            const hasTime = !!this.selectedDateTime || this.bookingCart.length > 0;
            const serviceName = this.selectedService
                ? this.selectedService.name
                : (this.pendingServices[0] && this.pendingServices[0].service ? this.pendingServices[0].service.name : '');
            const serviceCount = this.bookingCart.length
                ? this.bookingCart.reduce((count, item) => count + ((item.services && item.services.length) ? item.services.length : 1), 0)
                : (this.pendingServices.length || (this.selectedService ? 1 : 0));
            const optionLabel = hasOptions
                ? (this.selectedOptions || []).filter(o => String(o.name || '').trim().toLowerCase() !== 'regular').map(o => o.name).join(', ') || serviceName || __('Options selected')
                : __('No options selected yet');
            const staffLabel = this.selectedStaff
                ? this.getFirstName(this.selectedStaff.name)
                : (hasStaff ? __('%s selected').replace('%s', this._staffTitleCase()) : this._staffSelectHeading('Choose'));
            const timeLabel = this._formatSelectedDateTime() || (hasTime ? __('Time selected') : __('Choose a time'));

            return [
                {
                    key: 'service',
                    number: 1,
                    title: __('Service'),
                    target: this.currentStep <= 1 ? this.currentStep : 1,
                    isActive: this.currentStep === 1,
                    isDone: hasService && this.currentStep > 1,
                    isLocked: false,
                    summary: hasService
                        ? (serviceCount > 1 ? __('%s services').replace('%s', serviceCount) : serviceName || __('Service selected'))
                        : __('Pick a service to begin')
                },
                {
                    key: 'customize',
                    number: 2,
                    title: __('Options'),
                    target: 2,
                    isActive: this.currentStep === 2,
                    isDone: hasService && this.currentStep > 2,
                    isLocked: !hasService,
                    summary: hasOptions ? optionLabel : (this.currentStep > 2 ? __('No options selected') : __('Choose add-ons or options'))
                },
                {
                    key: 'staff',
                    number: 3,
                    title: this._staffTitleCase(),
                    target: 3,
                    isActive: this.currentStep === 3,
                    isDone: hasStaff && this.currentStep > 3,
                    isLocked: !hasService,
                    summary: hasStaff ? staffLabel : __('Choose any available %s or your preferred person').replace('%s', this._staffTitle('plural'))
                },
                {
                    key: 'time',
                    number: 4,
                    title: __('Date & Time'),
                    target: 4,
                    isActive: this.currentStep === 4,
                    isDone: hasTime && this.currentStep > 4,
                    isLocked: !hasService || (!hasStaff && this.currentStep < 4),
                    summary: timeLabel
                },
                {
                    key: 'details',
                    number: 5,
                    title: __('Confirm'),
                    target: 5,
                    isActive: this.currentStep === 5 && !bookingConfirmed,
                    isDone: bookingConfirmed,
                    isLocked: !hasTime && this.currentStep < 5,
                    summary: bookingConfirmed ? __('Booking confirmed') : (hasTime || this.currentStep === 5 ? __('Review details and confirm') : __('Available after choosing a time'))
                }
            ];
        }

        _updateStepAccordion() {
            const $wrap = $('#sbs-step-accordion');
            if (!$wrap.length) return;
            const rows = this._stepAccordionData().map(step => {
                const classes = [
                    'sbs-step-accordion-item',
                    step.isActive ? 'is-active' : '',
                    step.isDone ? 'is-done' : '',
                    step.isLocked ? 'is-locked' : 'is-clickable'
                ].filter(Boolean).join(' ');
                const status = step.isLocked ? __('Locked') : (step.isDone ? __('Complete') : (step.isActive ? __('Current') : __('Continue')));
                return `
                    <button type="button" class="${classes}" data-step-target="${step.target}" ${step.isActive ? 'aria-current="step"' : ''} ${step.isLocked ? 'disabled aria-disabled="true"' : 'aria-disabled="false"'}>
                        <span class="sbs-step-accordion-num">${step.isDone ? '&#10003;' : step.number}</span>
                        <span class="sbs-step-accordion-copy">
                            <span class="sbs-step-accordion-title">${this._esc(step.title)}</span>
                            <span class="sbs-step-accordion-summary">${this._esc(step.summary)}</span>
                        </span>
                        <span class="sbs-step-accordion-status">${this._esc(status)}</span>
                    </button>`;
            }).join('');
            $wrap.html(rows);
            if (!!this.bookingConfirmed || $('.sbs-step-success:visible').length > 0) {
                this._markBookingFlowComplete();
            }
        }

        _markBookingFlowComplete() {
            this.bookingConfirmed = true;
            $('.sbs-booking-container').addClass('sbs-booking-confirmed');
            $('.sbs-step-success').attr('aria-hidden', 'false');

            const $mobileHeader = $('#sbs-mobile-flow-header');
            if ($mobileHeader.length) {
                $mobileHeader.html(`
                    <div>
                        <span class="sbs-mobile-flow-step">${__('Complete')}</span>
                        <strong>${__('Booking confirmed')}</strong>
                        <p>${__('Your appointment details are below.')}</p>
                    </div>
                    <span class="sbs-mobile-flow-count">${__('Booked')}</span>
                    <span class="sbs-mobile-flow-progress" aria-hidden="true"><i style="width:100%"></i></span>
                `).addClass('is-complete');
            }

            const $details = $('#sbs-step-accordion .sbs-step-accordion-item[data-step-target="5"]');
            if ($details.length) {
                $details
                    .removeClass('is-active is-locked')
                    .removeAttr('aria-current')
                    .addClass('is-done is-clickable')
                    .attr('aria-disabled', 'false')
                    .prop('disabled', false);
                $details.find('.sbs-step-accordion-num').text('✓');
                $details.find('.sbs-step-accordion-summary').text(__('Booking confirmed'));
                $details.find('.sbs-step-accordion-status').text(__('Complete'));
            }

            $('.sbs-prog-step').each(function() {
                $(this)
                    .removeClass('active')
                    .addClass('completed clickable')
                    .removeAttr('aria-current')
                    .prop('disabled', false);
            });
            $('.sbs-prog-line').addClass('done');
        }

        _goToAccordionStep(target) {
            target = parseInt(target, 10);
            if (!target || target === this.currentStep) return;
            if (target < this.currentStep) {
                if (target <= 2) {
                    this.selectedDateTime = null;
                    $('#sbs-selected-start-at').val('');
                    $('.sbs-time-slot').removeClass('selected').attr('aria-pressed', 'false');
                }
                if (target <= 3 && this.currentStep > 3) {
                    this.selectedDateTime = null;
                    $('#sbs-selected-start-at').val('');
                }
            }
            // Staff/options loaders scroll once after their final content is
            // rendered. Do not move to a temporary anchor first.
            this.goToStep(target, target !== 2 && target !== 3);
            if (target === 2) this.loadServiceOptions();
            if (target === 3) this.loadAvailableStaff();
            if (target === 4) {
                const selDate = $('.sbs-day-button.selected').data('date');
                if (selDate) this.loadAvailableTimes(selDate);
            }
        }

        _updateMobileFlowHeader() {
            let $header = $('#sbs-mobile-flow-header');
            if (!$header.length) {
                $header = $('<div id="sbs-mobile-flow-header" class="sbs-mobile-flow-header" aria-live="polite"></div>');
                const $title = $('#sbs-main-title');
                if ($title.length) {
                    $title.after($header);
                } else {
                    $('.sbs-booking-main, .sbs-booking-form').first().prepend($header);
                }
            }
            const copy = this._stepCopy(this.currentStep);
            const selectedText = this._selectionSummaryLabel();
            const publicStep = this._publicStepMeta(this.currentStep);
            const progress = Math.max(0, Math.min(100, publicStep.progress));
            $header.html(`
                <div>
                    <span class="sbs-mobile-flow-step">${this._esc(__('Step %1$d of %2$d').replace('%1$d', publicStep.current).replace('%2$d', publicStep.total))}</span>
                    <strong>${this._esc(copy.title)}</strong>
                    <p>${this._esc(copy.hint)}</p>
                </div>
                ${selectedText ? `<span class="sbs-mobile-flow-count">${this._esc(selectedText)}</span>` : ''}
                <span class="sbs-mobile-flow-progress" aria-hidden="true"><i style="width:${progress}%"></i></span>
            `);
        }

        _optionAllowsDesignUpload(option) {
            if (!option) return false;
            if (option.allowDesignUpload) return true;
            const name = String(option.name || '').toLowerCase();
            return name.includes('nail art') || name.includes('custom design');
        }

        _parkDesignUploadCard() {
            const $card = $('.yatoon-design-upload-card');
            const $container = $('.sbs-options-container');
            if ($card.length && $container.length && $card.closest('.sbs-options-container').length) {
                $container.after($card.detach());
            }
        }

        _syncDesignUploadCard(focusWhenOpened = false, preferredOptionItem = null) {
            const selectedAllows = !!(this.selectedService && this.selectedService.allowDesignUpload);
            const selectedOptionAllows = (this.selectedOptions || []).some(option =>
                this._optionAllowsDesignUpload(option)
            );
            // The upload belongs only to the service currently being configured.
            // Previously, an earlier cart item kept this card active and caused a
            // later guest's photo to replace the first service's reference image.
            const allowed = selectedAllows || selectedOptionAllows;
            const $card = $('.yatoon-design-upload-card');
            const wasVisible = $card.hasClass('is-visible');
            $card.toggleClass('is-visible', allowed);
            if (!allowed) {
                this._parkDesignUploadCard();
                this.designUploadAttachmentId = 0;
                this.designUploadToken = '';
                this.designUploadImageUrl = '';
                this.designUploadFileName = '';
                const input = document.getElementById('sbs-design-reference');
                if (input) input.value = '';
                $('#sbs-design-preview').empty().hide();
                return;
            }

            if (this.designUploadAttachmentId && this.designUploadImageUrl && !$('#sbs-design-preview').children().length) {
                const restoredName = this.designUploadFileName || __('Reference photo');
                $('#sbs-design-preview').html(
                    '<img src="' + this._esc(this.designUploadImageUrl) + '" alt="">' +
                    '<span class="yatoon-design-file-name" title="' + this._esc(restoredName) + '">' + this._esc(restoredName) + '</span>' +
                    '<span class="yatoon-design-upload-status is-success" role="status" aria-live="polite">' + __('Uploaded') + '</span>'
                ).show();
            }

            const qualifyingIds = (this.selectedOptions || [])
                .filter(option => this._optionAllowsDesignUpload(option))
                .map(option => String(option.id));
            let $target = preferredOptionItem && preferredOptionItem.jquery
                ? preferredOptionItem
                : $();
            if (
                !$target.length
                || !$target.hasClass('selected')
                || !qualifyingIds.includes(String($target.find('.sbs-option-checkbox').val()))
            ) {
                $target = $('.sbs-option-item.selected').filter(function() {
                    return qualifyingIds.includes(String($(this).find('.sbs-option-checkbox').val()));
                }).last();
            }

            if ($target.length) {
                $target.after($card.detach());
                const targetId = String($target.find('.sbs-option-checkbox').val());
                const targetOption = (this.selectedOptions || []).find(option => String(option.id) === targetId);
                const targetName = String((targetOption && targetOption.name) || '')
                    .replace(/\s*\([^)]*\)\s*$/, '')
                    .trim();
                $card.find('.yatoon-design-upload-copy strong').text(
                    targetName ? __('Upload a reference photo for') + ' ' + targetName : __('Upload a reference photo')
                );
            } else {
                this._parkDesignUploadCard();
                $card.find('.yatoon-design-upload-copy strong').text(__('Upload a reference photo'));
            }

            if (focusWhenOpened && (!wasVisible || $target.length) && $card.length) {
                setTimeout(() => {
                    $card.get(0).scrollIntoView({ behavior: 'smooth', block: 'nearest' });
                }, 60);
            }
        }

        _blockWhileDesignUploadInProgress() {
            if (!this.designUploadInProgress) return false;
            this._showToast(__('Please wait for the reference photo to finish uploading.'), 'info');
            const $status = $('.yatoon-design-upload-status.is-uploading').first();
            if ($status.length) {
                $status.attr('tabindex', '-1').trigger('focus');
                const card = $status.closest('.yatoon-design-upload-card').get(0);
                if (card) card.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
            }
            return true;
        }

        /**
         * Group a slot under Morning / Afternoon / Evening.
         *
         * FIX (4.4.3): this used to do
         *
         *     const d = new Date(startAt);   // startAt is a UTC "...Z" string
         *     hour = d.getHours();           // ...but getHours() is BROWSER local
         *
         * which labelled slots using the visitor's timezone rather than the
         * salon's. With a UTC+8 salon and a UTC-4 visitor the headings came out
         * 12 hours off -- an 11:30 AM slot appeared under "Evening" and the
         * whole afternoon appeared under "Morning". Confirmed on a live site.
         *
         * The slot's local time is already available and authoritative: the
         * server sends `time` as 24-hour "HH:MM" in SITE time, and `display`
         * as the same instant formatted for humans. We parse those instead and
         * never construct a Date, so the visitor's clock cannot influence the
         * grouping.
         *
         * @param {string} display e.g. "11:30 AM" (site local)
         * @param {string} startAt Unused; kept so existing call sites work.
         * @param {string} time    e.g. "11:30" 24h (site local), preferred.
         */
        _timeBucket(display, startAt, time) {
            let hour = null;

            // Preferred: the server's 24-hour local "HH:MM".
            const hhmm = String(time || '').match(/^(\d{1,2}):(\d{2})$/);
            if (hhmm) {
                hour = parseInt(hhmm[1], 10);
            }

            // Fallback: parse the localized display string.
            if (hour === null) {
                const match = String(display || '').match(/(\d{1,2})(?::\d{2})?\s*(AM|PM)?/i);
                if (match) {
                    hour = parseInt(match[1], 10);
                    const ap = (match[2] || '').toUpperCase();
                    if (ap === 'PM' && hour < 12) hour += 12;
                    if (ap === 'AM' && hour === 12) hour = 0;
                }
            }

            if (hour === null || isNaN(hour)) hour = 12;

            if (hour < 12) return __('Morning');
            if (hour < 17) return __('Afternoon');
            return __('Evening');
        }

        _showToast(message, type = 'info') {
            // 4.5.0: the toast element carries aria-live="polite", which is the
            // right urgency for a confirmation but too quiet for a failure --
            // "polite" waits for the reader to finish whatever it is saying,
            // and by then the toast has often already been dismissed. Errors
            // are mirrored into the assertive region so they interrupt.
            if (type === 'error') {
                this._announceError(message);
            }
            let $toast = $('#sbs-toast');
            if (!$toast.length) {
                $toast = $('<div id="sbs-toast" role="status" aria-live="polite"></div>');
                $('body').append($toast);
            }
            $toast
                .removeClass('show error success info')
                .addClass(type)
                .text(message || '');
            // Sit just above the fixed cart bar so a message never covers the button that was
            // tapped; on desktop (no bar) the stylesheet position applies.
            const $cartBar = $('#sbs-mobile-cart-bar:visible');
            if ($cartBar.length) {
                const lift = document.documentElement.clientHeight - $cartBar[0].getBoundingClientRect().top + 12;
                $toast[0].style.setProperty('bottom', lift + 'px', 'important');
            } else {
                $toast[0].style.removeProperty('bottom');
            }
            clearTimeout(this._toastTimer);
            setTimeout(function() { $toast.addClass('show'); }, 10);
            this._toastTimer = setTimeout(function() {
                $toast.removeClass('show');
            }, 4200);
        }

        _newBookingReference(fingerprint) {
            if (fingerprint && this._bookingAttemptFingerprint && fingerprint !== this._bookingAttemptFingerprint) {
                this._bookingAttemptReference = '';
            }
            if (this._bookingAttemptReference) {
                if (fingerprint) this._bookingAttemptFingerprint = fingerprint;
                this._saveSession();
                return this._bookingAttemptReference;
            }
            const random = Math.random().toString(36).slice(2, 8).toUpperCase();
            this._bookingAttemptReference = `YB-${Date.now().toString(36).toUpperCase()}-${random}`;
            this._bookingAttemptFingerprint = fingerprint || '';
            this._saveSession();
            return this._bookingAttemptReference;
        }

        _clearBookingRecovery() {
            $('#sbs-booking-recovery').remove();
            this._bookingRecoveryState = null;
        }

        _handleBookingRecoveryAttempt() {
            const state = this._bookingRecoveryState;
            if (!state || state.safeToRetry) return false;
            if (!state.uncertain && !state.confirmedCount && this.bookingCart[state.failedIndex]) {
                this._clearBookingRecovery();
                this.editCartItem(state.failedIndex);
            } else {
                this._showBookingRecovery(state);
            }
            return true;
        }

        _showBookingRecovery(details = {}) {
            const self = this;
            const reference = String(details.reference || this._newBookingReference());
            const failedIndex = Math.max(0, parseInt(details.failedIndex || 0, 10));
            const confirmedCount = Math.max(0, parseInt(details.confirmedCount || 0, 10));
            const uncertain = !!details.uncertain;
            const refundState = ['refund_pending', 'refund_failed', 'resolved'].includes(details.refundState) ? details.refundState : '';
            const safeToRetry = !!details.safeToRetry && confirmedCount === 0 && !uncertain;
            const refundMessages = {
                refund_pending: __('Your refund is being processed. Check this status later.'),
                refund_failed: __('The refund could not be completed. Contact the salon with your reference.'),
                resolved: __('The salon has handled this payment. Check your email or contact the salon with your reference. Do not pay again.')
            };
            const message = refundState ? refundMessages[refundState] : String(details.message || __('The appointment was not confirmed.'));
            const title = refundState ? __('Checkout recovery') : uncertain
                ? __('Please check before trying again')
                : (confirmedCount > 0 ? __('Part of your request needs attention') : __('Your appointment was not confirmed'));
            const guidance = refundState ? '' : uncertain
                ? __('The connection ended before we could verify the result. Check your email or My Appointments first so you do not create a duplicate booking or payment.')
                : (confirmedCount > 0
                    ? __('Some appointments were confirmed. Do not submit the whole cart again. Review the failed appointment below.')
                    : __('Your details are still here. You can review this appointment and choose another staff member or time.'));

            this._clearBookingRecovery();
            this._bookingRecoveryState = { reference, failedIndex, confirmedCount, uncertain, safeToRetry, message, refundState };
            this._saveSession();
            const $panel = $('<section/>', {
                id: 'sbs-booking-recovery',
                class: 'sbs-booking-recovery',
                role: 'alert',
                'aria-live': 'assertive',
                tabindex: '-1'
            });
            $('<h3/>', { text: title }).appendTo($panel);
            $('<p/>', { class: 'sbs-booking-recovery-message', text: message }).appendTo($panel);
            if (guidance) $('<p/>', { class: 'sbs-booking-recovery-guidance', text: guidance }).appendTo($panel);
            const $reference = $('<p/>', { class: 'sbs-booking-recovery-reference' }).appendTo($panel);
            $('<span/>', { text: __('Support reference:') + ' ' }).appendTo($reference);
            $('<code/>', { text: reference }).appendTo($reference);
            const $actions = $('<div/>', { class: 'sbs-booking-recovery-actions' }).appendTo($panel);

            if (self._paymentsConfigured()) {
                $('<button/>',{type:'button',text:__('Check payment and appointment status')}).appendTo($actions).on('click',async function(){
                    $(this).prop('disabled',true);
                    try { await self._loadFeatureChunk('recovery');await self._checkCheckoutStatus(reference,$panel); }
                    catch(error) { $panel.find('.sbs-booking-recovery-message').text(error.message); }
                    finally { $(this).prop('disabled',false); }
                });
            }
            if (!uncertain && confirmedCount === 0 && failedIndex < this.bookingCart.length) {
                $('<button/>', {
                    type: 'button',
                    class: 'sbs-booking-recovery-edit',
                    text: __('Review appointment')
                }).appendTo($actions).on('click', function() {
                    self.editCartItem(failedIndex);
                });
            }
            if (safeToRetry) {
                $('<button/>', {
                    type: 'button',
                    class: 'sbs-booking-recovery-retry',
                    text: __('Try again')
                }).appendTo($actions).on('click', function() {
                    self._clearBookingRecovery();
                    // Keep the same attempt reference. Server-side locking and
                    // provider idempotency make this a true retry instead of a
                    // second appointment/payment operation.
                    self.submitBooking();
                });
            }
            $('<button/>', {
                type: 'button',
                class: 'sbs-booking-recovery-copy',
                text: __('Copy reference')
            }).appendTo($actions).on('click', function() {
                if (navigator.clipboard && navigator.clipboard.writeText) {
                    navigator.clipboard.writeText(reference);
                }
                self._showToast(__('Support reference copied.'), 'success');
            });

            const $form = $('#sbs-customer-form');
            if ($form.length) $form.before($panel);
            else $('.sbs-step-5').prepend($panel);
            $panel.get(0).scrollIntoView({ behavior: 'smooth', block: 'center' });
            setTimeout(function() { $panel.trigger('focus'); }, 260);
        }

        _clearMainOptionRequired() {
            $('#sbs-main-option-required-message').remove();
            $('.sbs-option-section-main').removeClass('sbs-option-required-pulse');
            $('.sbs-option-section-main .sbs-option-item')
                .removeClass('sbs-option-required-outline')
                .css({ borderColor: '', boxShadow: '' });
        }

        _bindViewportAccessibility() {
            const viewport = window.visualViewport;
            const updateViewport = function() {
                const visibleHeight = viewport ? viewport.height : window.innerHeight;
                const keyboardOpen = !!viewport && (window.innerHeight - visibleHeight) > 140;
                document.documentElement.style.setProperty('--yatoon-visible-viewport-height', `${Math.round(visibleHeight)}px`);
                document.body.classList.toggle('yatoon-booking-keyboard-open', keyboardOpen);
            };
            updateViewport();
            if (viewport) {
                viewport.addEventListener('resize', updateViewport, { passive: true });
                viewport.addEventListener('scroll', updateViewport, { passive: true });
            }
            window.addEventListener('orientationchange', updateViewport, { passive: true });
            $(document).on('focusin.yatoonViewport', '#sbs-booking-form input, #sbs-booking-form select, #sbs-booking-form textarea', function() {
                const field = this;
                setTimeout(function() {
                    const rect = field.getBoundingClientRect();
                    const bottom = viewport ? viewport.height : window.innerHeight;
                    if (rect.bottom > bottom - 20 || rect.top < 12) {
                        field.scrollIntoView({ behavior: 'smooth', block: 'center' });
                    }
                }, 180);
            });
        }

        init() {
            if (!yatoonData || yatoonData.immersiveMode !== false) {
                $('body').addClass('sbs-booking-immersive');
            }
            this.bindEvents();
            this._bindSummaryEditButtons();
            // Render the desktop step navigator on the initial service step.
            // Subsequent state changes refresh it through goToStep/updateSummary.
            this._updateStepAccordion();
            // In production the calendar/availability engine is a lazy chunk.
            // SCRIPT_DEBUG keeps the readable methods in this file.
            if (typeof this.initWeekView === 'function') {
                this.initWeekView();
                this._availabilityInitialized = true;
            }
            this.initMobileCart();
            this._updateMobileCartBar();
            this._bindFormPolish();
            this._bindViewportAccessibility();
            this._updateMobileFlowHeader();
            this._syncDesignUploadCard();

            // Intercept browser Back/Forward so it navigates within the widget
            const self = this;
            history.replaceState({ sbsStep: 1 }, '', window.location.href);
            window.addEventListener('popstate', function(e) {
                // Only handle if we're on a page with the booking widget
                if (!$('#sbs-booking-form').length) return;
                if (e.state && e.state.sbsStep) {
                    // Browser went back to a recorded step - simulate our Back button
                    self._handleBrowserBack();
                } else {
                    // No sbs state - push a new entry to stay on this page
                    history.pushState({ sbsStep: self.currentStep }, '', window.location.href);
                }
                // Always prevent leaving the page while widget is active
                return false;
            });

            // Start cart bar hidden - will slide up when a service is selected
            $('#sbs-mobile-cart-bar').removeClass('sbs-bar-visible').css('display', 'none');
            // Text Us starts at bottom:24px (CSS default), no inline override needed

            // Restore previous session state if available
            if (this._consumeRebookRequest() || this._restoreSession()) {
                const self = this;
                // Re-populate hidden fields
                if (self.selectedService) {
                    $('#sbs-selected-service-id').val(self.selectedService.id);
                    // Mark service as selected in DOM (step 1 list)
                    $(`.sbs-service-item[data-service-id="${self.selectedService.id}"]`).addClass('selected');
                    // Hide empty guide since we have a service
                    $('#sbs-sidebar-empty-guide').hide();
                }
                if (self.selectedStaff) {
                    $('#sbs-selected-staff-id').val(self.selectedStaff.id);
                }
                if (self.selectedOptions.length) {
                    $('#sbs-selected-options').val(JSON.stringify(self.selectedOptions.map(o => o.id)));
                }
                self.updateSummary();
                self._updateMobileCartBar();

                // Navigate to the correct step
                if (self.currentStep === 2) {
                    self.loadServiceOptions();
                } else if (self.currentStep === 3) {
                    self.goToStep(3);
                    self.loadAvailableStaff();
                } else if (self.currentStep === 4) {
                    self.goToStep(4);
                } else if (self.currentStep === 5) {
                    // bookingCart is persisted separately from the in-progress
                    // selection. Rebuild the main review cards before rendering
                    // the checkout totals after a page refresh.
                    self.renderCart();
                    self.goToStep(5);
                    self.updateSummaryForCheckout();
                } else {
                    self.goToStep(self.currentStep);
                }
            } else {
                this._applyInstantBookingParams();
            }
        }

        _bindFormPolish() {
            $(document).on('focus blur input', '.sbs-form-group input, .sbs-form-group textarea', function(e) {
                const $field = $(this);
                const $group = $field.closest('.sbs-form-group');
                $group.toggleClass('is-focused', e.type === 'focus');
                $group.toggleClass('has-value', !!String($field.val() || '').trim());
            });
        }

        _applyInstantBookingParams() {
            const params = new URLSearchParams(window.location.search || '');
            const serviceId = params.get('yatoon_service') || params.get('service_id') || params.get('sbs_service');
            const category = params.get('yatoon_category') || params.get('category') || params.get('sbs_category');
            const staffId = params.get('yatoon_staff') || params.get('staff_id') || params.get('sbs_staff');

            if (category) {
                const cat = String(category).trim().toLowerCase();
                const $tab = $('.sbs-cat-tab, .sbs-category-tab').filter(function() {
                    const dataCat = String($(this).data('cat') || $(this).data('category') || '').toLowerCase();
                    const text = String($(this).text() || '').trim().toLowerCase().replace(/\s+/g, '-');
                    return dataCat === cat || text === cat || text === cat.replace(/\s+/g, '-');
                }).first();
                if ($tab.length) {
                    setTimeout(function() { $tab.trigger('click'); }, 120);
                }
            }

            if (!serviceId) return;
            const $service = $('.sbs-service-item').filter(function() {
                return String($(this).data('service-id')) === String(serviceId);
            }).first();
            if (!$service.length) return;

            if (staffId) {
                this._instantStaffId = String(staffId);
            }

            setTimeout(() => {
                $service.addClass('yatoon-instant-target');
                $service.trigger('click');
            }, 240);
        }

        bindEvents() {
            const self = this;

            // Progress bar - clicking any reached/completed step jumps there
            // Use both 'click' and touchend for mobile reliability
            function handleProgStepTap(el) {
                const $el = $(el);
                const target = parseInt($el.data('go'));
                if (!$el.hasClass('active') && !$el.hasClass('completed')) return;
                if (target === self.currentStep) return;
                if (target < 5 && self.bookingCart.length && !self.selectedService && !self.pendingServices.length) {
                    self._showToast(__('Use Edit on an appointment to change its service, staff, date, or time.'), 'info');
                    $('#sbs-booking-cart-list .sbs-cart-edit').first().trigger('focus');
                    return;
                }
                if (target < self.currentStep) {
                    // Going back to step 1 means picking a service again, so the
                    // options that belonged to the old service must go with it.
                    if (target <= 1) {
                        self.selectedService  = null;
                        self.selectedCategory = null;
                        self.selectedOptions  = [];
                    }
                    if (target <= 3) self.selectedStaff = null;
                    if (target <= 4) self.selectedDateTime = null;
                }
                // 4.6.3 FIX - jumping back to step 2 used to wipe
                // self.selectedOptions WITHOUT re-rendering the step. The option
                // cards on screen kept their checkmarks (nothing repainted them),
                // so the customer saw their main option still selected while the
                // widget believed nothing was chosen - and Continue stayed
                // greyed out. Re-selecting could not rescue it either: the main
                // option is a radio that is already checked, so tapping its label
                // fires no 'change' event and nothing was ever pushed back.
                //
                // Every other backwards path (the step accordion, the drawer's
                // Edit links) reloads the step it lands on. This one now does the
                // same, and the selection is kept instead of thrown away, so the
                // customer comes back to exactly what they had.
                self.goToStep(target, target !== 2 && target !== 3);  // Options/Staff scroll after their content renders.
                if (target === 2) self.loadServiceOptions();
                if (target === 3) self.loadAvailableStaff();
                // Step 4 needs no call here: goToStep() already clears the stale
                // slots and reloads them for the selected date.
            }
            $(document).on('click', '.sbs-prog-step', function(e) {
                e.preventDefault();
                handleProgStepTap(this);
            });
            // touchend fallback for mobile (avoids 300ms delay and scroll cancel issues)
            let _progTouchMoved = false;
            $(document).on('touchstart', '.sbs-prog-step', function() { _progTouchMoved = false; });
            $(document).on('touchmove', '.sbs-prog-step', function() { _progTouchMoved = true; });
            $(document).on('touchend', '.sbs-prog-step', function(e) {
                if (_progTouchMoved) return;
                e.preventDefault();
                handleProgStepTap(this);
            });

            $(document).on('click', '.sbs-step-accordion-item.is-clickable', function(e) {
                e.preventDefault();
                self._goToAccordionStep($(this).data('step-target'));
            });

            // More dropdown
            let _moreOpen = false;

            function _ensureMoreDropdownItems() {
                const wrap = document.querySelector('.sbs-category-tabs');
                const dd   = document.getElementById('sbs-cat-more-dropdown');
                if (!wrap || !dd) return false;
                if (dd.children.length > 0) return true;

                const overflowTabs = Array.from(wrap.querySelectorAll('.sbs-cat-tab.sbs-cat-overflow:not(.sbs-cat-more-btn)'));
                dd.innerHTML = '';
                overflowTabs.forEach(t => {
                    if (!t.dataset.cat) return;
                    const btn = document.createElement('button');
                    btn.type = 'button';
                    btn.className = 'sbs-cat-dropdown-item' + (t.classList.contains('active') ? ' active' : '');
                    btn.dataset.cat = t.dataset.cat;
                    btn.textContent = t.textContent.trim();
                    dd.appendChild(btn);
                });
                return dd.children.length > 0;
            }

            function _positionDropdown() {
                const btn = document.getElementById('sbs-cat-more-btn');
                const dd  = document.getElementById('sbs-cat-more-dropdown');
                if (!btn || !dd) return;
                const r   = btn.getBoundingClientRect();
                const host = document.querySelector('.sbs-step-1') || document.querySelector('.sbs-booking-main') || document.body;
                const hr   = host.getBoundingClientRect();
                const hostW = host.clientWidth || window.innerWidth;
                const ddW = 180;
                let left = r.right - hr.left - ddW;
                if (left < 6) left = 6;
                if (left + ddW > hostW - 6) left = hostW - ddW - 6;
                dd.style.top  = (r.bottom - hr.top + 6) + 'px';
                dd.style.left = left + 'px';
                dd.style.width = Math.min(ddW, hostW - 12) + 'px';
            }
            function _setMoreButtonState(open) {
                const $button = $('#sbs-cat-more-btn');
                const selectedLabel = $button.attr('data-selected-label') || __('More');
                $button.text(selectedLabel + (open ? ' ⌃' : ' ⌄'));
                $button.attr('aria-expanded', open ? 'true' : 'false');
            }
            function _openMore() {
                _adjustTabVisibility();
                if (!_ensureMoreDropdownItems()) return;
                _positionDropdown();
                $('#sbs-cat-more-dropdown').addClass('open');
                _setMoreButtonState(true);
                _moreOpen = true;
            }
            function _closeMore() {
                $('#sbs-cat-more-dropdown').removeClass('open');
                _setMoreButtonState(false);
                _moreOpen = false;
            }

            let _lastMoreTap = 0;
            $(document).on('click touchend', '#sbs-cat-more-btn', function(e) {
                const now = Date.now();
                if (now - _lastMoreTap < 220) return;
                _lastMoreTap = now;
                e.preventDefault();
                e.stopPropagation();
                _moreOpen = $('#sbs-cat-more-dropdown').hasClass('open');
                _moreOpen ? _closeMore() : _openMore();
            });
            $(document).on('click touchend', function(e) {
                if (_moreOpen && !$(e.target).is('#sbs-cat-more-btn') && !$(e.target).closest('#sbs-cat-more-dropdown').length) _closeMore();
            });
            $(document).on('click touchend', '.sbs-cat-dropdown-item', function(e) {
                e.preventDefault();
                e.stopPropagation();
                const slug = $(this).data('cat');
                _closeMore();
                $('.sbs-cat-tab').removeClass('active');
                $('.sbs-cat-dropdown-item').removeClass('active');
                $(this).addClass('active');
                $('#sbs-cat-more-btn').addClass('has-active');
                const $heading = $('#cat-' + slug);
                if ($heading.length) {
                    const navH = ($('.sbs-category-tabs-wrap').outerHeight() || 0) + 8;
                    setTimeout(function() {
                        $('html, body').animate({ scrollTop: $heading.offset().top - navH }, 350);
                    }, 30);
                }
            });
            $(window).on('scroll.moreDD resize.moreDD', function() {
                if (_moreOpen) _positionDropdown();
            });

            // Drawer swipe
            let touchStartY = 0;
            $(document).on('touchstart', '#sbs-mobile-drawer', function(e) {
                touchStartY = e.originalEvent.touches[0].clientY;
            });
            $(document).on('touchend', '#sbs-mobile-drawer', function(e) {
                const diff = e.originalEvent.changedTouches[0].clientY - touchStartY;
                if (diff > 60) self._closeDrawer();
            });

            // Text Us - auto-collapse to icon-only after 4 seconds
            const $textUsBtn = $('#sbs-text-us-btn');
            if ($textUsBtn.length) {
                setTimeout(function() {
                    $textUsBtn.addClass('sbs-textus-collapsed');
                }, 4000);
                // Re-expand on click (before opening modal), re-collapse after modal closes
                $textUsBtn.on('mouseenter touchstart', function() {
                    $textUsBtn.removeClass('sbs-textus-collapsed');
                });
            }

            // Text Us modal
            $(document).on('click', '#sbs-text-us-btn', function() {
                const $modal = $('#sbs-text-us-modal').prop('hidden', false).attr('aria-hidden', 'false').addClass('open');
                $('#sbs-text-us-form').show();
                $('#sbs-text-success').hide();
                if (self._textModalRelease) self._textModalRelease();
                self._textModalRelease = ysFocusTrap($modal, function() {
                    $modal.removeClass('open').prop('hidden', true).attr('aria-hidden', 'true');
                    if (self._textModalRelease) {
                        const release = self._textModalRelease;
                        self._textModalRelease = null;
                        release();
                    }
                });
            });
            $(document).on('click', '.sbs-text-modal-close, .sbs-text-modal', function(e) {
                if (e.target === this) {
                    const $modal = $(this).closest('.sbs-text-modal');
                    if ($modal.is('#sbs-text-us-modal')) {
                        $modal.removeClass('open').prop('hidden', true).attr('aria-hidden', 'true');
                        if (self._textModalRelease) {
                            const release = self._textModalRelease;
                            self._textModalRelease = null;
                            release();
                        }
                    }
                    // Re-collapse after modal closes
                    setTimeout(function() { $textUsBtn.addClass('sbs-textus-collapsed'); }, 1500);
                }
            });
            $(document).on('submit', '#sbs-text-us-form', function(e) {
                e.preventDefault();
                const $form = $(this);
                const $btn  = $form.find('.sbs-text-submit-btn');
                const data  = {
                    action: 'yatoon_send_contact_message',
                    nonce:  yatoonData.nonce,
                    name:   $form.find('[name="name"]').val(),
                    phone:  $form.find('[name="phone"]').val(),
                    message: $form.find('[name="message"]').val()
                };
                $btn.prop('disabled', true).text(__('Sending...'));
                $.post(yatoonData.ajax_url, data, function(resp) {
                    if (resp.success) {
                        $form.hide();
                        $('#sbs-text-success').show();
                        setTimeout(function() {
                            $('#sbs-text-us-modal').removeClass('open').prop('hidden', true).attr('aria-hidden', 'true');
                            if (self._textModalRelease) {
                                const release = self._textModalRelease;
                                self._textModalRelease = null;
                                release();
                            }
                            $form[0].reset();
                            $btn.prop('disabled', false).text(__('Send message'));
                            setTimeout(function() { $textUsBtn.addClass('sbs-textus-collapsed'); }, 500);
                        }, 2000);
                    } else {
                        self._showToast(__('Failed to send. Please try again.'), 'error');
                        $btn.prop('disabled', false).text(__('Send message'));
                    }
                }).fail(function() {
                    self._showToast(__('Network error. Please try again.'), 'error');
                    $btn.prop('disabled', false).text(__('Send message'));
                });
            });

            // Remove fade hint when tabs are scrolled to end
            $(document).on('scroll', '.sbs-category-tabs', function() {
                const el = this;
                const atEnd = el.scrollLeft + el.clientWidth >= el.scrollWidth - 5;
                $(el).toggleClass('scrolled-end', atEnd);
            });

            // Dynamically adjust which tabs are visible vs. in More dropdown
            function _adjustTabVisibility() {
                if (window.__yatoonCategoryBar423) return;
                const wrap = document.querySelector('.sbs-category-tabs');
                const moreBtn = document.getElementById('sbs-cat-more-btn');
                if (!wrap) return;

                const allTabs = Array.from(wrap.querySelectorAll('.sbs-cat-tab:not(.sbs-cat-more-btn)'));
                if (!allTabs.length) return;

                if (window.innerWidth >= 769) {
                    allTabs.forEach(t => {
                        t.classList.remove('sbs-cat-overflow');
                        t.style.display = 'inline-flex';
                        t.style.fontSize = '';
                        t.style.padding = '';
                    });
                    const dd = document.getElementById('sbs-cat-more-dropdown');
                    if (!moreBtn || allTabs.length <= 4) {
                        if (moreBtn) {
                            moreBtn.classList.remove('sbs-more-needed');
                            moreBtn.style.display = 'none';
                        }
                        if (dd) {
                            dd.classList.remove('open');
                            dd.innerHTML = '';
                        }
                        return;
                    }

                    moreBtn.classList.add('sbs-more-needed');
                    moreBtn.style.display = 'inline-flex';
                    moreBtn.style.fontSize = '';
                    moreBtn.style.padding = '';
                    const visibleCount = 4;
                    const hiddenTabs = allTabs.slice(visibleCount);
                    hiddenTabs.forEach(t => {
                        t.classList.add('sbs-cat-overflow');
                        t.style.display = 'none';
                    });
                    _syncMoreDropdownItems(hiddenTabs);
                    return;
                }

                if (!moreBtn) return;

                const w = window.innerWidth;
                const MIN_FONT = w >= 414 ? 8.6 : 9;
                const MAX_FONT = w >= 414 ? 10.2 : w < 390 ? 9.8 : 10.6;

                // Reset all tabs
                allTabs.forEach(t => {
                    t.classList.remove('sbs-cat-overflow');
                    t.style.display = '';
                    t.style.fontSize = '';
                    t.style.padding = '';
                });
                moreBtn.classList.remove('sbs-more-needed');
                moreBtn.style.display = 'none';
                moreBtn.style.fontSize = '';
                moreBtn.style.padding = '';

                // Get true usable width (account for container padding)
                const wrapStyle = window.getComputedStyle(wrap);
                const padL = parseFloat(wrapStyle.paddingLeft)  || 0;
                const padR = parseFloat(wrapStyle.paddingRight) || 0;
                const trueW = ((wrap.parentElement ? wrap.parentElement.clientWidth : wrap.clientWidth) - padL - padR);

                // If everything can fit at the mobile max size, show all tabs without More.
                _scaleFontToFit(allTabs, trueW, MIN_FONT, MAX_FONT);
                const allFit = allTabs.reduce((sum, t) => sum + t.offsetWidth, 0) <= trueW;
                if (allFit) {
                    moreBtn.classList.remove('sbs-more-needed');
                    moreBtn.style.display = 'none';
                    return;
                }

                // Measure More button at MAX_FONT
                moreBtn.style.fontSize = MAX_FONT + 'px';
                moreBtn.style.padding = Math.round(MAX_FONT * 0.55) + 'px ' + Math.round(MAX_FONT * 0.58) + 'px';
                moreBtn.style.display = 'inline-flex';
                const moreBtnW = moreBtn.offsetWidth || 44;
                moreBtn.style.display = 'none';

                const available = trueW - moreBtnW - 8;

                let visibleTarget = 2;
                visibleTarget = Math.min(visibleTarget, allTabs.length - 1);
                const minVisibleTarget = Math.min(2, allTabs.length - 1);
                while (visibleTarget > minVisibleTarget) {
                    const testTabs = allTabs.slice(0, visibleTarget);
                    _scaleFontToFit(testTabs, available, MIN_FONT, MAX_FONT);
                    const testW = testTabs.reduce((sum, t) => sum + t.offsetWidth, 0);
                    if (testW <= available) break;
                    visibleTarget--;
                }

                const visibleTabs = allTabs.slice(0, visibleTarget);
                const hiddenTabs  = allTabs.slice(visibleTarget);

                hiddenTabs.forEach(t => {
                    t.classList.add('sbs-cat-overflow');
                    t.style.display = 'none';
                });

                _scaleFontToFit(visibleTabs, available, MIN_FONT, MAX_FONT);

                const finalSize = parseFloat(visibleTabs[0].style.fontSize) || MAX_FONT;
                moreBtn.classList.add('sbs-more-needed');
                moreBtn.style.fontSize = finalSize + 'px';
                moreBtn.style.padding = Math.round(finalSize * 0.55) + 'px ' + Math.round(finalSize * 0.58) + 'px';
                moreBtn.style.display = 'inline-flex';

                // Rebuild dropdown
                _syncMoreDropdownItems(hiddenTabs);

                const atEnd = wrap.scrollLeft + wrap.clientWidth >= wrap.scrollWidth - 5;
                $(wrap).toggleClass('scrolled-end', atEnd);
            }

            function _scaleFontToFit(tabs, availableW, minFont, maxFont) {
                if (!tabs.length) return;
                let lo = minFont, hi = maxFont, bestSize = minFont;
                for (let iter = 0; iter < 8; iter++) {
                    const mid = (lo + hi) / 2;
                    tabs.forEach(t => {
                        t.style.fontSize = mid + 'px';
                        t.style.padding = Math.round(mid * 0.6) + 'px ' + Math.round(mid * 0.75) + 'px';
                    });
                    let totalW = 0;
                    tabs.forEach(t => { totalW += t.offsetWidth; });
                    if (totalW <= availableW) { bestSize = mid; lo = mid; }
                    else { hi = mid; }
                }
                tabs.forEach(t => {
                    t.style.fontSize = bestSize + 'px';
                    t.style.padding = Math.round(bestSize * 0.6) + 'px ' + Math.round(bestSize * 0.75) + 'px';
                });
            }

            // Only touch the dropdown DOM when its category list actually
            // changed. Replacing identical children woke the page-wide
            // MutationObserver repeatedly and caused the menu to flash/empty.
            function _syncMoreDropdownItems(tabs) {
                const dd = document.getElementById('sbs-cat-more-dropdown');
                if (!dd) return;
                const desired = tabs.filter(t => t.dataset.cat).map(t => ({
                    slug: String(t.dataset.cat),
                    label: t.textContent.trim(),
                    active: t.classList.contains('active')
                }));
                const current = Array.from(dd.querySelectorAll('.sbs-cat-dropdown-item[data-cat]')).map(item => ({
                    slug: String(item.dataset.cat),
                    label: item.textContent.trim(),
                    active: item.classList.contains('active')
                }));
                if (JSON.stringify(current) === JSON.stringify(desired)) return;
                dd.innerHTML = '';
                desired.forEach(item => {
                    const btn = document.createElement('button');
                    btn.type = 'button';
                    btn.className = 'sbs-cat-dropdown-item' + (item.active ? ' active' : '');
                    btn.dataset.cat = item.slug;
                    btn.textContent = item.label;
                    dd.appendChild(btn);
                });
            }

            // Run on load (after fonts/layout settle) and on resize
            setTimeout(_adjustTabVisibility, 400);
            $(window).on('resize.sbsTabs', function() {
                setTimeout(_adjustTabVisibility, 100);
            });

            // Page builder editor canvases (Elementor, and similar) can
            // re-render this widget's markup via an AJAX call into the same
            // already-loaded iframe, with no full page load for the above
            // one-time setTimeout/resize binding to ever run again against
            // the fresh markup. A ResizeObserver on the tab row itself also
            // catches cases where the available width changes for reasons
            // that don't fire a window resize event at all (e.g. an editor
            // sidebar panel opening/closing, or the iframe's own layout
            // still settling after initial paint).
            if ( typeof ResizeObserver !== 'undefined' ) {
                const _tabsWrapEl = document.querySelector( '.sbs-category-tabs' );
                if ( _tabsWrapEl ) {
                    new ResizeObserver( function() {
                        setTimeout( _adjustTabVisibility, 50 );
                    } ).observe( _tabsWrapEl );
                }
            }

            // Search the visible catalog without changing service selection or cart state.
            $(document).on('input', '#sbs-service-search', function() {
                self._filterServiceCatalog();
            }).on('keydown', '#sbs-service-search', function(event) {
                if (event.key === 'Escape' && this.value) {
                    event.preventDefault();
                    $(this).val('').trigger('input');
                }
            });
            $(document).on('click', '#sbs-service-search-clear, #sbs-service-search-reset', function() {
                $('#sbs-service-search').val('').trigger('input').trigger('focus');
            });

            // Keep the original 4.2.3 text-link appearance while reliably
            // expanding the complete description without inline JavaScript.
            $(document).on('click', '.sbs-read-more', function(e) {
                e.preventDefault();
                e.stopPropagation();
                const $button = $(this);
                const $wrap = $button.closest('.sbs-service-desc-wrap');
                const $short = $wrap.find('.sbs-desc-short').first();
                const $full = $wrap.find('.sbs-desc-full').first();
                if (!$short.length || !$full.length) return;
                const willExpand = $button.attr('aria-expanded') !== 'true';
                $short.prop('hidden', willExpand);
                $full.prop('hidden', !willExpand);
                $button.attr('aria-expanded', willExpand ? 'true' : 'false');
                $button.text(willExpand ? $button.data('show-less') : $button.data('read-more'));
            });

            // Category tabs - scroll to section
            $(document).on('click', '.sbs-cat-tab:not(.sbs-cat-more-btn)', function() {
                const slug = $(this).data('cat');
                if (!slug) return;
                const $heading = $('#cat-' + slug);
                if ($heading.length) {
                    const navH = $('.sbs-category-tabs-wrap').outerHeight() || 0;
                    $('html, body').animate({ scrollTop: $heading.offset().top - navH - 12 }, 350);
                }
                $('.sbs-cat-tab').removeClass('active');
                $('.sbs-cat-dropdown-item').removeClass('active');
                $('#sbs-cat-more-btn').removeClass('has-active');
                $(this).addClass('active');
            });

            // Highlight active tab while scrolling
            $(window).on('scroll.sbsTab', function() {
                if (!$('.sbs-category-tabs-wrap').is(':visible')) return;
                if ($('.sbs-category-tabs').attr('data-yatoon-active-category') === 'all') return;
                const navH = ($('.sbs-category-tabs-wrap').outerHeight() || 0) + 20;
                let current = null;
                $('.sbs-category-title').each(function() {
                    if ($(window).scrollTop() >= $(this).offset().top - navH) current = $(this).attr('id');
                });
                if (current) {
                    const slug = current.replace('cat-', '');
                    const $mainTab = $('.sbs-cat-tab[data-cat="' + slug + '"]:not(.sbs-cat-more-btn)');
                    const $dropItem = $('.sbs-cat-dropdown-item[data-cat="' + slug + '"]');
                    if ($mainTab.length && !$mainTab.hasClass('sbs-cat-overflow')) {
                        $('.sbs-cat-tab').removeClass('active');
                        $('.sbs-cat-dropdown-item').removeClass('active');
                        $('#sbs-cat-more-btn').removeClass('has-active');
                        $mainTab.addClass('active');
                    } else if ($dropItem.length) {
                        $('.sbs-cat-tab').removeClass('active');
                        $('.sbs-cat-dropdown-item').removeClass('active');
                        $dropItem.addClass('active');
                        $('#sbs-cat-more-btn').addClass('has-active');
                    }
                }
            });

            $(document).on('click', '#yatoon-ai-service-submit', function(e) {
                e.preventDefault();
                const ai = (typeof yatoonData !== 'undefined' && yatoonData.ai) ? yatoonData.ai : {};
                const $btn = $(this);
                const $need = $('#yatoon-ai-service-need');
                const $status = $('#yatoon-ai-service-status');
                const $result = $('#yatoon-ai-service-result');
                const $consent = $('#yatoon-ai-provider-consent');
                const need = ($need.val() || '').trim();

                if (!ai.serviceHelperEnabled || !ai.available) {
                    $status.text(ai.status || __('AI is not available yet.'));
                    return;
                }
                if (need.length < 3) {
                    $status.text(__('Tell us what you are looking for first.'));
                    $need.trigger('focus');
                    return;
                }
                if (!$consent.is(':checked')) {
                    $status.text(__('Please agree before sending your request to the configured third-party AI provider.'));
                    $consent.trigger('focus');
                    return;
                }

                $btn.prop('disabled', true).text(__('Finding matches...'));
                $status.text('');
                $result.hide().empty();
                const slowNotice = window.setTimeout(function() {
                    $status.text(__('Still working — checking the fastest available route...'));
                }, 4000);

                const finishRequest = function() {
                    window.clearTimeout(slowNotice);
                    $btn.prop('disabled', false).text(__('Find My Best Match'));
                };

                $.ajax({
                    url: yatoonData.ajax_url,
                    method: 'POST',
                    timeout: 8000,
                    data: {
                        action: 'yatoon_ai_consent_receipt',
                        nonce: yatoonData.nonce,
                        agreed: '1'
                    }
                }).done(function(consentResp) {
                    const receipt = consentResp && consentResp.success && consentResp.data ? consentResp.data.receipt : '';
                    if (!receipt) {
                        $status.text(consentResp && consentResp.data && consentResp.data.message
                            ? consentResp.data.message
                            : __('AI could not verify your consent. Please try again.'));
                        finishRequest();
                        return;
                    }
                    $.ajax({
                        url: yatoonData.ajax_url,
                        method: 'POST',
                        timeout: 16000,
                        data: {
                            action: 'yatoon_ai_service_recommendations',
                            nonce: yatoonData.nonce,
                            need: need,
                            ai_consent_receipt: receipt
                        }
                    }).done(function(resp) {
                        if (resp && resp.success && resp.data && resp.data.answer) {
                            window.clearTimeout(slowNotice);
                            $status.text('');
                            let recHtml = '';
                            const recs = Array.isArray(resp.data.recommendations) ? resp.data.recommendations : [];
                            if (recs.length) {
                                recHtml += '<div class="yatoon-ai-recommendation-actions">';
                                recHtml += '<strong>Recommended services</strong>';
                                recHtml += '<div class="yatoon-ai-recommendation-list">';
                                recs.forEach(function(rec) {
                                    const name = $('<div>').text(rec.name || __('Service')).html();
                                    const duration = parseInt(rec.duration, 10) || 0;
                                    const price = parseFloat(rec.price) || 0;
                                    const meta = [
                                        duration ? duration + ' min' : '',
                                        price ? ysFormatMoney(price).replace(/\.00$/, '') : ''
                                    ].filter(Boolean).join(' - ');
                                    const nextOpening = rec.next_opening ? $('<div>').text(rec.next_opening).html() : '';
                                    recHtml += '<button type="button" class="yatoon-ai-pick-service" data-service-id="' + parseInt(rec.id, 10) + '">';
                                    recHtml += '<span>' + name + '</span>';
                                    if (meta) recHtml += '<small>' + meta + '</small>';
                                    if (nextOpening) recHtml += '<small>Next: ' + nextOpening + '</small>';
                                    recHtml += '</button>';
                                });
                                recHtml += '</div>';
                                recHtml += '</div>';
                            }
                            if (resp.data.privacy_notice && !resp.data.local_only) {
                                recHtml += '<div class="yatoon-ai-privacy-notice">' + $('<div>').text(resp.data.privacy_notice).html() + '</div>';
                            }
                            $result.html(recHtml + resp.data.answer).show();
                        } else {
                            const msg = resp && resp.data && resp.data.message ? resp.data.message : __('AI could not help right now.');
                            $status.text(msg);
                        }
                    }).fail(function(xhr, textStatus) {
                        $status.text(textStatus === 'timeout'
                            ? __('AI is taking longer than expected. Please try once more or choose a service below.')
                            : __('AI could not help right now.'));
                    }).always(finishRequest);
                }).fail(function(xhr, textStatus) {
                    $status.text(textStatus === 'timeout'
                        ? __('AI could not verify your consent. Please try again.')
                        : __('AI could not help right now.'));
                    finishRequest();
                });
            });

            $(document).on('click', '.yatoon-ai-toggle', function(e) {
                e.preventDefault();
                const $helper = $(this).closest('.yatoon-ai-helper');
                $helper.removeClass('is-collapsed').addClass('is-expanded');
                $(this).attr('aria-expanded', 'true').hide();
            });

            $(document).on('click', '.yatoon-ai-collapse', function(e) {
                e.preventDefault();
                const $helper = $(this).closest('.yatoon-ai-helper');
                $helper.removeClass('is-expanded').addClass('is-collapsed');
                let $toggle = $helper.children('.yatoon-ai-toggle');
                if (!$toggle.length) {
                    const label = $.trim($helper.find('.yatoon-ai-helper-header strong').first().text()) || __('Need help choosing?');
                    $toggle = $('<button type="button" class="yatoon-ai-toggle" aria-expanded="false"></button>').text(label);
                    $helper.children('.yatoon-ai-helper-header').after($toggle);
                }
                $toggle.attr('aria-expanded', 'false').show();
            });

            $(document).on('click', '.yatoon-ai-pick-service', function(e) {
                e.preventDefault();
                const serviceId = parseInt($(this).data('service-id'), 10);
                if (!serviceId) return;

                const $service = $('.sbs-service-item[data-service-id="' + serviceId + '"]').first();
                if (!$service.length) {
                    $('#yatoon-ai-service-status').text(__('This recommended service is not visible on the menu right now.'));
                    return;
                }

                if ($service.hasClass('sbs-search-hidden')) {
                    $('#sbs-service-search').val('').trigger('input');
                }
                // Open the normal service options flow once, without a separate scroll step.
                $service.trigger('click');
            });

            // Step 1: Service selection
            let _serviceTouchMoved = false;
            let _lastServiceTap = 0;
            function _handleServiceSelection(e, trigger) {
                if (e && $(e.target).closest('a, .sbs-read-more, .sbs-service-readmore').length) return;
                const now = Date.now();
                if (now - _lastServiceTap < 260) {
                    if (e) e.preventDefault();
                    return;
                }
                _lastServiceTap = now;
                if (e) {
                    e.preventDefault();
                    e.stopPropagation();
                }
                self._abortLookupRequests();
                self._hardUnlockBookingSurface();

                const $item = $(trigger).hasClass('sbs-service-item') ? $(trigger) : $(trigger).closest('.sbs-service-item');
                $('.sbs-service-item, .sbs-service-card').removeClass('selected');
                $item.addClass('selected');
                
                // FIX: capture category from nearest heading for summary display
                const $heading = $item.prevAll('.sbs-category-title').first();
                self.selectedCategory = $heading.length ? $heading.text().trim() : null;
                
                const _newServiceName = ($item.data('service-name') || '').toLowerCase().trim();

                // Duplicate check at service selection using service ID + square_id + name fallback
                if (self.pendingServices.length > 0) {
                    const _newSvcId     = parseInt($item.data('service-id'));
                    const _newSquareId  = ($item.data('square-id') || '').trim();
                    const _newSvcName   = ($item.data('service-name') || '').toLowerCase().trim();
                    // The person currently being added for
                    const _currentPerson = self._nextGuestLabel || 'Me';
                    // Check main services by ID - only flag as duplicate if SAME person already has it
                    const _dupInMain = self.pendingServices.find(ps =>
                        parseInt(ps.service.id) === _newSvcId &&
                        (ps.guestLabel || 'Me') === _currentPerson
                    );
                    // Check selected options by their explicit service identity.
                    //
                    // The name fallback must be an exact normalized match. A
                    // previous substring check treated a generic option such as
                    // "Regular" as though it were both "Regular Manicure" and
                    // "Regular Pedicure", even though neither service was in
                    // the cart.
                    const _dupInOpts = self.pendingServices.find(ps =>
                        (ps.guestLabel || 'Me') === _currentPerson &&
                        ps.options && ps.options.find(o => {
                            if (parseInt(o.linked_service_id) === _newSvcId) return true;
                            // Match by square_id if available on both sides
                            if (_newSquareId && o.square_id && _newSquareId === o.square_id) return true;
                            const oName = (o.name || '').toLowerCase().trim();
                            return !!(oName && _newSvcName && oName === _newSvcName);
                        })
                    );
                    if (_dupInMain || _dupInOpts) {
                        const _svcName = self._esc($item.data('service-name'));
                        const _$savedItem = $item;
                        $('#sbs-dup-overlay').remove();
                        $('body').append(`
                            <div id="sbs-dup-overlay" role="dialog" aria-modal="true" aria-labelledby="sbs-dup-title" style="position:fixed;inset:0;background:rgba(0,0,0,0.5);z-index:99999;display:flex;align-items:center;justify-content:center;padding:20px;">
                                <div style="background:#fff;border-radius:16px;padding:28px 24px;max-width:380px;width:100%;text-align:center;box-shadow:0 20px 60px rgba(0,0,0,0.3);">
                                    <div style="font-size:32px;margin-bottom:12px;">!</div>
                                    <h3 id="sbs-dup-title" style="margin:0 0 8px;font-size:17px;font-weight:700;color:#111;">${__('You already added this service to your booking')}<br><em>${_svcName}</em></h3>
                                    <p style="margin:0 0 22px;font-size:14px;color:#6b7280;">${__('Would you like to add it again, or was that an accidental tap?')}</p>
                                    <div style="display:flex;gap:10px;justify-content:center;">
                                        <button type="button" id="sbs-dup-cancel" style="flex:1;padding:11px 0;border-radius:8px;border:1.5px solid #e5e7eb;background:#fff;font-size:14px;font-weight:600;cursor:pointer;color:#374151;">${__('Dismiss')}</button>
                                        <button type="button" id="sbs-dup-confirm" style="flex:1;padding:11px 0;border-radius:8px;border:none;background:#16a34a;color:#fff;font-size:14px;font-weight:600;cursor:pointer;">${__('Add Anyway')}</button>
                                    </div>
                                </div>
                            </div>
                        `);
                        // 4.6.2: this dialog declared aria-modal="true" but never
                        // trapped focus and never handled Escape, so Tab walked
                        // out into the live service list behind the scrim and a
                        // keyboard user had no way to dismiss it. Trap on open,
                        // release (and hand focus back to the service card that
                        // opened it) on every exit path.
                        self._dupDialogRelease = ysFocusTrap($('#sbs-dup-overlay'), function() {
                            self._closeDupDialog();
                        });
                        $('#sbs-dup-cancel').on('click', function() {
                            self._closeDupDialog();
                            // Just close - stay on service menu so client can continue browsing
                        });
                        $('#sbs-dup-confirm').on('click', function() {
                            // No focus restore here: this path leaves step 1, so
                            // putting focus back on the (about to be hidden)
                            // service card would just drop it on the floor.
                            self._closeDupDialog(false);
                            // Proceed: set service and go to Step 2 (Options)
                            self.selectedService = {
                                id:       _$savedItem.data('service-id'),
                                name:     _$savedItem.data('service-name'),
                                price:    parseFloat(_$savedItem.data('service-price')),
                                taxRate:  _$savedItem.attr('data-service-tax-rate') === '' ? null : parseFloat(_$savedItem.attr('data-service-tax-rate')),
                                duration: parseInt(_$savedItem.data('service-duration')),
                                description: _$savedItem.data('service-desc') || '',
                                image_url: _$savedItem.data('service-image') || '',
                                category: self.selectedCategory,
                                requirePolicy: parseInt(_$savedItem.data('require-policy')) === 1,
                                requireConsent: parseInt(_$savedItem.data('require-consent')) === 1,
                                allowStaffSelect: parseInt(_$savedItem.data('allow-staff-select')) !== 0,
                                allowDesignUpload: parseInt(_$savedItem.data('allow-design-upload')) === 1
                            };
                            $('#sbs-selected-service-id').val(self.selectedService.id);
                            self.selectedOptions = [];
                            self.selectedStaff = null;
                            self.selectedDateTime = null;
                            self._saveSession();
                            self.updateSummary();
                            self.loadServiceOptions();
                            self.goToStep(2);
                        });
                        return;
                    }
                }

                self.selectedService = {
                    id:       $item.data('service-id'),
                    name:     $item.data('service-name'),
                    price:    parseFloat($item.data('service-price')),
                    taxRate:  $item.attr('data-service-tax-rate') === '' ? null : parseFloat($item.attr('data-service-tax-rate')),
                    duration: parseInt($item.data('service-duration')),
                    description: $item.data('service-desc') || '',
                    image_url: $item.data('service-image') || '',
                    category: self.selectedCategory,
                    requirePolicy: parseInt($item.data('require-policy')) === 1,
                    requireConsent: parseInt($item.data('require-consent')) === 1,
                    allowStaffSelect: parseInt($item.data('allow-staff-select')) !== 0,
                    allowDesignUpload: parseInt($item.data('allow-design-upload')) === 1
                };
                
                $('#sbs-selected-service-id').val(self.selectedService.id);
                // FIX: clear options on new service selection
                self.selectedOptions = [];
                self.selectedStaff = null;
                self.selectedDateTime = null;
                
                self.updateSummary();
                self._updateMobileCartBar(); // only shows if cart has items

                self._saveSession();
                $('#sbs-guest-pick-banner').remove(); // clear guest banner if present
                self.loadServiceOptions();
            }
            $(document).on('click', '.sbs-service-item, .sbs-book-btn', function(e) {
                _handleServiceSelection(e, this);
            });
            $(document).on('touchstart', '.sbs-service-item, .sbs-book-btn', function() {
                _serviceTouchMoved = false;
            });
            $(document).on('touchmove', '.sbs-service-item, .sbs-book-btn', function() {
                _serviceTouchMoved = true;
            });
            $(document).on('touchend', '.sbs-service-item, .sbs-book-btn', function(e) {
                if (_serviceTouchMoved) return;
                _handleServiceSelection(e, this);
            });

            $(document).on('click', '.sbs-retry-load', function() {
                const kind = $(this).attr('data-load');
                if (kind === 'options') self.loadServiceOptions();
                else if (kind === 'times') {
                    const date = String($(this).attr('data-date') || '');
                    if (/^\d{4}-\d{2}-\d{2}$/.test(date)) self.loadAvailableTimes(date, true);
                } else self.loadAvailableStaff();
            });

            // Step 2: Options selection
            $(document).on('change', '.sbs-option-checkbox', function() {
                const optionItem = $(this).closest('.sbs-option-item');
                const groupEl    = optionItem.closest('.sbs-option-group');
                const isMulti    = groupEl.data('multi') === 1 || groupEl.data('multi') === '1';

                if ($(this).is(':checked')) {
                    // For main (single-select) groups: uncheck + deselect all siblings first
                    if (!isMulti) {
                        groupEl.find('.sbs-option-checkbox').not(this).each(function() {
                            const sibItem = $(this).closest('.sbs-option-item');
                            const sibId   = parseInt($(this).val());
                            $(this).prop('checked', false);
                            sibItem.removeClass('selected');
                            self.selectedOptions = self.selectedOptions.filter(o => o.id !== sibId);
                        });
                    }
                    optionItem.addClass('selected');
                    const newOptId = parseInt($(this).val());
                    // Guard: don't push duplicate (can happen in edit mode where options are pre-restored)
                    if (!self.selectedOptions.some(o => o.id === newOptId)) {
                        self.selectedOptions.push(self._optionFromCard(optionItem));
                    }
                } else {
                    optionItem.removeClass('selected');
                    const optionId = parseInt($(this).val());
                    self.selectedOptions = self.selectedOptions.filter(opt => opt.id !== optionId);
                }
                $('#sbs-selected-options').val(JSON.stringify(self.selectedOptions.map(o => o.id)));
                if ((self.selectedOptions || []).some(function(o) { return !o.is_addon; })) {
                    self._clearMainOptionRequired();
                }
                self._updateOptionActionSummary();
                // Keep the desktop appointment summary in sync with every
                // variation/add-on choice instead of waiting for Continue.
                self.updateSummary();
                self._updateMobileCartBar();
                self._syncDesignUploadCard(true, optionItem);
                optionItem.closest('.sbs-option-section').removeClass('sbs-option-group-invalid').find('.sbs-option-group-error').remove();
                self._saveSession();

                // 4.6.2: auto-advance out of a single-choice options step.
                // Only when the customer just CHECKED something (unchecking is
                // not a decision to move on) and only when this step offers one
                // single-select group - see _isSingleChoiceOptionStep().
                //
                // Like the staff card above, this lives in the user event
                // handler. The edit-mode restore loop in
                // _renderServiceOptionsPayload() sets .prop('checked', true)
                // without triggering 'change', so re-entering step 2 with
                // options already chosen never reaches this code.
                if ($(this).is(':checked') && self._isSingleChoiceOptionStep()) {
                    self._scheduleAutoAdvance(2, function() {
                        if (self._blockWhileDesignUploadInProgress()) return;
                        const needsMain = !!self._optionHasMainGroup;
                        const hasMain = (self.selectedOptions || []).some(function(o) { return !o.is_addon; });
                        // Same precondition the Continue button enforces; if it
                        // is not met, leave the customer on the step rather than
                        // advancing into a half-configured service.
                        if (needsMain && !hasMain) return;
                        self.loadAvailableStaff();
                    });
                }
            });

            // Make the full option card tappable on mobile, not only the hidden checkbox/label.
            $(document).on('click', '.sbs-option-group-toggle', function(e) {
                e.preventDefault();
                self._setOptionGroupExpanded($(this).closest('.sbs-option-section'), $(this).attr('aria-expanded') !== 'true');
            });
            $(document).on('click', '.sbs-clear-option-group', function(e) {
                e.preventDefault();
                const $section = $(this).closest('.sbs-option-section');
                $section.find('.sbs-option-checkbox:checked').prop('checked', false).trigger('change');
                // The clear control is now hidden; keep keyboard focus in this group.
                const $focusTarget = $section.find('.sbs-option-group-toggle').first();
                if ($focusTarget.length) $focusTarget.trigger('focus');
                else $section.find('.sbs-option-checkbox').first().trigger('focus');
            });
            $(document).on('click', '.sbs-option-item', function(e) {
                if ($(e.target).is('input, label') || $(e.target).closest('label').length) {
                    // Tapping the label of a radio that is ALREADY checked fires
                    // no 'change' event, so a customer trying to "re-pick" their
                    // option cannot recover a lost selection that way. Reconcile
                    // from the DOM instead of leaving them stuck.
                    if (self._syncOptionSelectionFromDom()) {
                        self._updateOptionActionSummary();
                    }
                    return;
                }
                const $cb = $(this).find('.sbs-option-checkbox').first();
                if ($cb.length) {
                    const requiredRadio = $cb.attr('type') === 'radio' && $cb.closest('.sbs-option-group').attr('data-required') === '1';
                    $cb.prop('checked', requiredRadio ? true : !$cb.prop('checked')).trigger('change');
                }
            });

            // Step 3: Staff selection
            $(document).on('click', '.sbs-staff-card', function() {
                self._selectStaffCard($(this));
                // 4.6.3: tapping a staff card selects that person and nothing
                // more - the customer confirms with Continue.
                //
                // 4.6.2 auto-advanced out of this step on the tap itself, on the
                // reasoning that staff is a single choice so the tap IS the
                // decision. In practice it costs more than it saves: a mis-tap
                // on a small photo grid does not just pick the wrong person, it
                // carries the customer into the date step before they can see
                // what they hit, and undoing it means Back plus a re-tap. Naming
                // who will do your nails deserves a beat to look at the cards.
                // Cancel any advance still queued from elsewhere so a stale
                // timer can never fire late and jump the customer forward.
                // Deliberately NOT _blockAutoAdvance(): that also arms a 900ms
                // window which the "only one possible staff member, skip step 3"
                // shortcut reads as "we got here by going backwards".
                if (self._autoAdvanceTimer) {
                    clearTimeout(self._autoAdvanceTimer);
                    self._autoAdvanceTimer = null;
                }
            });

            $(document).on('keydown', '.sbs-staff-card[role="button"], .sbs-time-slot[role="button"]', function(e) {
                if (e.key !== 'Enter' && e.key !== ' ') return;
                e.preventDefault();
                $(this).trigger('click');
            });

            // Time slot selection
            $(document).on('click', '.sbs-next-opening-chip', function() {
                const startAt = $(this).data('start-at');
                const $slot = $('.sbs-time-slot').filter(function() {
                    return String($(this).data('start-at')) === String(startAt);
                }).first();
                if ($slot.length) {
                    $slot.trigger('click');
                    const slotTop = Math.max(0, $slot.offset().top - 140);
                    $('html, body').animate({ scrollTop: slotTop }, 180);
                }
            });

            $(document).on('click', '.sbs-time-slot', function() {
                // Hard-blocked slots (all eligible staff busy) - not selectable
                if ($(this).hasClass('sbs-time-slot-unavail')) {
                    self._showToast(__('No staff are available at this time. Please choose a different time.'), 'error');
                    return;
                }
                // Busy slots: warn but allow selection only if another staff can cover the service
                if ($(this).hasClass('sbs-time-slot-busy')) {
                    const busyIdsRaw   = $(this).data('busy-staff-ids');
                    const busyStaffIds = busyIdsRaw ? String(busyIdsRaw).split(',').map(Number).filter(Boolean) : [];

                    // For each conflicting service, check if another eligible staff member exists.
                    // If the service can ONLY be done by the busy staff member ->hard block.
                    const canSwitch  = []; // { ps, name } - services that can be reassigned
                    const cantSwitch = []; // name - services with only one possible staff

                    if (busyStaffIds.length > 0 && self.pendingServices.length > 0) {
                        self.pendingServices.forEach(function(ps) {
                            if (!ps.staff || !busyStaffIds.includes(Number(ps.staff.id))) return;
                            const name      = self.getFirstName(ps.staff.name);
                            const eligible  = ps.eligibleStaffIds || [];
                            // Other eligible staff = eligible minus the busy one
                            const otherFree = eligible.filter(sid => !busyStaffIds.includes(sid));
                            if (otherFree.length > 0) {
                                canSwitch.push({ ps: ps, name: name });
                            } else {
                                // Only this staff can do the service - cannot reassign
                                cantSwitch.push(name);
                            }
                        });
                    }

                    if (cantSwitch.length > 0) {
                        // At least one service has no substitute - this time slot is not viable
                        const svcName = self.pendingServices.find(ps =>
                            ps.staff && busyStaffIds.includes(Number(ps.staff.id))
                        );
                        const svcLabel = (svcName && svcName.service) ? svcName.service.name : 'this service';
                        self._showToast(
                            cantSwitch.join(', ') + ' is busy at this time AND is the only staff who can do "' + svcLabel + '".\n\n' +
                            __('Please choose a different time.'),
                            'error'
                        );
                        return;
                    }

                    if (canSwitch.length > 0) {
                        const names = canSwitch.map(x => x.name).join(', ');
                        if (!confirm(
                            names + ' is busy at this time (already in Appointment 1).\n\n' +
                            'Tap OK to continue - the system will assign another available staff member.\n\n' +
                            __('Tap Cancel to choose a different time.')
                        )) return;
                        // Switch to Any staff only for services that have alternatives
                        canSwitch.forEach(function(x) {
                            x.ps.staff = { id: 0, name: __('Any staff') };
                        });
                        self._showPendingServicesSummary();
                        // fall through to normal slot selection below
                    } else {
                        self._showToast(__('No alternative staff available. Please choose a different time.'), 'error');
                        return;
                    }
                }
                const selectedDate = $('.sbs-day-button.selected').data('date') || $('#sbs-date-picker').val();
                const clickedStartAt = $(this).data('start-at');

                // -- Staff time-overlap guard -------------------------------------
                // Check that the new appointment doesn't overlap with an existing cart
                // item for the SAME named staff member (not "Any staff").
                //
                // Overlap condition:  newStart < existingEnd  AND  newEnd > existingStart
                //
                // "Any staff" (id=0) is skipped here because the backend/Square handles
                // those conflicts - we can only check named staff client-side.
                // -----------------------------------------------------------------

                // Build the new appointment's named staff IDs and total duration
                const newStaffIds = self.pendingServices.length > 0
                    ? self.pendingServices.map(s => s.staff ? s.staff.id : 0)
                    : (self.selectedStaff ? [self.selectedStaff.id] : [0]);

                // -- Compute new appointment's total duration ---------------------
                // Use a minimum of 1 minute so that exact same-time checks still work
                const newDuration = Math.max(1, (function() {
                    if (self.pendingServices.length > 0) {
                        return self._durationByGuest(self.pendingServices).totalDuration;
                    }
                    const opts = self.selectedOptions || [];
                    const fromOpts = opts.reduce((sum, o) => sum + (parseInt(o.duration) || 0), 0);
                    return fromOpts || parseInt((self.selectedService || {}).duration || 0);
                })());

                const newStartMs = new Date(clickedStartAt).getTime();
                const newEndMs   = newStartMs + newDuration * 60000;

                let conflictMsg = null;
                for (const cartItem of ($(this).data('local-staff-map') ? [] : self.bookingCart)) {
                    if (!cartItem.dateTime || !cartItem.dateTime.start_at) continue;

                    // Named staff in this cart item - each service can have its own staff
                    const cartServices = cartItem.services
                        || [{ service: cartItem.service, options: cartItem.options || [], staff: cartItem.staff }];
                    const cartStaffIds = cartServices.map(s => s.staff ? s.staff.id : 0);

                    // Only flag named staff conflicts (id !== 0)
                    const namedOverlapIds = newStaffIds.filter(id => id !== 0 && cartStaffIds.includes(id));
                    if (namedOverlapIds.length === 0) continue;

                    // Compute cart item's time window
                    // Use minimum 1 min so same-start-time is always caught
                    const cartStartMs  = new Date(cartItem.dateTime.start_at).getTime();
                    const cartDuration = Math.max(1, self.getItemDuration(cartItem));
                    const cartEndMs    = cartStartMs + cartDuration * 60000;

                    // Overlap: intervals [newStart, newEnd) and [cartStart, cartEnd) intersect
                    // Use <= for end comparisons so same start time is always a conflict
                    if (newStartMs < cartEndMs && newEndMs > cartStartMs) {
                        const staffName = cartServices
                            .filter(s => s.staff && namedOverlapIds.includes(s.staff.id))
                            .map(s => self.getFirstName(s.staff.name))[0] || __('A staff member');
                        // Salon time, not the visitor's - this message tells the
                        // customer which time to pick next.
                        const cartEndTime = self._siteFmtTime(new Date(cartEndMs));
                        conflictMsg = `${staffName} is already booked until ${cartEndTime} in Appointment ${self.bookingCart.indexOf(cartItem) + 1}. Please choose a time after ${cartEndTime}.`;
                        break;
                    }
                }
                if (conflictMsg) {
                    self._showToast(conflictMsg, 'error');
                    return;
                }
                // ----------------------------------------------------------------

                // Keep the visual selection and the accessible pressed state in
                // sync. Do this only after conflict checks so a rejected slot
                // cannot make the previous valid choice appear to disappear.
                $('.sbs-time-slot[aria-pressed]')
                    .removeClass('selected')
                    .attr('aria-pressed', 'false');
                $(this).addClass('selected').attr('aria-pressed', 'true');

                const cartMaps = $(this).data('cart-local-staff-maps');
                if (cartMaps && typeof cartMaps === 'object') {
                    Object.keys(cartMaps).forEach(index => {
                        if (self.bookingCart[index] && self.bookingCart[index].dateTime) self.bookingCart[index].dateTime.local_staff_map = cartMaps[index];
                    });
                }
                const staffMapRaw = $(this).data('staff-map');
                self.selectedDateTime = {
                    date:      selectedDate,
                    time:      $(this).data('time'),
                    display:   $(this).find('.sbs-slot-time').first().text() || $(this).data('time'),
                    start_at:  clickedStartAt,
                    local_staff_map: $(this).data('local-staff-map') || null,
                    staff_map: staffMapRaw || null   // Square team IDs; local IDs are stored separately
                };
                $('#sbs-selected-start-at').val(self.selectedDateTime.start_at);
                self._saveSession();
                self.addToCart();
                self.goToStep(5);
            });

            // Navigation
            $(document).on('click', '.sbs-btn-back', function() {
                const prevStep = self.currentStep - 1;

                // -- Back from step 5 (checkout) ->step 4 (time picker) -------
                // addToCart() already moved pendingServices into bookingCart and
                // cleared everything. We need to pop the last cart item back out
                // so the time picker knows which service/staff to query.
                if (self.currentStep === 5 && self.bookingCart.length > 0) {
                    const last = self.bookingCart.pop();
                    self.pendingServices  = last.services ? [...last.services] : [];
                    self.selectedDateTime = null;
                    self._saveSession();
                    self._showPendingServicesSummary();
                    self.goToStep(4);
                    return;
                }

                // -- Back from step 4 (time picker) ---------------------------
                if (self.currentStep === 4) {
                    if (self.pendingServices.length > 0) {
                        self._backFromTimeToStaff();
                        return;
                    } else if (false && self.bookingCart.length > 0) {
                        // Services in pendingServices - user just wants a different
                        // time. Stay on step 4 and reload slots for current date.
                        self.selectedDateTime = null;
                        self._saveSession();
                        const $slots = $('.sbs-time-slots');
                        $slots.html(self._loadingHtml(__('Loading available times...'), 'times'));
                        const $selectedBtn = $('.sbs-day-button.selected:not(.disabled)');
                        if ($selectedBtn.length) {
                            const date = $selectedBtn.data('date');
                            if (date) self.loadAvailableTimes(date, true);
                        }
                        self._updateMobileCartBar();
                        return;
                    } else if (self.bookingCart.length > 0) {
                        // Cart has items but pendingServices is empty - pop last
                        // cart item back so time picker can reload correctly.
                        const last = self.bookingCart.pop();
                        self.pendingServices  = last.services ? [...last.services] : [];
                        self.selectedDateTime = null;
                        self._saveSession();
                        self._showPendingServicesSummary();
                        const $slots = $('.sbs-time-slots');
                        $slots.html(self._loadingHtml(__('Loading available times...'), 'times'));
                        const $selectedBtn = $('.sbs-day-button.selected:not(.disabled)');
                        if ($selectedBtn.length) {
                            const date = $selectedBtn.data('date');
                            if (date) self.loadAvailableTimes(date, true);
                        }
                        self._updateMobileCartBar();
                        return;
                    } else {
                        // Nothing selected at all - go back to step 3
                        self.goToStep(prevStep);
                        return;
                    }
                }

                self.goToStep(prevStep);
            });
	            $(document).on('click', '.sbs-btn-next, #sbs-sidebar-next-btn', function(e) {
	                e.preventDefault();
	                if ($(this).prop('disabled')) return;
                if (self._blockWhileDesignUploadInProgress()) return;
                const isCheckoutStepActive = self.currentStep === 5 || $('.sbs-step-5').hasClass('active');
                const isSidebarConfirm = this.id === 'sbs-sidebar-next-btn'
                    && /confirm booking|book now/i.test($.trim($(this).text()))
                    && isCheckoutStepActive;
                if (isCheckoutStepActive || isSidebarConfirm) {
                    self._requestCustomerFormSubmit();
                } else if (self.currentStep === 4 && self.selectedDateTime) {
                    self.goToStep(5);
                } else if (self.currentStep === 1 && self.pendingServices.length > 0) {
                    if (self._isGroupAppointmentFlow()) self._showGuestReviewScreen();
                    else self.goToStep(4, true);
                } else if (self.currentStep === 2) {
                    if (!self._validateOptionGroups()) return;
                    self.loadAvailableStaff();
                } else if (self.currentStep === 3) {
                    self._commitSelectedStaff();
                } else if (self.currentStep === 4) {
                    self._promptForTime();
                }
            });
            
            // "Add Service for [Person]" in step 4 - go back to step 1, tag with person label
            $(document).on('click', '.sbs-add-service-to-appt', function() {
                const personLabel = $(this).data('person-label') || null;
                self._enterServiceSelection(personLabel, true);
            });

            $(document).on('click', '.sbs-review-services-btn', function(e) {
                e.preventDefault();
                if (self.pendingServices && self.pendingServices.length > 0) {
                    self._showGuestReviewScreen();
                    return;
                }
                self._enterServiceSelection(null, true);
            });

            // "Add Guest" button in step 4 banner
            $(document).on('click', '#sbs-banner-add-guest', function(e) {
                e.preventDefault();
                self._addGuestTogether();
            });

            // "Add Another Appointment" in step 5 - fully new appointment, clear pending
            $(document).on('click', '.sbs-add-more-service', function() {
                // Block if single-appointment mode is enabled
                if (yatoonData.multiApptEnabled === false) return;
                const MAX_APPOINTMENTS = 2;
                if (self.bookingCart.length >= MAX_APPOINTMENTS) {
                    // Show limit reached dialog
                    const $overlay = $(`
                        <div role="dialog" aria-modal="true" aria-labelledby="sbs-limit-title" aria-describedby="sbs-limit-description" style="position:fixed;inset:0;background:rgba(0,0,0,0.5);z-index:9999;display:flex;align-items:center;justify-content:center;padding:20px;">
                            <div style="background:#fff;border-radius:16px;padding:28px 24px;max-width:360px;width:100%;text-align:center;box-shadow:0 20px 60px rgba(0,0,0,0.3);">
                                <div style="font-size:36px;margin-bottom:12px;">!</div>
                                <h3 id="sbs-limit-title" style="margin:0 0 8px;font-size:18px;font-weight:700;color:#111;">${__('Maximum 2 Appointments')}</h3>
                                <p id="sbs-limit-description" style="color:#6b7280;font-size:14px;margin:0 0 20px;line-height:1.5;">${__('You can book up to 2 appointments at a time. Please complete your current booking first, then book again for more.')}</p>
                                <button type="button" id="sbs-limit-ok" style="background:#ec4899;color:#fff;border:none;border-radius:8px;padding:12px 32px;font-size:15px;font-weight:600;cursor:pointer;width:100%;">${__('Got it')}</button>
                            </div>
                        </div>`);
                    $('body').append($overlay);
                    let release = function() {};
                    const close = function() { $overlay.remove(); release(); };
                    release = ysFocusTrap($overlay, close);
                    $overlay.on('click', '#sbs-limit-ok', close);
                    return;
                }
                self.pendingServices  = [];
                self._enterServiceSelection(null, true);
            });
            
            // FIX: Summary remove (X) buttons in sidebar
            $(document).on('click', '.sbs-summary-remove-btn', function() {
                const action = $(this).data('remove');
                self._handleSummaryRemove(action);
            });
            
            // Cart item remove/edit - with confirmation dialog
            $(document).on('click', '.sbs-cart-remove', function() {
                const index = parseInt($(this).data('index'));
                self._confirmRemove(index, false);
            });
            $(document).on('click', '.sbs-cart-empty-action', function() {
                self.goToStep(self.selectedService || (self.pendingServices || []).length ? 4 : 1);
            });
            $(document).on('click', '.sbs-cart-edit', function() {
                const index = parseInt($(this).data('index'));
                self.editCartItem(index);
            });
            $(document).on('click', '#sbs-sidebar-edit-cart', function() {
                if (self.bookingCart.length > 0) self.goToStep(5);
            });

            $(document).on('change', '#sbs-design-reference', function() {
                const input = this;
                const file = this.files && this.files[0] ? this.files[0] : null;
                const $preview = $('#sbs-design-preview').empty();
                self.designUploadAttachmentId = 0;
                self.designUploadToken = '';
                self.designUploadInProgress = false;
                self.designUploadImageUrl = '';
                self.designUploadFileName = file ? String(file.name || '') : '';
                if (!file) {
                    $preview.hide();
                    return;
                }
                if (!/^image\//.test(file.type || '')) {
                    self._showToast(__('Please choose an image file for the design reference.'), 'error');
                    this.value = '';
                    $preview.hide();
                    return;
                }
                if (file.size > 10 * 1024 * 1024) {
                    self._showToast(__('Please choose a design image smaller than 10 MB.'), 'error');
                    this.value = '';
                    $preview.hide();
                    return;
                }
                $preview.html(
                    '<img src="" alt="">' +
                    '<span class="yatoon-design-file-name" title="' + self._esc(file.name) + '">' + self._esc(file.name) + '</span>' +
                    '<span class="yatoon-design-upload-status is-uploading" role="status" aria-live="polite">' + self._esc(__('Uploading...')) + '</span>'
                ).show();
                const reader = new FileReader();
                reader.onload = function(e) {
                    $preview.find('img').attr('src', e.target.result);
                };
                reader.readAsDataURL(file);

                const ajaxUrl = (typeof yatoonData !== 'undefined' && (yatoonData.ajax_url || yatoonData.ajaxUrl))
                    ? (yatoonData.ajax_url || yatoonData.ajaxUrl)
                    : '';
                if (!ajaxUrl) {
                    $preview.find('.yatoon-design-upload-status')
                        .removeClass('is-uploading').addClass('is-error')
                        .text(__('Upload could not start. Choose the photo again.'));
                    return;
                }
                self.designUploadInProgress = true;
                const uploadData = new FormData();
                uploadData.append('action', 'yatoon_upload_design_reference');
                uploadData.append('nonce', yatoonData.nonce || '');
                uploadData.append('design_reference', file);
                // 4.6.1: tell the server which service/options this photo is
                // for so it can verify they actually accept reference photos.
                const designServiceId = (self.selectedService && self.selectedService.id) ? self.selectedService.id : 0;
                if (designServiceId) {
                    uploadData.append('service_id', designServiceId);
                }
                (self.selectedOptions || []).forEach(function (option) {
                    if (option && option.id) {
                        uploadData.append('option_ids[]', option.id);
                    }
                });
                $.ajax({
                    url: ajaxUrl,
                    type: 'POST',
                    data: uploadData,
                    processData: false,
                    contentType: false,
                    timeout: 45000
                }).done(function(resp) {
                    if (input.files && input.files[0] !== file) return;
                    self.designUploadInProgress = false;
                    if (resp && resp.success && resp.data && resp.data.design_attachment_id) {
                        self.designUploadAttachmentId = parseInt(resp.data.design_attachment_id, 10) || 0;
                        self.designUploadToken = String(resp.data.design_upload_token || '');
                        self.designUploadImageUrl = String(resp.data.design_image_url || '');
                        $preview.find('.yatoon-design-upload-status')
                            .removeClass('is-uploading is-error').addClass('is-success')
                            .text(__('Uploaded'));
                        return;
                    }
                    const message = resp && resp.data && resp.data.message
                        ? resp.data.message
                        : __('Upload failed. Choose the photo again to retry.');
                    $preview.find('.yatoon-design-upload-status')
                        .removeClass('is-uploading').addClass('is-error')
                        .text(message);
                }).fail(function() {
                    if (input.files && input.files[0] !== file) return;
                    self.designUploadInProgress = false;
                    $preview.find('.yatoon-design-upload-status')
                        .removeClass('is-uploading').addClass('is-error')
                        .text(__('Upload failed. Choose the photo again to retry.'));
                });
            });

            // Form submission
            $(document).on('submit', '#sbs-customer-form', function(e) {
                e.preventDefault();
                self.submitBooking();
            });
            $(document).on('click', '.sbs-btn-submit', function(e) {
                e.preventDefault();
                self._requestCustomerFormSubmit();
            });

            $(document).on('click', '.sbs-btn-new-booking', function() {
                self.reset();
            });

            $(document).on('click', '.sbs-success-book-again', function() {
                const bookUrl = (window.yatoonData && yatoonData.bookNewUrl) ? yatoonData.bookNewUrl : '';
                if (bookUrl) {
                    window.location.href = bookUrl;
                    return;
                }
                self.reset();
                self._scrollToFormTop();
            });
        }
    }

    // Feature chunks extend this prototype after the core has loaded. Keeping
    // the constructor global also lets a loaded chunk patch an existing form
    // instance without reinitializing the booking flow.
    window.YatoonBookingHelpers = {ysSiteNow,ysSiteOffsetMin,ysFormatMoney,ysPriceVaries,ysSelectionPriceVaries,ysMoneyFrom,ysCalcDeposit,validateBookingPhone,validateUSPhone,showFieldError,showPhoneError,validateCustomerName,validateCustomerEmail,ysFocusTrap};
    window.YatoonSquareBookingForm = SquareBookingForm;

    // 4.8.5: the booking form's methods are split across frontend.js,
    // frontend-flow.js and frontend-cart.js; frontend-boot.js starts the form
    // once every part has loaded. Feature files add methods with this helper so
    // they behave exactly like methods written inside the class.
    window.YatoonDefineMethods = function (Target, methods) {
        Object.getOwnPropertyNames(methods).forEach(function (name) {
            Object.defineProperty(Target.prototype, name, { value: methods[name], writable: true, configurable: true, enumerable: false });
        });
    };

    // 4.8.5: methods used only after the customer leaves step 1. Production
    // builds move them into frontend-steps.min.js (generated by the build),
    // which loads together with the step-2 styles and during idle time after
    // the page loads. Until it arrives, each name below is a stub that loads
    // the file and then replays the call. SCRIPT_DEBUG loads them eagerly.
    // Only add a method here if no caller uses its return value.
    window.YatoonLazyMethods = { steps: [
        '_addGuestTogether',
        '_announceTimesStatus',
        '_applyConfirmBtn',
        '_backFromTimeToStaff',
        '_commitSelectedStaff',
        '_confirmDrawerRemoval',
        '_confirmRemove',
        '_editPendingService',
        '_enterServiceSelection',
        '_fetchStaffForService',
        '_focusStepHeading',
        '_handleSummaryRemove',
        '_promptGuestName',
        '_refreshServerPriceQuote',
        '_removePendingService',
        '_renderGuestContactFields',
        '_renderLoadError',
        '_renderServerPriceQuote',
        '_renderSuccessBookingSummary',
        '_renderSummaryTax',
        '_requestCustomerFormSubmit',
        '_showGuestPickBanner',
        '_showGuestReviewScreen',
        '_showMeBanner',
        '_showPendingServicesSummary',
        '_updateLegalBoxes',
        'addToCart',
        'editCartItem',
        'loadAvailableTimes',
        'removeFromCart',
        'reset',
        'submitBooking',
        'updateSummaryForCheckout'
    ] };
    window.YatoonLazyMethods.steps.forEach(function (name) {
        if (Object.prototype.hasOwnProperty.call(SquareBookingForm.prototype, name)) return;
        const stub = function () {
            const self = this, args = arguments;
            self._loadFeatureChunk('steps').then(function () {
                const real = SquareBookingForm.prototype[name];
                if (typeof real === 'function' && !real._yatoonLazyStub) real.apply(self, args);
            }).catch(function (error) {
                if (typeof self._showToast === 'function') self._showToast(error && error.message ? error.message : __('A booking component could not be loaded. Check your connection and try again.'), 'error');
            });
        };
        stub._yatoonLazyStub = true;
        Object.defineProperty(SquareBookingForm.prototype, name, { value: stub, writable: true, configurable: true, enumerable: false });
    });
    // True while the step methods have not loaded yet.
    window.YatoonLazyMethods.pending = function (chunk) {
        return (window.YatoonLazyMethods[chunk] || []).some(function (name) {
            const fn = SquareBookingForm.prototype[name];
            return typeof fn === 'function' && fn._yatoonLazyStub === true;
        });
    };
})(jQuery);

})();
