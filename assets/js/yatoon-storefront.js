/** Token-bound purchases survive refresh, redirects and uncertain network results. */
(function () {
    'use strict';
    var tr = function (message) { return window.wp && window.wp.i18n ? window.wp.i18n.__(message, 'yatoon-booking-system') : message; };
    document.querySelectorAll('.yatoon-storefront').forEach(function (node) {
        if (node.dataset.bound === '1') return;
        node.dataset.bound = '1';
        var modal = node.querySelector('.yatoon-storefront-modal');
        var form = node.querySelector('.ys-purchase-form');
        var fields = node.querySelector('.ys-contact-fields');
        var status = node.querySelector('.ys-status');
        var submit = node.querySelector('.ys-submit');
        var check = node.querySelector('.ys-check-status');
        var title = node.querySelector('.ys-modal-title');
        var summary = node.querySelector('.ys-modal-summary');
        // The key deliberately excludes redirect parameters; no customer/card data is stored.
        var pageUrl = new URL(window.location.href);
        ['payment_intent', 'payment_intent_client_secret', 'redirect_status', 'yatoon_purchase'].forEach(function (key) { pageUrl.searchParams.delete(key); });
        var storageKey = 'yatoon-purchase-v2:' + pageUrl.pathname + pageUrl.search;
        var attempt = null, current = null, opener = null, busy = false;
        try { attempt = JSON.parse(window.sessionStorage.getItem(storageKey) || 'null'); } catch (e) { /* Storage can be disabled. */ }
        var stripe = null, elements = null;
        if (node.dataset.stripe === '1' && node.dataset.pk && window.Stripe) {
            try {
                stripe = window.Stripe(node.dataset.pk);
                elements = stripe.elements({mode: 'payment', amount: 1000, currency: (attempt && attempt.currency || node.dataset.currency || 'usd').toLowerCase()});
                var payment = elements.create('payment');
                payment.mount(node.querySelector('.ys-payment-element'));
                payment.on('change', function (e) { node.querySelector('.ys-card-error').textContent = e.error ? e.error.message : ''; });
            } catch (e) { stripe = null; elements = null; }
        }
        function persist() {
            try {
                if (attempt) window.sessionStorage.setItem(storageKey, JSON.stringify(attempt));
                else window.sessionStorage.removeItem(storageKey);
                return !attempt || window.sessionStorage.getItem(storageKey) === JSON.stringify(attempt);
            } catch (e) { return false; }
        }
        function randomHex(bytes) {
            if (!window.crypto || !window.crypto.getRandomValues) throw new Error(tr('Secure checkout is unavailable in this browser. Please contact the salon.'));
            return Array.from(window.crypto.getRandomValues(new Uint8Array(bytes))).map(function (b) { return b.toString(16).padStart(2, '0'); }).join('');
        }
        function say(message, error) {
            status.textContent = message + (attempt ? '\n' + tr('Reference:') + ' ' + attempt.reference : '');
            status.className = 'ys-status ' + (error ? 'ys-error' : '');
        }
        async function post(action, data) {
            var body = new FormData();
            body.append('action', action); body.append('nonce', node.dataset.nonce);
            body.append('yatoon_booking_language', node.dataset.language || '');
            Object.keys(data).forEach(function (key) { body.append(key, data[key]); });
            var controller = typeof AbortController !== 'undefined' ? new AbortController() : null;
            var timer = controller ? setTimeout(function () { controller.abort(); }, 25000) : null;
            try {
                var response = await fetch(node.dataset.ajax, {method: 'POST', body: body, credentials: 'same-origin', signal: controller ? controller.signal : undefined});
                var result = await response.json();
                if (!result || !result.success) {
                    var failure = new Error(result && result.data && result.data.message || tr('This purchase could not be verified. Check its status or contact the salon.'));
                    failure.code = result && result.data && result.data.error_code;
                    throw failure;
                }
                return result.data;
            } finally { if (timer) clearTimeout(timer); }
        }
        function credentials() { return {purchase_reference: attempt.reference, purchase_token: attempt.token}; }
        function display(result) {
            attempt.state = result.state; persist();
            var terminal = ['active', 'manual', 'refunded', 'canceled'].indexOf(result.state) >= 0;
            var pending = result.state === 'payment_processing';
            fields.hidden = terminal || pending;
            submit.hidden = terminal || pending;
            check.hidden = terminal;
            if (result.state === 'active') {
                say(tr('Payment received. Your purchase is active.')); status.className = 'ys-status ys-success';
            } else if (pending) {
                say(tr('Your payment is processing. You do not need to pay again. Check its status later.'));
            } else if (result.state === 'manual') {
                say(tr('Request received. The salon will contact you to arrange payment.'));
            } else if (result.state === 'refunded' || result.state === 'canceled') {
                say(tr('This payment is refunded or canceled. Contact the salon if you need help.'));
            } else { say(result.message || tr('Review this purchase before continuing.')); }
        }
        async function refresh() {
            if (!attempt || busy) return;
            busy = true; check.disabled = true; submit.disabled = true;
            try { display(await post('yatoon_growth_purchase_status', credentials())); }
            catch (e) { say(e.message || tr('Status is unavailable. Keep your reference and do not start another payment.'), true); }
            finally { busy = false; check.disabled = false; submit.disabled = false; }
        }
        function open(card, button) {
            opener = button || document.activeElement;
            if (card && attempt && ['active', 'manual', 'refunded', 'canceled'].indexOf(attempt.state) >= 0) { attempt = null; persist(); }
            if (card) current = {type: card.dataset.type, id: card.dataset.id, amount: card.dataset.amount, currency: node.dataset.currency, label: card.querySelector('h4').textContent.trim()};
            if (attempt) current = {type: attempt.type, id: attempt.id, amount: attempt.amount, currency: attempt.currency, label: attempt.label || tr('Review your purchase')};
            title.textContent = attempt ? tr('Review your purchase') : current.label;
            summary.textContent = attempt ? (attempt.label || '') + ' · ' + (attempt.summary || '') : (card ? card.querySelector('.ys-meta').textContent.trim() : '');
            fields.hidden = false; submit.hidden = false; check.hidden = !attempt;
            modal.hidden = false;
            if (elements && current && Number(current.amount) > 0) elements.update({amount: Number(current.amount)});
            if (attempt) refresh(); else say('');
            node.querySelector('.ys-modal-close').focus();
        }
        function close() { modal.hidden = true; if (opener && opener.focus) opener.focus(); }
        node.querySelectorAll('.ys-buy-btn').forEach(function (button) { button.addEventListener('click', function () { open(button.closest('.yatoon-storefront-card'), button); }); });
        node.querySelector('.ys-modal-close').addEventListener('click', close);
        modal.addEventListener('click', function (event) { if (event.target === modal) close(); });
        modal.addEventListener('keydown', function (event) {
            if (event.key === 'Escape') { event.preventDefault(); close(); }
            if (event.key === 'Tab') {
                var focusable = Array.from(modal.querySelectorAll('button,input,a[href],select,textarea,[tabindex="0"]')).filter(function (el) { return !el.disabled && !el.hidden && el.getClientRects().length; });
                var first = focusable[0], last = focusable[focusable.length - 1];
                if (event.shiftKey && document.activeElement === first) { event.preventDefault(); last.focus(); }
                else if (!event.shiftKey && document.activeElement === last) { event.preventDefault(); first.focus(); }
            }
        });
        check.addEventListener('click', refresh);
        form.addEventListener('submit', async function (event) {
            event.preventDefault(); if (busy) return;
            busy = true; submit.disabled = true; check.disabled = true;
            try {
                if (!attempt) {
                    if (!current) throw new Error(tr('Choose a package or membership first.'));
                    attempt = {reference: 'YP-' + randomHex(16).toUpperCase(), token: randomHex(32), type: current.type, id: current.id, amount: current.amount, currency: current.currency, label: current.label, summary: summary.textContent, state: 'prepared'};
                    if (!persist()) { attempt = null; throw new Error(tr('Your browser could not save purchase recovery. Enable session storage or contact the salon.')); }
                }
                var data = credentials();
                data.item_type = attempt.type; data.item_id = attempt.id;
                data.expected_amount = attempt.amount; data.expected_currency = attempt.currency;
                data.customer_name = form.customer_name.value; data.customer_email = form.customer_email.value; data.customer_phone = form.customer_phone.value;
                say(tr('Checking your purchase...'));
                var result = await post('yatoon_growth_create_purchase', data);
                display(result);
                if (result.mode !== 'stripe' || result.state !== 'awaiting_payment') return;
                if (!stripe || !elements || !result.client_secret) throw new Error(tr('Payment could not be opened. Keep your reference and contact the salon.'));
                elements.update({amount: result.amount});
                say(tr('Confirming payment...'));
                var submitted = await elements.submit();
                if (submitted && submitted.error) throw new Error(submitted.error.message);
                var returnUrl = new URL(pageUrl.toString());
                returnUrl.searchParams.set('yatoon_purchase', attempt.reference);
                attempt.state = 'checking_payment'; persist();
                var paid = await stripe.confirmPayment({elements: elements, clientSecret: result.client_secret, confirmParams: {return_url: returnUrl.toString(), payment_method_data: {billing_details: {name: form.customer_name.value, email: form.customer_email.value}}}, redirect: 'if_required'});
                if (paid && paid.error) throw new Error(paid.error.message);
                say(tr('Checking payment status...'));
                display(await post('yatoon_growth_confirm_purchase', credentials()));
            } catch (e) {
                // This server response is only emitted before a purchase or
                // provider request exists. A reload must show a fresh quote.
                if (e && e.code === 'purchase_quote_changed') { attempt = null; persist(); fields.hidden = true; submit.hidden = true; }
                say((e && e.message) || tr('Status is unavailable. Keep your reference and do not start another payment.'), true);
                check.hidden = !attempt;
                if (attempt && attempt.state === 'checking_payment') { fields.hidden = true; submit.hidden = true; }
            } finally { busy = false; submit.disabled = false; check.disabled = false; }
        });
        if (attempt) {
            current = {type: attempt.type, id: attempt.id, amount: attempt.amount, currency: attempt.currency, label: tr('Review your purchase')};
            open(null, null);
        }
        // Remove provider bearer credentials from the address bar after returning.
        if (window.history && window.history.replaceState && /payment_intent_client_secret=/.test(window.location.search)) window.history.replaceState(null, '', pageUrl.toString());
    });
})();
