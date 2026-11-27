/*!
 * Yatoon AI Concierge - the self-service chat window.
 *
 * The split of responsibility here is deliberate and worth stating once:
 *
 *   The model understands.      (yatoon_ai_concierge, one round trip per message)
 *   This file orchestrates.     (which question to ask, which chips to show)
 *   The existing endpoints act. (availability, booking, cancel, reschedule, waitlist)
 *
 * Nothing is booked until the customer taps Confirm on a summary card, and the
 * confirm step posts to yatoon_create_booking with exactly the payload the
 * five-step wizard posts - same nonce, same honeypot, same client_reference.
 * That is why the chat window gets real conflict checking, the dedupe lock and
 * the confirmation email/SMS without reimplementing any of it.
 */
(function () {
    'use strict';

    var CFG = window.yatoonConcierge;
    if (!CFG || !CFG.ajaxUrl) { return; }

    var T = CFG.i18n || {};
    var $panel, $log, $form, $input, $launcher, $consent, $consentBox, $consentError;
    var $restart, $minimize, $hideChat, $hideDialog, $hideDismiss, $hideConfirmButton;
    var sending = false;
    var turnToken = 0;
    var panelHideTimer = null;
    var hideDialogOpener = null;
    var STORAGE_KEY = 'yatoon_concierge_session_v6';
    var STORAGE_TTL = 4 * 60 * 60 * 1000;

    /* ------------------------------------------------------------------
     * Conversation state
     * ------------------------------------------------------------------ */

    var state = null;

    function freshState() {
        return {
            mode: 'book',
            draft: {
                // service_id/option_ids/staff_id describe only the line being
                // built right now. Everything already agreed lives in cart, so
                // one visit can hold several services - and, through
                // guest_label, several people. Before 4756 there was no cart:
                // a second service could only overwrite the first, which is why
                // the assistant used to answer "would you like to switch?".
                service_id: null, option_ids: [], staff_id: null,
                cart: [], cart_done: false, extras_asked: false, awaiting_service: false, guest_label: 'Me',
                date: null, time: null, start_at: null, time_pref: null,
                name: null, phone: null, email: null
            },
            history: [],
            availableTimes: [],
            selectedStaffMap: null,
            summary: {},
            currentServiceName: '',
            // Set while one chosen service is on its way to several people at
            // once ("the same pedicure for both of us"). commitLine() banks one
            // line per name in it and clears it.
            applyToGuests: null,
            // Optional add-ons are reviewed once per service. This prevents a
            // required-only option flow from silently skipping nail art and
            // other optional upgrades.
            optionsReviewed: false,
            lastTurn: null,
            // Filled from an AJAX turn response when the visitor already has a
            // verified customer session, so they do not retype what is on file.
            knownCustomer: null,
            // The booking endpoint rejects a submit that arrives sooner than
            // yatoon_min_submit_seconds after the form was drawn. A chat turn
            // always takes longer than that, but the field still has to be sent.
            renderedAt: Math.floor(Date.now() / 1000),
            reference: 'YB-' + randomRef(12),
            manage: { stage: null, identifier: '', bookings: [], activeId: null, activeDate: null }
        };
    }

    function randomRef(len) {
        var chars = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789';
        var crypto = window.crypto || window.msCrypto;
        var out = '';
        var i;
        if (crypto && crypto.getRandomValues) {
            var bytes = new Uint8Array(len);
            crypto.getRandomValues(bytes);
            for (i = 0; i < len; i++) { out += chars[bytes[i] % chars.length]; }
            return out;
        }
        // The reference only has to be unique enough for the server's dedupe
        // lookup; it is not a secret. Never let a missing crypto API stop the
        // widget from opening.
        for (i = 0; i < len; i++) { out += chars[Math.floor(Math.random() * chars.length)]; }
        return out;
    }

    /* Keep one conversation alive while the customer moves between pages in
     * this browser tab. sessionStorage intentionally disappears when the tab
     * closes, so contact details are not left on the device indefinitely. */
    function persistState() {
        if (!state) { return; }
        try {
            sessionStorage.setItem(STORAGE_KEY, JSON.stringify({
                version: 6,
                savedAt: Date.now(),
                lang: CFG.language || '',
                state: state,
                input: $input ? $input.value : '',
                consent: !!($consentBox && $consentBox.checked),
            }));
        } catch (error) { /* Storage can be disabled; chat still works in-page. */ }
    }

    function restoreState() {
        try {
            var saved = JSON.parse(sessionStorage.getItem(STORAGE_KEY) || 'null');
            if (!saved || saved.version !== 6 || !saved.state || !saved.savedAt || Date.now() - saved.savedAt > STORAGE_TTL
                || (saved.lang || '') !== (CFG.language || '')) {
                sessionStorage.removeItem(STORAGE_KEY);
                return null;
            }
            return saved;
        } catch (error) {
            return null;
        }
    }

    function clearSavedConversation() {
        try { sessionStorage.removeItem(STORAGE_KEY); } catch (error) { /* no-op */ }
    }

    /* ------------------------------------------------------------------
     * Transport
     * ------------------------------------------------------------------ */

    // A page served from a full-page cache can be older than WordPress nonces
    // last (about a day). A request refused with the standard "-1" nonce
    // failure fetches fresh tokens once and is sent again.
    var tokenRefresh = null;
    function refreshTokens() {
        if (!tokenRefresh) {
            tokenRefresh = fetch(CFG.ajaxUrl, {
                method: 'POST',
                credentials: 'same-origin',
                headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
                body: 'action=yatoon_concierge_tokens&page_id=' + encodeURIComponent(CFG.pageId || 0)
            }).then(function (response) {
                return response.json();
            }).then(function (result) {
                if (!result || !result.success || !result.data || !result.data.nonce) {
                    throw new Error('token_refresh_failed');
                }
                CFG.nonce = result.data.nonce;
                if (result.data.portalNonce) { CFG.portalNonce = result.data.portalNonce; }
                if (result.data.pageToken) { CFG.pageToken = result.data.pageToken; }
                tokenRefresh = null;
            }).catch(function (error) {
                tokenRefresh = null;
                throw error;
            });
        }
        return tokenRefresh;
    }

    function post(action, data, nonceKey, retried) {
        var fields = data; // `data` is reused for the parsed response below.
        var body = new URLSearchParams();
        body.append('action', action);
        body.append('nonce', nonceKey === 'portal' ? CFG.portalNonce : CFG.nonce);
        // Send the customer's chosen language so server messages come back in it.
        if (CFG.language) { body.append('yatoon_booking_language', CFG.language); }
        Object.keys(data || {}).forEach(function (key) {
            var value = data[key];
            if (Array.isArray(value)) {
                value.forEach(function (item) { body.append(key + '[]', item); });
            } else if (value !== null && value !== undefined) {
                body.append(key, value);
            }
        });
        return fetch(CFG.ajaxUrl, {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
            body: body.toString()
        }).then(function (response) {
            // WordPress nonce failures and PHP warnings sometimes return plain
            // text/HTML instead of JSON. Do not leave the customer staring at a
            // dead button; turn that response into a normal rejected request so
            // every caller can restore its controls and offer a retry.
            return response.text().then(function (raw) {
                if (!retried && response.status === 403 && String(raw).trim() === '-1') {
                    return refreshTokens().then(function () {
                        if (fields && 'page_token' in fields) { fields.page_token = CFG.pageToken || ''; }
                        return post(action, fields, nonceKey, true);
                    });
                }
                var data = null;
                try { data = raw ? JSON.parse(raw) : null; } catch (error) {
                    var parseError = new Error('invalid_response');
                    parseError.httpStatus = response.status;
                    throw parseError;
                }
                if (!response.ok) {
                    var httpError = new Error((data && data.data && data.data.message) || 'request_failed');
                    httpError.httpStatus = response.status;
                    httpError.response = data;
                    throw httpError;
                }
                return data;
            });
        });
    }

    /* The consent receipt is single-use and expires in 15 minutes, so every
     * message that reaches the provider mints a fresh one. */
    function withConsent() {
        return post('yatoon_ai_consent_receipt', { agreed: '1' }).then(function (response) {
            var receipt = response && response.success && response.data ? response.data.receipt : '';
            if (!receipt) { throw new Error('consent'); }
            return receipt;
        });
    }

    /* ------------------------------------------------------------------
     * Rendering primitives
     * ------------------------------------------------------------------ */

    function el(tag, className, text) {
        var node = document.createElement(tag);
        if (className) { node.className = className; }
        if (text !== undefined && text !== null) { node.textContent = text; }
        return node;
    }

    function scrollDown() {
        window.requestAnimationFrame(function () { $log.scrollTop = $log.scrollHeight; });
    }

    /* Turn a bare URL or domain the assistant mentions ("yoursite.com/giftcard")
     * into a real, clickable link that opens in a new tab. Built as DOM text
     * nodes and <a> elements rather than innerHTML, so this can never turn
     * anything the model says into executable markup - only the exact
     * substring that already looks like a URL becomes a link, and only when
     * it resolves to a plain http/https address. */
    var URL_PATTERN = /(https?:\/\/[^\s<>"')\]]+)|((?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}(?:\/[^\s<>"'()\]]*)?)/gi;

    function urlToHref(candidate) {
        return /^https?:\/\//i.test(candidate) ? candidate : ('https://' + candidate);
    }

    function isLinkableHref(href) {
        try {
            var parsed = new URL(href);
            return parsed.protocol === 'http:' || parsed.protocol === 'https:';
        } catch (e) {
            return false;
        }
    }

    function linkify(text) {
        var frag = document.createDocumentFragment();
        var str = String(text === undefined || text === null ? '' : text);
        var lastIndex = 0;
        var match;
        URL_PATTERN.lastIndex = 0;
        while ((match = URL_PATTERN.exec(str)) !== null) {
            var raw = match[0];
            // Sentence punctuation right after a URL ("...giftcard.") is part of
            // the sentence, not the link.
            var clipped = raw.replace(/[.,;:!?)\]'"]+$/, '');
            var trailing = raw.slice(clipped.length);
            if (match.index > lastIndex) {
                frag.appendChild(document.createTextNode(str.slice(lastIndex, match.index)));
            }
            var href = urlToHref(clipped);
            if (clipped.length > 3 && isLinkableHref(href)) {
                var link = document.createElement('a');
                link.href = href;
                link.textContent = clipped;
                link.target = '_blank';
                link.rel = 'noopener noreferrer nofollow';
                link.className = 'ycc-link-inline';
                frag.appendChild(link);
            } else {
                frag.appendChild(document.createTextNode(clipped));
            }
            if (trailing) { frag.appendChild(document.createTextNode(trailing)); }
            lastIndex = match.index + raw.length;
            URL_PATTERN.lastIndex = lastIndex;
        }
        if (lastIndex < str.length) {
            frag.appendChild(document.createTextNode(str.slice(lastIndex)));
        }
        return frag;
    }

    function bubble(text, who) {
        var row = el('div', 'ycc-row ycc-row-' + who);
        var node = el('div', 'ycc-bubble ycc-bubble-' + who);
        if (who === 'bot') {
            node.appendChild(linkify(text));
        } else {
            node.textContent = text;
        }
        row.appendChild(node);
        $log.appendChild(row);
        scrollDown();
        return row;
    }

    function say(text) {
        state.history.push({ role: 'assistant', text: text });
        persistState();
        return bubble(text, 'bot');
    }

    function hear(text) {
        state.history.push({ role: 'user', text: text });
        persistState();
        return bubble(text, 'me');
    }

    function typing() {
        var row = el('div', 'ycc-row ycc-row-bot ycc-typing-row');
        var dots = el('div', 'ycc-bubble ycc-bubble-bot ycc-typing');
        dots.innerHTML = '<span></span><span></span><span></span>';
        dots.setAttribute('aria-label', T.thinking || 'Checking');
        row.appendChild(dots);
        $log.appendChild(row);
        scrollDown();
        return row;
    }

    function clearWidgets() {
        Array.prototype.slice.call($log.querySelectorAll('.ycc-widget')).forEach(function (node) {
            node.parentNode.removeChild(node);
        });
    }

    function widget() {
        clearWidgets();
        var box = el('div', 'ycc-widget');
        $log.appendChild(box);
        scrollDown();
        return box;
    }

    function chipRow(box, items, onPick) {
        var row = el('div', 'ycc-chips');
        items.forEach(function (item) {
            var chip = el('button', item.selected ? 'ycc-chip ycc-chip-selected' : 'ycc-chip');
            chip.type = 'button';
            chip.appendChild(el('span', 'ycc-chip-label', item.label));
            if (item.meta) { chip.appendChild(el('small', 'ycc-chip-meta', item.meta)); }
            chip.addEventListener('click', function () { onPick(item); });
            row.appendChild(chip);
        });
        box.appendChild(row);
        return row;
    }

    function money(amount) {
        var value = parseFloat(amount) || 0;
        if (value <= 0) { return ''; }
        try {
            return new Intl.NumberFormat(undefined, { style: 'currency', currency: CFG.currency || 'USD' }).format(value);
        } catch (e) {
            return '$' + value.toFixed(2);
        }
    }

    /* ------------------------------------------------------------------
     * The turn loop
     * ------------------------------------------------------------------ */

    /* 4.9.0: contact details are collected with real inputs, and the AI provider
     * never sees an email address (it is redacted before the request leaves the
     * server). So when a customer fixes their email or phone by typing it into
     * the chat, the model could only answer "thanks for confirming" while the
     * booking still carried the old, misspelled address. Read the corrected
     * detail out of the message here, apply it to the booking, and show the
     * summary again. */
    var EMAIL_IN_TEXT = /[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i;

    function contactFromText(text) {
        var out = {};
        var mail = String(text || '').match(EMAIL_IN_TEXT);
        if (mail) { out.email = mail[0]; }
        var rest = String(text || '').replace(EMAIL_IN_TEXT, ' ');
        var phone = rest.match(/\+?\d[\d\s().\-]{8,}\d/);
        if (phone) {
            var digits = phone[0].replace(/\D/g, '');
            if (digits.length >= 10 && digits.length <= 15) { out.phone = phone[0].trim(); }
        }
        return (out.email || out.phone) ? out : null;
    }

    // "yes" / "that's right" after "Did you mean name@gmail.com?" -- the answer
    // contains no address, so without this the suggestion was never applied.
    var AFFIRM = /^(?:yes|yeah|yep|yup|ok|okay|sure|correct|right|please|exactly|是的?|对|對|好的?|可以|嗯|sí|si|vale|claro|dạ|vâng|ừ)(?:[\s.!,，。！]|$)/i;
    function isAffirmative(text) {
        var t = String(text || '').trim();
        return t.length <= 40 && AFFIRM.test(t);
    }

    function contactStageReached() {
        var d = state.draft || {};
        return !!(state.contactReview || (d.name && d.phone && d.email));
    }

    function applyContactEdit(edit) {
        if (edit.email) { state.draft.email = edit.email; }
        if (edit.phone) { state.draft.phone = edit.phone; }
        state.contactReview = false;
        state.contactSuggestion = null;
        persistState();
        say(T.contactUpdated || 'Thanks - I have updated your contact details.');
        clearWidgets();
        var d = state.draft;
        var phoneOk = d.phone && String(d.phone).indexOf('@') === -1 && String(d.phone).replace(/\D/g, '').length >= 10;
        if (d.name && phoneOk && EMAIL_IN_TEXT.test(String(d.email || ''))) { return showSummary(); }
        return askContact();
    }

    function sendMessage(text) {
        if (!text || sending) { return false; }
        // The consent box gates every typed message, including the ones this
        // window answers by itself. Those do not reach the AI provider, but
        // hear() puts them in the transcript and the transcript IS sent with
        // the next turn - so letting one through unticked leaked exactly what
        // the box is there to hold back.
        if (!$consentBox.checked) {
            $consent.classList.add('ycc-consent-flash');
            if ($consentError) {
                $consentError.textContent = T.consentNeeded;
                $consentError.hidden = false;
            }
            $input.value = text;
            $consentBox.focus();
            persistState();
            window.setTimeout(function () { $consent.classList.remove('ycc-consent-flash'); }, 1600);
            return false;
        }

        if ($consentError) { $consentError.hidden = true; }

        var contactEdit = contactFromText(text);
        if (contactEdit && contactStageReached()) {
            hear(text);
            clearWidgets();
            applyContactEdit(contactEdit);
            return true;
        }

        if (state.contactSuggestion && isAffirmative(text)) {
            hear(text);
            clearWidgets();
            applyContactEdit({ email: state.contactSuggestion });
            return true;
        }

        var localServiceQuery = additionalServiceQuery(text);
        if (localServiceQuery !== null) {
            hear(text);
            beginAdditionalService(localServiceQuery.query, localServiceQuery.guests);
            return true;
        }

        hear(text);
        clearWidgets();
        var pending = typing();
        sending = true;
        var myTurn = ++turnToken;
        // Ends the turn exactly once. Promise.prototype.finally is ES2018 and
        // this file is otherwise ES5; on a browser without it the old code threw
        // after setting sending = true, which killed the composer for good.
        var settled = false;
        function finishTurn() {
            if (settled) { return; }
            settled = true;
            if (myTurn === turnToken) { sending = false; }
            if (pending.parentNode) { pending.parentNode.removeChild(pending); }
        }

        withConsent().then(function (receipt) {
            return post('yatoon_ai_concierge', {
                ai_consent_receipt: receipt,
                page_id: CFG.pageId || 0,
                page_token: CFG.pageToken || '',
                message: text,
                state: JSON.stringify({ draft: state.draft, available_times: state.availableTimes }),
                history: JSON.stringify(state.history.slice(-8))
            });
        }).then(function (response) {
            finishTurn();
            // The customer pressed "start over" while this was in the air.
            if (myTurn !== turnToken) { return; }
            if (!response || !response.success || !response.data) {
                say((response && response.data && response.data.message) || T.networkError);
                return;
            }
            var data = response.data;
            var previousServiceId = state.draft && state.draft.service_id;
            state.draft = data.draft || state.draft;
            state.summary = data.summary || {};
            if (state.summary && state.summary.service) {
                state.currentServiceName = state.summary.service;
            }
            if (previousServiceId !== state.draft.service_id
                || data.reopen === 'service'
                || data.reopen === 'options'
                || data.need === 'options') {
                state.optionsReviewed = false;
            }
            if (data.customer) { state.knownCustomer = data.customer; }
            state.lastTurn = {
                intent: data.intent || '',
                need: data.need || 'none',
                services: data.services || [],
                service_choices: data.service_choices || data.services || [],
                quick_replies: data.quick_replies || [],
                handoff: !!data.handoff,
                resume_booking: !!data.resume_booking
            };
            persistState();
            say(data.reply);

            if (data.intent === 'manage' && CFG.canManage) { return startManage(); }
            if (data.intent === 'waitlist' && CFG.canWaitlist) { return startWaitlist(); }
            if (data.intent === 'faq') {
                return offerQuickReplies(data.quick_replies, !!data.handoff, !!data.resume_booking);
            }
            advance(data);
        }).catch(function (error) {
            finishTurn();
            if (myTurn !== turnToken) { return; }
            say(friendlyError(error));
        });
        return true;
    }

    /**
     * Never show the customer an internal error token. Anything the server
     * phrased for a human is passed through; everything else becomes the one
     * plain sentence.
     */
    function friendlyError(error) {
        if (!error) { return T.networkError; }
        if (error.message === 'consent') { return T.consentNeeded; }
        // Allowlist, not blocklist: only text the server wrote for a human is
        // shown. Anything else here is a browser or scripting error - "Failed to
        // fetch", "undefined is not an object" - which must never reach a
        // customer, and must never be pushed into the transcript the model reads.
        if (error.response && error.response.data && error.response.data.message) {
            return String(error.response.data.message);
        }
        return T.networkError;
    }

    function responseError(response) {
        var error = new Error((response && response.data && response.data.message) || 'request_failed');
        error.response = response || null;
        return error;
    }

    /* What the window can do, said once, as taps rather than instructions. */
    function starters() {
        var items = [{ label: T.startBook, act: 'book' }];
        if (CFG.canManage) { items.push({ label: T.startManage, act: 'manage' }); }
        if (CFG.canMessage) { items.push({ label: T.startMessage, act: 'message' }); }
        if (items.length < 2) { return; }
        var box = widget();
        chipRow(box, items, function (item) {
            clearWidgets();
            if (item.act === 'manage') { hear(item.label); return startManage(); }
            if (item.act === 'message') { hear(item.label); return startMessage(); }
            state.mode = 'book';
            hear(item.label);
            loadServiceChoices(false);
        });
    }

    /** Show real catalog choices immediately; no AI turn is needed for a tap. */
    function loadServiceChoices(preferOther, query) {
        var pending = typing();
        // Only what THIS person already has. "What else for Lily" should not be
        // steered away from a pedicure just because someone else in the visit
        // booked one.
        var guest = state.draft.guest_label || 'Me';
        var ownLines = (state.draft.cart || []).filter(function (line) {
            return (line.guest_label || 'Me') === guest;
        });
        post('yatoon_concierge_service_choices', {
            cart: JSON.stringify(ownLines),
            prefer_other: preferOther ? '1' : '',
            query: query || ''
        }).then(function (response) {
            if (pending.parentNode) { pending.parentNode.removeChild(pending); }
            if (!response || !response.success || !response.data) {
                say((response && response.data && response.data.message) || T.networkError);
                return;
            }
            askService(response.data.services || []);
        }).catch(function (error) {
            if (pending.parentNode) { pending.parentNode.removeChild(pending); }
            say(friendlyError(error));
        });
    }

    /**
     * Keep service additions deterministic. "Add pedicure" is a request for
     * the salon's Pedicure services, not permission for the AI to silently
     * select one and jump straight to its polish options.
     */
    /**
     * "...for Lily" - who the next service belongs to, lifted out of the
     * sentence the customer typed.
     *
     * This request never reaches the model (it is answered locally, with real
     * catalog choices), so anything this does not read is simply lost. It was
     * losing the person: "add Pedicure for lily" banked the pedicure under the
     * booker's own name.
     */
    /** Everyone already in this visit, in the order they joined it. */
    function guestsInVisit() {
        var guests = [];
        cartLines().forEach(function (line) {
            var label = line.guest_label || 'Me';
            if (guests.indexOf(label) === -1) { guests.push(label); }
        });
        return guests;
    }

    /** The spelling already in the visit wins, so "lily" and "Lily" are one person. */
    function knownGuestLabel(name) {
        var found = '';
        guestsInVisit().forEach(function (label) {
            if (!found && label.toLowerCase() === String(name).toLowerCase()) { found = label; }
        });
        return found;
    }

    function guestTargetsIn(text) {
        var match = /\bfor\s+([^.;!?]+)$/i.exec(String(text || '').replace(/\s+/g, ' ').trim());
        if (!match) { return []; }
        var phrase = match[1].trim().replace(/[,\s]+$/, '');
        var known = guestsInVisit();
        // "for both", "for all of us" - everyone already in the visit. Reading
        // this as a guest NAME is how a person called "Both" appeared on the
        // review card.
        if (/^(both|us|we|everyone|everybody|all of us|both of us|us both|the two of us|each of us|all)$/i.test(phrase)) {
            return known.length > 1 ? known.slice() : [];
        }
        var targets = [];
        phrase.split(/\s*(?:,|&|\band\b)\s*/i).forEach(function (part) {
            part = String(part || '').trim();
            if (!part) { return; }
            if (/^(me|myself|i|mine)$/i.test(part)) {
                if (targets.indexOf('Me') === -1) { targets.push('Me'); }
                return;
            }
            if (part.length < 2 || part.length > 40) { return; }
            // Title-case what we lift out of a sentence; a label the customer
            // typed into the "who is this for?" field is left as they wrote it.
            var label = knownGuestLabel(part)
                || part.replace(/\b[a-z]/g, function (letter) { return letter.toUpperCase(); });
            if (targets.indexOf(label) === -1) { targets.push(label); }
        });
        return targets;
    }

    function additionalServiceQuery(text) {
        if (!(state.draft.cart || []).length) { return null; }
        var raw = String(text || '').replace(/\s+/g, ' ').trim();
        var normalized = raw.toLowerCase();
        if (!/\b(add|another|more)\b/.test(normalized)) { return null; }
        if (!/\b(service|pedicure|manicure|gel|acrylic|dip|powder|nail|kid)\b/.test(normalized)) { return null; }
        var guests = guestTargetsIn(raw);
        normalized = normalized.replace(/^(?:please\s+)?(?:add|another|more)\s+/, '');
        // Everything from "for ..." onwards names the person, not the service.
        normalized = normalized.replace(/\bfor\s+.+$/, ' ');
        normalized = normalized.replace(/\b(?:service|for|me|myself|us|please)\b/g, ' ').replace(/\s+/g, ' ').trim();
        return { query: normalized, guests: guests };
    }

    function beginAdditionalService(query, guests) {
        guests = (guests && guests.length) ? guests.slice() : [];
        state.draft.cart_done = false;
        state.draft.extras_asked = false;
        state.draft.awaiting_service = true;
        state.draft.guest_label = guests[0] || 'Me';
        // One service, several people: banked once per person when it is done.
        state.applyToGuests = guests.length > 1 ? guests : null;
        state.draft.time = null;
        state.draft.start_at = null;
        state.availableTimes = [];
        state.selectedStaffMap = null;
        clearWidgets();
        persistState();
        loadServiceChoices(true, query || '');
    }

    /* The old Text Us form, moved inside the chat. Same endpoint, so these
     * still arrive on the Messages page with their AI reply drafts. */
    function startMessage() {
        var box = widget();
        box.appendChild(el('p', 'ycc-hint', T.messageTitle));
        var form = el('form', 'ycc-contact');
        var inputs = {};
        [
            { key: 'name', label: T.name, type: 'text' },
            { key: 'phone', label: T.phone, type: 'tel' }
        ].forEach(function (field) {
            var wrap = el('label', 'ycc-field');
            wrap.appendChild(el('span', 'ycc-field-label', field.label));
            var input = el('input', 'ycc-input');
            input.type = field.type;
            input.required = true;
            input.value = state.draft[field.key] || '';
            wrap.appendChild(input);
            form.appendChild(wrap);
            inputs[field.key] = input;
        });
        var wrapMsg = el('label', 'ycc-field');
        wrapMsg.appendChild(el('span', 'ycc-field-label', T.messageLabel));
        var body = el('textarea', 'ycc-textarea');
        body.required = true;
        body.rows = 4;
        wrapMsg.appendChild(body);
        form.appendChild(wrapMsg);

        var submit = el('button', 'ycc-primary', T.messageSend);
        submit.type = 'submit';
        form.appendChild(submit);
        var status = el('p', 'ycc-form-status');
        status.setAttribute('role', 'status');
        status.hidden = true;
        form.appendChild(status);

        function showStatus(text, isError) {
            status.textContent = text || '';
            status.classList.toggle('is-error', !!isError);
            status.hidden = !text;
        }

        form.addEventListener('submit', function (event) {
            event.preventDefault();
            var name = inputs.name.value.trim();
            var phone = inputs.phone.value.trim();
            var text = body.value.trim();
            if (!name || !phone || !text) { return; }
            submit.disabled = true;
            showStatus(T.sending || 'Sending…', false);
            post('yatoon_send_contact_message', { name: name, phone: phone, message: text })
                .then(function (response) {
                    if (response && response.success) {
                        clearWidgets();
                        say(T.messageDone);
                        return;
                    }
                    submit.disabled = false;
                    showStatus((response && response.data && response.data.message) || T.networkError, true);
                }).catch(function () {
                    submit.disabled = false;
                    showStatus(T.networkError, true);
                });
        });
        box.appendChild(form);
        inputs.name.focus();
    }

    function offerQuickReplies(replies, includeMessage, includeResume) {
        replies = replies || [];
        var items = replies.map(function (reply) { return { label: reply, act: 'reply' }; });
        if (includeResume && state.draft && state.draft.service_id) {
            items.push({ label: T.resumeBooking || T.continueBtn, act: 'resume' });
        }
        if (includeMessage && CFG.canMessage) {
            items.push({ label: T.startMessage, act: 'message' });
        }
        if (!items.length) { return; }
        var box = widget();
        chipRow(box, items, function (item) {
            if (item.act === 'message') { clearWidgets(); return startMessage(); }
            if (item.act === 'resume') { clearWidgets(); return step(); }
            sendMessage(item.label);
        });
    }

    /** Draw whatever the server says is still missing. */
    function advance(data) {
        if (state.draft.service_id && state.optionsReviewed !== true && data.need !== 'service') {
            return askOptions();
        }
        switch (data.need) {
            case 'service':  return askService(data.services);
            case 'options':  return askOptions();
            case 'staff':    return askStaff();
            case 'extras':   return askExtras();
            case 'date':     return askDate();
            case 'times':    return askTimes();
            case 'contact':  return askContact();
            case 'confirm':  return showSummary();
            default:         return offerQuickReplies(data.quick_replies);
        }
    }

    /**
     * An add-on sits on top of the service; anything else is the service in one
     * of its forms. There is no is_addon column - the booking form derives this
     * from the literal group name and so does the server's catalog, so the chat
     * checks the same two places and agrees with both.
     */
    function isAddonOption(option) {
        if (!option) { return false; }
        if (option.is_addon === true || option.is_addon === 1 || option.is_addon === '1') { return true; }
        var group = String(option.group_name || option.option_group_label || '').trim().toLowerCase();
        return group === 'add-on' || group === 'addon';
    }

    /** Every line of the visit: the ones already agreed, plus the one in hand. */
    function cartLines() {
        var lines = (state.draft.cart || []).slice();
        if (state.draft.service_id) {
            lines.push({
                service_id: state.draft.service_id,
                option_ids: (state.draft.option_ids || []).slice(),
                staff_id: state.draft.staff_id,
                guest_label: state.draft.guest_label || 'Me',
                current: true
            });
        }
        return lines;
    }

    /**
     * Bank the line in hand and start a fresh one.
     *
     * Mirrors commit_current_line() on the server so a visit built by tapping
     * ends up shaped exactly like one built by talking.
     */
    function commitLine(nextGuestLabel) {
        var draft = state.draft;
        if (!draft.service_id) { return; }
        // "The same pedicure for both of us" is one choice and two appointments.
        // It is banked as one line per person here, at the end, so everything
        // before this point stays a single ordinary question-and-answer.
        var targets = (state.applyToGuests && state.applyToGuests.length > 1)
            ? state.applyToGuests.slice()
            : [draft.guest_label || 'Me'];
        var banked = targets.map(function (guestLabel) {
            // Carry the line's own label with it. The next server turn refreshes
            // state.summary, but the list is drawn immediately after banking -
            // and state.summary is cleared below - so without a snapshot the
            // chip rendered as the bare word "Service" until a reply came back.
            var snapshot = summaryForLine({
                service_id: draft.service_id,
                option_ids: draft.option_ids || [],
                guest_label: guestLabel,
                current: true
            });
            return {
                service_id: draft.service_id,
                option_ids: (draft.option_ids || []).slice(),
                staff_id: draft.staff_id,
                guest_label: guestLabel,
                label: snapshot.name,
                meta: snapshot.meta,
                // Its own length and price travel with the line. Everything
                // drawn between AI turns - the running recap, the window the
                // calendar is asked for, the review total - reads these, and
                // the aggregate summary is cleared below.
                duration: snapshot.duration,
                price: snapshot.price,
                varies: snapshot.varies
            };
        });
        state.applyToGuests = null;
        draft.cart = (draft.cart || []).concat(banked);
        draft.service_id = null;
        draft.option_ids = [];
        draft.staff_id = null;
        // The visit got longer, so a slot picked for the shorter version of it
        // is no longer necessarily long enough.
        draft.time = null;
        draft.start_at = null;
        state.availableTimes = [];
        state.selectedStaffMap = null;
        state.optionsReviewed = false;
        state.pendingOptions = false;
        state.optionsEditGroup = null;
        state.summary = {};
        state.currentServiceName = '';
        if (nextGuestLabel) { draft.guest_label = nextGuestLabel; }
    }

    /** Re-derive the next step locally after a chip pick, without a model call. */
    function step() {
        var draft = state.draft;
        var askExtrasNow = !draft.cart_done && !draft.extras_asked;
        if (!draft.service_id) {
            if (!(draft.cart || []).length) { return askService(null); }
            // Mid-add: the question is which service, never which day.
            if (draft.awaiting_service) { return loadServiceChoices(true); }
            if (askExtrasNow) { return askExtras(); }
        } else {
            if (state.optionsReviewed !== true || state.pendingOptions) { return askOptions(); }
            // One technician cannot work on two people at the same time, and
            // guests in a visit are seated in parallel. So a line going to
            // several people is matched with whoever is free for each of them
            // rather than being offered a single professional that could then
            // never produce an available slot.
            if (draft.staff_id === null && state.applyToGuests && state.applyToGuests.length > 1) {
                draft.staff_id = 0;
                say(T.sharedStaffNote || 'Since this one is for more than one person, each of you will be matched with an available professional.');
            }
            if (draft.staff_id === null) { return askStaff(); }
            if (askExtrasNow) { return askExtras(); }
            // A guest's line can be added after the one-time extras question.
            // Bank it before dates/contact so it is present in both review and
            // services_json even without another AI response.
            commitLine();
        }
        if (!draft.date) { return askDate(); }
        if (!draft.start_at) { return askTimes(); }
        if (!draft.name || !draft.phone || !draft.email) { return askContact(); }
        return showSummary();
    }

    /**
     * The running list of what this visit holds, shown above the extras
     * question and on the review card. Tapping a line removes it - the only
     * way, before 4756, to get rid of something was to start the whole
     * conversation over.
     */
    function renderVisitLines(target, removable) {
        var lines = cartLines();
        if (!lines.length) { return; }
        var byGuest = [];
        lines.forEach(function (line) {
            var label = line.guest_label || 'Me';
            var bucket = null;
            byGuest.forEach(function (candidate) { if (candidate.guest === label) { bucket = candidate; } });
            if (!bucket) { bucket = { guest: label, lines: [] }; byGuest.push(bucket); }
            bucket.lines.push(line);
        });
        var several = byGuest.length > 1;
        target.appendChild(el('p', 'ycc-hint', removable
            ? (T.visitSoFar || 'This visit so far — tap anything to remove it:')
            : (T.visitRecap || 'Your visit so far:')));
        byGuest.forEach(function (bucket) {
            if (several) {
                target.appendChild(el('p', 'ycc-guest-name', bucket.guest === 'Me' ? (T.guestMe || 'You') : bucket.guest));
            }
            var items = bucket.lines.map(function (line) {
                var meta = summaryForLine(line);
                return {
                    label: meta.name,
                    meta: meta.meta,
                    id: line.service_id,
                    line: line,
                    selected: true
                };
            });
            var row = chipRow(target, items, function (item) {
                if (!removable) { return; }
                removeLine(item.line);
            });
            row.classList.add('ycc-visit-lines');
            if (!removable) { row.classList.add('ycc-visit-lines-static'); }
        });
        var label = totalsLabel(visitTotals());
        if (label) {
            target.appendChild(el('p', 'ycc-hint ycc-visit-total', T.total + ': ' + label));
        }
    }

    /** Name and one-line detail for a cart line, from the server's summary. */
    function summaryForLine(line) {
        var lines = (state.summary && state.summary.lines) || [];
        var match = null;
        lines.forEach(function (candidate) {
            if (!match && parseInt(candidate.service_id, 10) === parseInt(line.service_id, 10)
                && (candidate.guest || 'Me') === (line.guest_label || 'Me')) {
                match = candidate;
            }
        });
        // While the current line is being committed, the server summary may
        // still have the legacy single-line shape (or may not have a `lines`
        // snapshot yet). Use that authoritative current-line summary before
        // falling back to the generic label; otherwise the customer sees only
        // "Service" even though the selected service is known.
        var currentServiceName = state.currentServiceName || (state.summary && state.summary.service) || '';
        if (!match && line.current && currentServiceName) {
            match = {
                service: currentServiceName,
                options: state.summary.options || [],
                staff: state.summary.staff || '',
                duration: state.summary.duration || 0,
                // The line in hand has a price too - without it the running
                // total counted every banked line and then dropped the one the
                // customer had just chosen.
                price: state.summary.price || 0,
                varies: !!state.summary.varies
            };
        }
        if (!match) {
            // Banked lines carry their own label, length and price for exactly
            // this gap - the server puts them there when it validates the cart,
            // and commitLine() snapshots them when a line is banked locally.
            if (line.service_name || line.label) {
                return {
                    name: line.service_name || line.label,
                    meta: line.meta || '',
                    duration: parseInt(line.duration, 10) || 0,
                    price: parseFloat(line.price) || 0,
                    varies: !!line.varies
                };
            }
            return { name: T.service, meta: '', duration: 0, price: 0, varies: false };
        }
        var bits = [];
        if (match.options && match.options.length) { bits.push(match.options.join(', ')); }
        if (match.staff) { bits.push(match.staff); }
        if (match.duration) { bits.push(match.duration + ' ' + T.minutes); }
        return {
            name: match.service || T.service,
            meta: bits.join(' · '),
            duration: parseInt(match.duration, 10) || parseInt(line.duration, 10) || 0,
            price: (match.price === undefined || match.price === null) ? (parseFloat(line.price) || 0) : (parseFloat(match.price) || 0),
            varies: match.varies === undefined ? !!line.varies : !!match.varies
        };
    }

    /**
     * Totals for the whole visit, read off the lines themselves.
     *
     * Services for one person run back to back; different people are seated in
     * parallel, so the visit is as long as its busiest person. Price is simply
     * everything added up. Both used to be read only from the server's
     * aggregate summary, which commitLine() clears - which is why the review
     * card could show an empty total, and why the calendar was once asked for a
     * zero-minute window.
     */
    function visitTotals() {
        var perGuest = {};
        var price = 0;
        var varies = false;
        var minutes = 0;
        cartLines().forEach(function (line) {
            var facts = summaryForLine(line);
            var guest = line.guest_label || 'Me';
            perGuest[guest] = (perGuest[guest] || 0) + (facts.duration || 0);
            price += facts.price || 0;
            if (facts.varies) { varies = true; }
        });
        Object.keys(perGuest).forEach(function (guest) {
            if (perGuest[guest] > minutes) { minutes = perGuest[guest]; }
        });
        return { duration: minutes, price: price, varies: varies };
    }

    /** "$123.00 · 115 min", or just the part we actually know. */
    function totalsLabel(totals) {
        var amount = totals.varies
            ? (totals.price > 0 ? money(totals.price) + '+' : T.priceVaries)
            : money(totals.price);
        var bits = [];
        if (amount) { bits.push(amount); }
        if (totals.duration) { bits.push(totals.duration + ' ' + T.minutes); }
        return bits.join('  ·  ');
    }

    function removeLine(line) {
        var draft = state.draft;
        state.applyToGuests = null;
        if (line.current) {
            draft.service_id = null;
            draft.option_ids = [];
            draft.staff_id = null;
            state.currentServiceName = '';
        } else {
            var dropped = false;
            draft.cart = (draft.cart || []).filter(function (candidate) {
                if (dropped) { return true; }
                var same = parseInt(candidate.service_id, 10) === parseInt(line.service_id, 10)
                    && (candidate.guest_label || 'Me') === (line.guest_label || 'Me');
                if (same) { dropped = true; return false; }
                return true;
            });
        }
        draft.time = null;
        draft.start_at = null;
        state.availableTimes = [];
        state.optionsReviewed = false;
        state.pendingOptions = false;
        state.summary = {};
        clearWidgets();
        hear(T.removed || 'Remove that');
        if (!draft.service_id && !(draft.cart || []).length) {
            draft.cart_done = false;
            persistState();
            return askService(null);
        }
        draft.cart_done = false;
        persistState();
        askExtras();
    }

    /**
     * "Anything else?" - the rung the flow never had.
     *
     * Without it the assistant went from choosing a professional straight to
     * asking for a time, so a second service could only ever arrive as a
     * replacement for the first.
     */
    function askExtras() {
        var draft = state.draft;
        commitLineIfSettled();
        // Asked once per visit. Adding stays available afterwards from the
        // review card, but it stops interrupting the way to the calendar.
        draft.extras_asked = true;
        var box = widget();
        renderVisitLines(box, true);
        box.appendChild(el('p', 'ycc-hint', T.anythingElse || 'Would you like to add anything else?'));
        var choices = [
            { label: T.addService || 'Add another service', act: 'add' }
        ];
        if (CFG.groupBooking !== false) {
            choices.push({ label: T.addGuest || 'Add for someone else', act: 'guest' });
        }
        choices.push({ label: T.thatsAll || "That's everything", act: 'done' });
        chipRow(box, choices, function (item) {
            hear(item.label);
            clearWidgets();
            if (item.act === 'add') {
                draft.cart_done = false;
                draft.extras_asked = false;
                // The next question is which service. Without this the server
                // ladder fell through to the calendar on the following turn.
                draft.awaiting_service = true;
                persistState();
                // On a visit that already holds two people, ask whose this one
                // is before asking what it is. Guessing put a guest's service
                // on the booker's own list.
                return askWhoFor(function (label) {
                    draft.guest_label = label;
                    persistState();
                    loadServiceChoices(true);
                });
            }
            if (item.act === 'guest') {
                return askGuestLabel();
            }
            draft.cart_done = true;
            persistState();
            return step();
        });
    }

    /** Bank a finished line so the cart is what the next question is about. */
    function commitLineIfSettled() {
        var draft = state.draft;
        if (draft.service_id && state.optionsReviewed === true && !state.pendingOptions && draft.staff_id !== null) {
            commitLine();
        }
    }

    /**
     * Who the next service is for. A label, never contact details - the
     * booking form collects a guest's own name and number if the salon asks
     * for them, and a chat turn is the wrong place for either.
     */
    /**
     * Which person the next service belongs to.
     *
     * Only asked once the visit actually holds more than one person. Before
     * this the next service silently inherited whoever the last line was for,
     * so on a two-person visit "Add another service" was a coin toss - and the
     * customer only found out on the review card. A one-person visit is not
     * interrupted by a question with one possible answer.
     */
    function askWhoFor(onPick) {
        var guests = [];
        cartLines().forEach(function (line) {
            var label = line.guest_label || 'Me';
            if (guests.indexOf(label) === -1) { guests.push(label); }
        });
        if (guests.length < 2) { return onPick(guests[0] || 'Me'); }
        var box = widget();
        box.appendChild(el('p', 'ycc-hint', T.whoFor || 'Who is this one for?'));
        var choices = guests.map(function (label) {
            return { label: label === 'Me' ? (T.guestMe || 'You') : label, value: label };
        });
        choices.push({ label: T.everyone || 'Everyone', act: 'all' });
        choices.push({ label: T.someoneElse || 'Someone else', act: 'new' });
        chipRow(box, choices, function (item) {
            hear(item.label);
            clearWidgets();
            if (item.act === 'new') { state.applyToGuests = null; return askGuestLabel(); }
            if (item.act === 'all') {
                state.applyToGuests = guests.slice();
                return onPick(guests[0]);
            }
            state.applyToGuests = null;
            onPick(item.value);
        });
    }

    function askGuestLabel() {
        var box = widget();
        box.appendChild(el('p', 'ycc-hint', T.whoFor || 'Who is this one for?'));
        var used = {};
        cartLines().forEach(function (line) { used[line.guest_label || 'Me'] = true; });
        var suggestions = [];
        var n = 2;
        while (suggestions.length < 2 && n < 8) {
            var label = (T.guestN || 'Guest %s').replace('%s', n);
            if (!used[label]) { suggestions.push({ label: label, act: 'label', value: label }); }
            n++;
        }
        var form = el('form', 'ycc-contact');
        var input = el('input', 'ycc-input');
        input.type = 'text';
        input.maxLength = 40;
        input.placeholder = T.guestNamePlaceholder || 'Their name';
        form.appendChild(input);
        var submit = el('button', 'ycc-primary', T.continueBtn);
        submit.type = 'submit';
        form.appendChild(submit);
        function pick(label) {
            state.applyToGuests = null;
            state.draft.guest_label = label;
            state.draft.cart_done = false;
            state.draft.awaiting_service = true;
            hear(label);
            clearWidgets();
            persistState();
            loadServiceChoices(true);
        }
        form.addEventListener('submit', function (event) {
            event.preventDefault();
            var typed = input.value.trim();
            if (typed.length < 1) { return; }
            pick(typed.slice(0, 40));
        });
        chipRow(box, suggestions, function (item) { pick(item.value); });
        box.appendChild(form);
        input.focus();
    }

    /* ------------------------------------------------------------------
     * Booking steps - each one reads from the endpoints the wizard uses
     * ------------------------------------------------------------------ */

    function askService(services) {
        var box = widget();
        var choosingAdditional = (state.draft.cart || []).length > 0;
        function skipAdditionalService() {
            hear(T.skipAdditional || 'Actually, nothing else');
            clearWidgets();
            state.draft.cart_done = true;
            state.draft.extras_asked = false;
            state.draft.awaiting_service = false;
            persistState();
            askExtras();
        }
        if (!services || !services.length) {
            box.appendChild(el('p', 'ycc-hint', T.pickService));
            if (choosingAdditional) {
                chipRow(box, [{ label: T.skipAdditional || 'Actually, nothing else', act: 'skip' }], skipAdditionalService);
                return;
            }
            var link = el('a', 'ycc-link', T.openBooking);
            link.href = CFG.bookingUrl;
            box.appendChild(link);
            return;
        }
        box.appendChild(el('p', 'ycc-hint', T.pickService));
        // Only on the first ask, where the examples teach the window. Repeating
        // it while adding a second service just pushes the actual choices down
        // the panel - and the note under the composer says the same thing on
        // every screen anyway.
        if (!choosingAdditional) {
            box.appendChild(el('p', 'ycc-hint', T.typeHint || 'You can also type what you would like, such as “Pedicure” or “Gel X”.'));
        }
        var choices = services.map(function (service) {
            var bits = [];
            if (service.duration) { bits.push(service.duration + ' ' + T.minutes); }
            if (parseFloat(service.price) > 0) { bits.push(T.priceFrom + ' ' + money(service.price)); }
            return {
                label: service.name,
                meta: bits.join(' · '),
                id: service.id,
                price: parseFloat(service.price) || 0,
                duration: parseInt(service.duration, 10) || 0
            };
        });
        if (choosingAdditional) {
            choices.push({ label: T.skipAdditional || 'Actually, nothing else', act: 'skip' });
        }
        chipRow(box, choices, function (item) {
            if (item.act === 'skip') { return skipAdditionalService(); }
            state.draft.service_id = item.id;
            state.draft.awaiting_service = false;
            state.currentServiceName = item.label;
            state.draft.option_ids = [];
            state.optionsEditGroup = null;
            state.draft.staff_id = null;
            state.draft.time = null;
            state.draft.start_at = null;
            state.availableTimes = [];
            state.selectedStaffMap = null;
            state.optionsReviewed = false;
            state.pendingOptions = false;
            state.summary = {
                service: item.label,
                options: [],
                staff: '',
                basePrice: item.price,
                optionPrice: 0,
                price: item.price,
                varies: item.price <= 0,
                baseDuration: item.duration,
                optionDuration: 0,
                duration: item.duration
            };
            hear(item.label);
            clearWidgets();
            if (state.mode === 'waitlist') { return startWaitlist(); }
            askOptions();
        });
    }

    function askOptions() {
        post('yatoon_get_service_options', {
            service_id: state.draft.service_id,
            option_ids: JSON.stringify(state.draft.option_ids || [])
        }).then(function (response) {
            if (!response || !response.success || !response.data) { throw responseError(response); }
            var responseData = (response && response.success && response.data) || {};
            var options = responseData.options || [];
            var validIds = options.map(function (option) { return parseInt(option.id, 10); });
            var chosen = (state.draft.option_ids || []).map(function (id) { return parseInt(id, 10); })
                .filter(function (id, index, ids) { return validIds.indexOf(id) !== -1 && ids.indexOf(id) === index; });
            state.draft.option_ids = chosen;

            // Rebuild the customer-facing quote from the same option response
            // used by the booking form. This keeps the final card accurate even
            // when the customer picked a service from a chip instead of the AI.
            var summary = state.summary || {};
            var chosenOptions = options.filter(function (option) {
                return chosen.indexOf(parseInt(option.id, 10)) !== -1;
            });
            var optionPrice = chosenOptions.reduce(function (total, option) {
                return total + (parseFloat(option.price_modifier) || 0);
            }, 0);
            // A main option IS the service in the form the customer picked and
            // carries that form's whole duration, so it replaces the service's
            // own listed length; only an add-on adds time on top. Summing both
            // is what made the chat quote 140 minutes for a Gel X the booking
            // page quotes 80 for. Mirrors _serviceCatalogDuration() in
            // frontend.js and summarize_line() on the server.
            var mainDurations = [];
            var addonDuration = 0;
            chosenOptions.forEach(function (option) {
                var minutes = parseInt(option.duration_minutes, 10) || 0;
                if (isAddonOption(option)) { addonDuration += minutes; } else { mainDurations.push(minutes); }
            });
            var priorOptionDuration = parseInt(summary.optionDuration, 10) || 0;
            var baseDuration = summary.baseDuration !== undefined
                ? (parseInt(summary.baseDuration, 10) || 0)
                : Math.max(0, (parseInt(summary.duration, 10) || 0) - priorOptionDuration);
            var mainDuration = mainDurations.length ? Math.max.apply(Math, mainDurations) : 0;
            if (mainDuration > 0) { baseDuration = mainDuration; }
            var optionDuration = addonDuration;
            var basePrice = parseFloat(responseData.base_price);
            if (isNaN(basePrice)) {
                basePrice = summary.basePrice !== undefined
                    ? (parseFloat(summary.basePrice) || 0)
                    : Math.max(0, (parseFloat(summary.price) || 0) - (parseFloat(summary.optionPrice) || 0));
            }
            summary.options = chosenOptions.map(function (option) { return option.name; });
            summary.basePrice = basePrice;
            summary.optionPrice = optionPrice;
            summary.price = basePrice + optionPrice;
            summary.varies = basePrice <= 0;
            summary.baseDuration = baseDuration;
            summary.optionDuration = optionDuration;
            summary.duration = baseDuration + optionDuration;
            state.summary = summary;

            var required = options.filter(function (option) {
                return parseInt(option.is_required, 10) === 1
                    || option.group_required === true
                    || parseInt(option.group_required, 10) === 1;
            });

            // Ask one required group at a time, in the order the owner set them.
            // Walking the groups rather than reading required[0] matters: a
            // service with two required groups used to skip the second, because
            // required[0] still pointed at the group that had just been answered.
            var groupOrder = [];
            var groups = {};
            var allGroups = {};
            options.forEach(function (option) {
                var key = optionEditGroup(option);
                if (!allGroups[key]) { allGroups[key] = []; }
                allGroups[key].push(option);
            });
            required.forEach(function (option) {
                var key = optionGroup(option) || 'main';
                if (!groups[key]) { groups[key] = []; groupOrder.push(key); }
                groups[key].push(option);
            });

            var group = null;
            var inGroup = null;
            if (state.optionsEditGroup && allGroups[state.optionsEditGroup]) {
                group = state.optionsEditGroup;
                inGroup = allGroups[group];
            } else {
                state.optionsEditGroup = null;
                for (var i = 0; i < groupOrder.length; i++) {
                    var candidate = groups[groupOrder[i]];
                    var answered = candidate.some(function (option) {
                        return chosen.indexOf(parseInt(option.id, 10)) !== -1;
                    });
                    if (!answered) { group = groupOrder[i]; inGroup = candidate; break; }
                }
            }
            if (inGroup) {
                state.pendingOptions = true;
                var box = widget();
                renderSelectedOptions(box);
                var groupLabel = optionGroupLabel(inGroup);
                box.appendChild(el('p', 'ycc-hint', groupLabel));
                chipRow(box, inGroup.map(optionChoice), function (item) {
                    chooseOption(item);
                });
                return;
            }

            var selectedSingleGroups = {};
            chosenOptions.forEach(function (option) {
                var selectedGroup = optionGroup(option);
                if (selectedGroup && optionSelectionMode(option) === 'single') {
                    selectedSingleGroups[selectedGroup] = true;
                }
            });
            var optional = options.filter(function (option) {
                var optionId = parseInt(option.id, 10);
                var optionGroupName = optionGroup(option);
                return required.indexOf(option) === -1
                    && chosen.indexOf(optionId) === -1
                    && !(optionGroupName && selectedSingleGroups[optionGroupName]);
            });
            if (state.optionsReviewed !== true && options.some(function (option) { return required.indexOf(option) === -1; })) {
                state.pendingOptions = true;
                var optionalBox = widget();
                renderSelectedOptions(optionalBox);
                optionalBox.appendChild(el('p', 'ycc-hint', T.optionalAddons || T.pickOption));
                var optionalChoices = optional.map(optionChoice);
                var hasOptional = options.some(function (option) {
                    return required.indexOf(option) === -1 && chosen.indexOf(parseInt(option.id, 10)) !== -1;
                });
                optionalChoices.push({
                    label: hasOptional ? (T.doneAddons || "That's all the add-ons") : (T.noAddons || 'No add-ons, thanks'),
                    act: 'done'
                });
                chipRow(optionalBox, optionalChoices, function (item) {
                    if (item.act === 'done') {
                        state.optionsReviewed = true;
                        state.pendingOptions = false;
                        hear(item.label);
                        clearWidgets();
                        return step();
                    }
                    chooseOption(item);
                });
                return;
            }

            state.optionsReviewed = true;
            state.pendingOptions = false;
            step();

            function optionChoice(option) {
                var bits = [];
                if (parseInt(option.duration_minutes, 10) > 0) { bits.push(option.duration_minutes + ' ' + T.minutes); }
                if (parseFloat(option.absolute_price) > 0) { bits.push(money(option.absolute_price)); }
                return {
                    label: option.name,
                    meta: bits.join(' · '),
                    id: parseInt(option.id, 10),
                    group: optionGroup(option),
                    editGroup: optionEditGroup(option),
                    selectionMode: optionSelectionMode(option)
                };
            }

            function optionGroup(option) {
                return semanticGroup(option) || (option.option_group_id || option.group_name || '').toString();
            }

	function semanticGroup(option) {
		var configuredGroup = String(option.option_group_id || '');
		if (configuredGroup && configuredGroup !== 'addons') {
			return '';
		}
		var name = String(option.name || '').trim().toLowerCase();
                if (/^(square|round|oval|squoval|almond|coffin|stiletto|ballerina|duck|flare|lipstick|edge)(\s+(nail\s+)?shape)?$/.test(name)
                    || /^(方形|圆形|椭圆形|方圆形|杏仁形|棺材形|芭蕾形|尖形)$/.test(name)) {
                    return 'semantic:shape';
                }
                if (!/(removal|remove|卸甲)/.test(name) && /(nail\s*art|美甲彩绘|彩绘等级)/.test(name)) {
                    return 'semantic:nail-art';
                }
                return '';
            }

            function optionSelectionMode(option) {
                return semanticGroup(option) ? 'single' : (option.selection_mode || 'single').toString();
            }

            function optionGroupLabel(list) {
                var semantic = list.length ? semanticGroup(list[0]) : '';
                if (semantic === 'semantic:shape') { return T.shapeOptions || 'Choose a nail shape:'; }
                if (semantic === 'semantic:nail-art') { return T.nailArtOptions || 'Choose a nail art level:'; }
                return (list[0].option_group_label || list[0].group_name || T.pickOption).toString();
            }

            function optionEditGroup(option) {
                return optionGroup(option) || ('option-' + parseInt(option.id, 10));
            }

            function renderSelectedOptions(target) {
                if (!chosenOptions.length) { return; }
                target.appendChild(el('p', 'ycc-hint', T.selectedOptions || 'Selected options — tap one to change it:'));
                var selectedRow = chipRow(target, chosenOptions.map(function (option) {
                    var item = optionChoice(option);
                    item.selected = true;
                    return item;
                }), function (item) {
                    state.optionsEditGroup = item.editGroup;
                    state.optionsReviewed = false;
                    clearWidgets();
                    askOptions();
                });
                selectedRow.classList.add('ycc-selected-options');
            }

            function chooseOption(item) {
                var selected = state.draft.option_ids || [];
                if (item.selectionMode === 'single' && item.group) {
                    selected = selected.filter(function (id) {
                        var option = options.filter(function (candidate) { return parseInt(candidate.id, 10) === parseInt(id, 10); })[0];
                        var candidateGroup = option ? optionGroup(option) : '';
                        return candidateGroup !== item.group;
                    });
                }
                if (selected.indexOf(item.id) === -1) { selected.push(item.id); }
                state.draft.option_ids = selected;
                state.optionsEditGroup = null;
                hear(item.label);
                clearWidgets();
                askOptions();
            }
        }).catch(function (error) {
            state.pendingOptions = false;
            say(friendlyError(error));
            offerFallbackLink();
        });
    }

    function askStaff() {
        post('yatoon_get_available_staff', {
            service_id: state.draft.service_id,
            option_ids: JSON.stringify(state.draft.option_ids || [])
        }).then(function (response) {
            if (!response || !response.success || !response.data) { throw responseError(response); }
            var staff = (response && response.success && response.data && response.data.staff) || [];
            var bookable = staff.filter(function (member) { return parseInt(member.id, 10) > 0; });
            if (!bookable.length) {
                state.draft.staff_id = 0;
                state.summary = state.summary || {};
                state.summary.staff = T.anyStaff;
                return step();
            }
            var box = widget();
            box.appendChild(el('p', 'ycc-hint', T.pickStaff));
            var summary = state.summary || {};
            var defaultBasePrice = parseFloat(summary.basePrice) || 0;
            var optionPrice = parseFloat(summary.optionPrice) || 0;
            var basePrices = bookable.map(function (member) {
                var override = parseFloat(member.price_override);
                return member.price_override !== null && member.price_override !== '' && !isNaN(override)
                    ? override : defaultBasePrice;
            });
            var anyBasePrice = basePrices.length ? Math.min.apply(Math, basePrices) : defaultBasePrice;
            var priceVaries = basePrices.some(function (price) { return Math.abs(price - anyBasePrice) > 0.0001; });
            var anyDuration = bookable.reduce(function (longest, member) {
                return Math.max(longest, parseInt(member.duration_minutes, 10) || 0);
            }, 0);
            var items = [{
                label: T.anyStaff,
                id: 0,
                any: true,
                basePrice: anyBasePrice,
                priceVaries: priceVaries,
                duration: anyDuration
            }].concat(bookable.map(function (member) {
                var override = parseFloat(member.price_override);
                return {
                    label: member.name,
                    id: parseInt(member.id, 10),
                    any: false,
                    basePrice: member.price_override !== null && member.price_override !== '' && !isNaN(override)
                        ? override : defaultBasePrice,
                    priceVaries: false,
                    duration: parseInt(member.duration_minutes, 10) || 0
                };
            }));
            chipRow(box, items, function (item) {
                state.draft.staff_id = item.id;
                state.summary = state.summary || {};
                state.summary.staff = item.any ? T.anyStaff : item.label;
                state.summary.basePrice = item.basePrice;
                state.summary.price = item.basePrice + optionPrice;
                state.summary.varies = item.priceVaries || item.basePrice <= 0;
                if (item.duration > 0) { state.summary.duration = item.duration; }
                hear(item.label);
                clearWidgets();
                step();
            });
        }).catch(function (error) {
            say(friendlyError(error));
            offerFallbackLink();
        });
    }

    function askDate(firstOffset, prompt) {
        firstOffset = typeof firstOffset === 'number' ? firstOffset : 0;
        var box = widget();
        renderVisitLines(box, false);
        box.appendChild(el('p', 'ycc-hint', prompt || T.pickDate));
        box.appendChild(el('p', 'ycc-hint', T.dateHint || 'You can also type a date that works for you.'));
        var items = [];
        for (var offset = firstOffset; offset < firstOffset + 14; offset++) {
            var day = new Date();
            day.setHours(12, 0, 0, 0);
            day.setDate(day.getDate() + offset);
            var label = offset === 0 ? T.today : (offset === 1 ? T.tomorrow
                : day.toLocaleDateString(undefined, { weekday: 'short', month: 'short', day: 'numeric' }));
            items.push({ label: label, id: isoDate(day) });
        }
        chipRow(box, items, function (item) {
            state.draft.date = item.id;
            state.draft.start_at = null;
            state.selectedStaffMap = null;
            // Last day's openings must not survive into a new day: the prompt
            // presents this list as that date's complete picture.
            state.availableTimes = [];
            hear(item.label);
            clearWidgets();
            askTimes();
        });
    }

    function isoDate(date) {
        var month = ('0' + (date.getMonth() + 1)).slice(-2);
        var day = ('0' + date.getDate()).slice(-2);
        return date.getFullYear() + '-' + month + '-' + day;
    }

    /**
     * Minutes this whole visit needs, from the server's own per-line summary.
     *
     * Services for the same person run back to back; different people can be
     * seated in parallel, so the visit is as long as its busiest person - the
     * same arithmetic the booking widget does for a guest cart.
     */
    function visitDuration() {
        return visitTotals().duration;
    }

    function askTimes() {
        var pending = typing();
        // The first line anchors the availability query, but the window has to
        // fit everything: asking for a 60-minute slot and then booking two
        // services into it is how a salon ends up double-booked. The endpoint
        // takes total_duration for exactly this, which is what the booking
        // widget sends for a multi-service cart.
        var anchor = cartLines()[0] || {
            service_id: state.draft.service_id,
            staff_id: state.draft.staff_id,
            option_ids: state.draft.option_ids || []
        };
        var totalDuration = visitDuration();
        var visitLines = cartLines();
        // A window long enough for everything is not the same as a window every
        // service can actually be STAFFED in. Sending only the first service is
        // why a real two-service visit was offered 1:30 PM and then refused at
        // booking with "No staff available for one of the services": nobody had
        // ever checked the second one against the calendar. These are the same
        // parameters the booking page sends for a multi-service cart, and they
        // make the endpoint intersect real availability service by service,
        // resolving "any professional" to someone genuinely free for that
        // segment rather than to whoever is free for the first.
        var multi = visitLines.length > 1;
        // Read off the lines rather than the aggregate summary, which is empty
        // between AI turns - a zero here asks the calendar for a window that is
        // too short for the visit actually being booked.
        var lineDurations = {};
        cartLines().forEach(function (line) {
            lineDurations[line.service_id + '|' + (line.guest_label || 'Me')] = summaryForLine(line).duration || 0;
        });
        function staffIdOf(line) {
            return (line.staff_id === null || line.staff_id === undefined) ? 0 : line.staff_id;
        }
        post('yatoon_get_available_times', {
            service_id: anchor.service_id,
            staff_id: (anchor.staff_id === null || anchor.staff_id === undefined) ? 0 : anchor.staff_id,
            date: state.draft.date,
            option_ids: JSON.stringify(anchor.option_ids || []),
            total_duration: totalDuration > 0 ? totalDuration : '',
            all_staff_ids: multi ? JSON.stringify(visitLines.map(staffIdOf)) : '',
            all_service_ids: multi ? JSON.stringify(visitLines.map(function (line) { return line.service_id; })) : '',
            all_option_ids: multi ? JSON.stringify(visitLines.map(function (line) { return line.option_ids || []; })) : '',
            all_guest_labels: multi ? JSON.stringify(visitLines.map(function (line) { return line.guest_label || 'Me'; })) : '',
            all_durations: multi ? JSON.stringify(visitLines.map(function (line) {
                return lineDurations[line.service_id + '|' + (line.guest_label || 'Me')] || 0;
            })) : ''
        }).then(function (response) {
            pending.parentNode && pending.parentNode.removeChild(pending);
            if (!response || !response.success || !response.data) {
                return showUnavailableTimes(
                    (response && response.data && response.data.message) || T.noTimes,
                    !!(response && response.data && response.data.no_availability)
                );
            }
            var times = (response && response.success && response.data && response.data.times) || [];
            // The whole day goes to the model. Capping this at 12 was why the
            // assistant announced that the last opening of the day was at lunchtime.
            state.availableTimes = times.slice(0, 80).map(function (slot) { return slot.display || slot.time; });

            if (!times.length) {
                return showUnavailableTimes(T.noTimes, true);
            }

            renderSlotChoices(
                times,
                function (slot) {
                    return { label: slot.display || slot.time, id: slot.start_at, time: slot.time, staffMap: slot.staff_map || null };
                },
                chooseTime,
                state.draft.time_pref
            );
        }).catch(function (error) {
            pending.parentNode && pending.parentNode.removeChild(pending);
            state.availableTimes = [];
            showUnavailableTimes(friendlyError(error), false);
        });
    }

    function showUnavailableTimes(message, canWaitlist) {
        state.draft.time = null;
        state.draft.start_at = null;
        state.availableTimes = [];
        say(message || T.noTimes);
        state.selectedStaffMap = null;
        // A full date should immediately offer alternatives, not a dead-end
        // "Pick a day" chip. Customers may still type any other date below.
        askDate(1, T.tryAnotherDay || T.pickDate);
        if (canWaitlist && CFG.canWaitlist) {
            chipRow(widget(), [{ label: T.waitlistBtn, act: 'waitlist' }], function () {
                clearWidgets();
                startWaitlist();
            });
        }
    }

    /** Split the day so a late slot is always reachable, however many there are. */
    function periodOf(slot) {
        var raw = String(slot.time || slot.display || '');
        var hour = null;
        // Test for a meridiem first: "6:30 PM" also matches a 24-hour pattern,
        // and reading it as 06:30 files the evening under morning.
        var ampm = raw.match(/(\d{1,2})(?::(\d{2}))?\s*([AaPp])[Mm.]?/);
        if (ampm) {
            hour = parseInt(ampm[1], 10) % 12;
            if (ampm[3].toLowerCase() === 'p') { hour += 12; }
        } else {
            var iso = raw.match(/^(\d{1,2}):(\d{2})/);
            if (iso) { hour = parseInt(iso[1], 10); }
        }
        if (hour === null || isNaN(hour)) { return 'morning'; }
        if (hour < 12) { return 'morning'; }
        if (hour < 17) { return 'afternoon'; }
        return 'evening';
    }

    function chooseTime(item) {
        state.draft.start_at = item.id;
        state.draft.time = item.time || null;
        state.draft.time_label = item.label || null;
        state.draft.time_label_for = item.id;
        state.selectedStaffMap = item.staffMap || null;
        hear(item.label);
        clearWidgets();
        step();
    }

    /**
     * Show every opening the calendar returned. A short day is drawn as one row
     * of chips; a full day is split into parts so the evening is one tap away
     * instead of being cut off by a hard slice.
     *
     * @param {Array}    slots     Raw slot objects from the availability endpoint.
     * @param {Function} mapItem   Turns one slot into a chip descriptor.
     * @param {Function} onPick    Receives the chosen chip descriptor.
     * @param {string}   preferred Optional morning|afternoon|evening to open on.
     */
    function renderSlotChoices(slots, mapItem, onPick, preferred) {
        var groups = { morning: [], afternoon: [], evening: [] };
        slots.forEach(function (slot) { groups[periodOf(slot)].push(slot); });

        var labels = { morning: T.morning, afternoon: T.afternoon, evening: T.evening };
        var filled = ['morning', 'afternoon', 'evening'].filter(function (key) { return groups[key].length; });

        function drawSlots(list, note, currentKey) {
            var box = widget();
            // Nothing to draw when there is no visit being built, so this is a
            // no-op inside the reschedule flow.
            renderVisitLines(box, false);
            box.appendChild(el('p', 'ycc-hint', note || T.pickTime));
            chipRow(box, list.map(mapItem), onPick);
            // Always leave a way into the other parts of the day.
            var others = filled.filter(function (key) { return key !== currentKey; });
            if (others.length && currentKey) {
                chipRow(box, others.map(function (key) {
                    return { label: labels[key] + ' (' + groups[key].length + ')', period: key };
                }), function (item) {
                    clearWidgets();
                    drawSlots(groups[item.period], labels[item.period], item.period);
                });
            }
        }

        var wanted = preferred && groups[preferred] && groups[preferred].length ? preferred : '';
        if (wanted) { return drawSlots(groups[wanted], labels[wanted], wanted); }
        if (slots.length <= 14 || filled.length < 2) { return drawSlots(slots, T.pickTime, ''); }

        // Enough openings that one flat row would be unreadable: offer the parts
        // of the day first, with counts, then all of that part's times.
        var box = widget();
        box.appendChild(el('p', 'ycc-hint', T.pickPeriod || T.pickTime));
        chipRow(box, filled.map(function (key) {
            return { label: labels[key] + ' (' + groups[key].length + ')', period: key };
        }), function (item) {
            clearWidgets();
            drawSlots(groups[item.period], labels[item.period], item.period);
        });
    }

    /* A typed phone number is the single most misread thing in a chat, so the
     * three required fields are collected with real inputs and real validation
     * rather than parsed out of a sentence. */
    function askContact() {
        var box = widget();
        renderVisitLines(box, false);
        box.appendChild(el('p', 'ycc-hint', T.contactTitle));
        var form = el('form', 'ycc-contact');

        var fields = [
            { key: 'name', label: T.name, type: 'text', autocomplete: 'name' },
            { key: 'phone', label: T.phone, type: 'tel', autocomplete: 'tel' },
            { key: 'email', label: T.email, type: 'email', autocomplete: 'email' }
        ];
        var inputs = {};
        function safePrefill(field) {
            var value = state.draft[field.key] || (state.knownCustomer && state.knownCustomer[field.key]) || '';
            value = String(value).trim();
            if (field.key === 'phone' && (value.indexOf('@') !== -1 || value.replace(/\D/g, '').length < 7)) { return ''; }
            if (field.key === 'email' && state.contactSuggestion && /^[^@\s]+@[^@\s]+\.[^@\s]+$/.test(state.contactSuggestion)) { return state.contactSuggestion; }
            if (field.key === 'email' && !/^[^@\s]+@[^@\s]+\.[^@\s]+$/.test(value)) { return ''; }
            if (field.key === 'name' && (value.indexOf('@') !== -1 || value.length < 2)) { return ''; }
            return value;
        }
        fields.forEach(function (field) {
            var wrap = el('label', 'ycc-field');
            wrap.appendChild(el('span', 'ycc-field-label', field.label));
            var input = el('input', 'ycc-input');
            input.type = field.type;
            input.required = true;
            input.autocomplete = field.autocomplete;
            // Anything already on file for a signed-in customer is filled in for
            // them. They can still change it - it is only a starting point.
            input.value = safePrefill(field);
            wrap.appendChild(input);
            form.appendChild(wrap);
            inputs[field.key] = input;
        });

        var error = el('p', 'ycc-error');
        error.hidden = true;
        form.appendChild(error);

        function phoneIsValid() {
            var value = inputs.phone.value.trim();
            return value.indexOf('@') === -1 && value.replace(/\D/g, '').length >= 10;
        }
        var phoneMessage = T.phoneInvalid || 'Please enter a valid phone number, including the area code.';
        function clearPhoneError() {
            if (error.textContent === phoneMessage) { error.hidden = true; }
        }
        function showPhoneError() {
            if (phoneIsValid() || !inputs.phone.value.trim()) { clearPhoneError(); return true; }
            error.textContent = phoneMessage;
            error.hidden = false;
            return false;
        }
        inputs.phone.inputMode = 'tel';
        // 4.9.0: this used to complain as soon as 7 digits were typed and then
        // never take the message back, so a complete, valid number kept showing
        // "enter a valid phone number". While typing, only a typed "@" (an email
        // pasted into the phone box) is flagged; an incomplete number is judged
        // when the customer leaves the field or presses Continue, and the message
        // goes away the moment the number is complete.
        inputs.phone.addEventListener('input', function () {
            if (phoneIsValid()) { clearPhoneError(); }
            else if (this.value.indexOf('@') !== -1) { showPhoneError(); }
            else { clearPhoneError(); }
        });
        inputs.phone.addEventListener('blur', showPhoneError);

        var submit = el('button', 'ycc-primary', T.continueBtn);
        submit.type = 'submit';
        form.appendChild(submit);

        form.addEventListener('submit', function (event) {
            event.preventDefault();
            var name = inputs.name.value.trim();
            var phone = inputs.phone.value.trim();
            var email = inputs.email.value.trim();
            var digits = phone.replace(/\D/g, '');
            var problem = '';
            if (name.length < 2) { problem = T.name; inputs.name.focus(); }
            else if (!phoneIsValid()) { problem = T.phoneInvalid || 'Please enter a valid phone number, including the area code.'; inputs.phone.focus(); }
            else if (!/^[^@\s]+@[^@\s]+\.[^@\s]+$/.test(email)) { problem = T.email; inputs.email.focus(); }
            if (problem) {
                error.textContent = problem;
                error.hidden = false;
                return;
            }
            state.draft.name = name;
            state.draft.phone = phone;
            state.draft.email = email;
            state.contactReview = false;
            state.contactSuggestion = null;
            clearWidgets();
            showSummary();
        });

        box.appendChild(form);
        inputs.name.focus();
    }

    function showSummary() {
        var draft = state.draft;
        var summary = state.summary || {};
        var box = widget();
        var card = el('div', 'ycc-card');
        card.appendChild(el('h4', 'ycc-card-title', T.reviewTitle));

        function line(label, value) {
            if (!value) { return; }
            var row = el('div', 'ycc-card-row');
            row.appendChild(el('span', 'ycc-card-key', label));
            row.appendChild(el('span', 'ycc-card-val', value));
            card.appendChild(row);
        }

        // One row per service rather than one row for the visit. A card that
        // could only ever name a single service is what let a two-service
        // conversation end at a one-service booking without anyone noticing.
        var lines = (summary.lines && summary.lines.length) ? summary.lines : null;
        var draftLines = cartLines();
        // A locally selected line can reach this card before a new server turn
        // has rebuilt `summary.lines`. Render the cart itself in that gap rather
        // than presenting a review with no services.
        var summaryMatchesDraft = lines && lines.length === draftLines.length && lines.every(function (item, index) {
            return parseInt(item.service_id, 10) === parseInt(draftLines[index].service_id, 10)
                && (item.guest || 'Me') === (draftLines[index].guest_label || 'Me');
        });
        if (!summaryMatchesDraft && draftLines.length) {
            lines = draftLines.map(function (draftLine) {
                var item = summaryForLine(draftLine);
                return {
                    service: item.name,
                    options: [],
                    staff: '',
                    duration: 0,
                    guest: draftLine.guest_label || 'Me',
                    meta: item.meta || ''
                };
            });
        }
        if (lines) {
            var guestNames = {};
            lines.forEach(function (item) { guestNames[item.guest || 'Me'] = true; });
            var severalGuests = Object.keys(guestNames).length > 1;
            lines.forEach(function (item) {
                var bits = [];
                if (item.options && item.options.length) { bits.push(item.options.join(', ')); }
                if (item.staff) { bits.push(item.staff); }
                if (item.duration) { bits.push(item.duration + ' ' + T.minutes); }
                if (item.meta) { bits.push(item.meta); }
                var label = severalGuests
                    ? ((item.guest === 'Me' ? (T.guestMe || 'You') : item.guest) + ' · ' + T.service)
                    : T.service;
                line(label, item.service + (bits.length ? ' — ' + bits.join(' · ') : ''));
            });
        } else {
            line(T.service, summary.service || '');
            if (summary.options && summary.options.length) { line(T.options, summary.options.join(', ')); }
            line(T.professional, summary.staff || T.anyStaff);
        }
        line(T.when, whenLabel());
        line(T.contact, [draft.name, draft.phone, draft.email].filter(Boolean).join(' · '));
        // A wrong email or phone is the commonest reason to stop at this card, so
        // the way back to those fields sits right under them instead of behind
        // "Change something".
        var contactRow = card.lastChild;
        if (contactRow && contactRow.classList && contactRow.classList.contains('ycc-card-row')) {
            var editContact = el('button', 'ycc-edit-contact', T.editContact || 'Edit contact details');
            editContact.type = 'button';
            editContact.addEventListener('click', function () {
                clearWidgets();
                askContact();
            });
            card.appendChild(editContact);
        }

        var total = el('div', 'ycc-card-total');
        total.appendChild(el('span', null, T.total));
        // Computed from the visit's own lines, not the aggregate summary: the
        // review card is reached by tapping, and the aggregate is cleared every
        // time a line is banked, which is how this row came out blank.
        total.appendChild(el('strong', null, totalsLabel(visitTotals()) || T.priceVaries));
        card.appendChild(total);

        var actions = el('div', 'ycc-card-actions');
        var edit = el('button', 'ycc-secondary', T.editBtn);
        edit.type = 'button';
        edit.addEventListener('click', function () {
            clearWidgets();
            say(T.changeWhat || T.editBtn);
            var changeBox = widget();
            var choices = [
                // Adding is offered here rather than being demanded after every
                // service, so the customer keeps the choice without being asked
                // to decline an upsell on the way to the calendar.
                { label: T.addService || 'Add another service', act: 'add' },
                { label: T.changeService || T.service, act: 'service' },
                { label: T.changeOptions || T.options, act: 'options' },
                { label: T.changeStaff || T.professional, act: 'staff' },
                { label: T.changeDate || T.when, act: 'date' },
                { label: T.changeTime || T.pickTime, act: 'times' },
                { label: T.changeContact || 'Contact details', act: 'contact' },
                { label: T.keepBooking || 'Keep everything as is', act: 'keep' }
            ];
            chipRow(changeBox, choices, function (item) {
                clearWidgets();
                if (item.act === 'keep') { return showSummary(); }
                // Fix a misspelled email or phone without touching the chosen time.
                if (item.act === 'contact') { return askContact(); }
                if (item.act === 'add') {
                    state.draft.cart_done = false;
                    state.draft.extras_asked = false;
                    state.draft.time = null;
                    state.draft.start_at = null;
                    state.availableTimes = [];
                    state.selectedStaffMap = null;
                    hear(item.label);
                    persistState();
                    return askExtras();
                }
                state.draft.time = null;
                state.draft.start_at = null;
                state.availableTimes = [];
                state.selectedStaffMap = null;
                if (item.act === 'service') {
                    state.draft.service_id = null;
                    state.draft.option_ids = [];
                    state.draft.staff_id = null;
                    state.optionsReviewed = false;
                    state.pendingOptions = false;
                    state.summary = {};
                    return askService(state.lastTurn && (state.lastTurn.service_choices || state.lastTurn.services));
                }
                if (item.act === 'options') {
                    state.draft.option_ids = [];
                    state.optionsReviewed = false;
                    state.pendingOptions = false;
                    return askOptions();
                }
                if (item.act === 'staff') {
                    state.draft.staff_id = null;
                    return askStaff();
                }
                if (item.act === 'date') {
                    state.draft.date = null;
                    return askDate();
                }
                askTimes();
            });
        });
        // On the card itself, not only behind "Change something" - the review
        // was the one place in the whole visit that never once mentioned a
        // second service was possible, which read as the choice having
        // already been made for the customer.
        var addMore = el('button', 'ycc-secondary', T.addService || 'Add another service');
        addMore.type = 'button';
        addMore.addEventListener('click', function () {
            clearWidgets();
            hear(T.addService || 'Add another service');
            state.draft.cart_done = false;
            state.draft.extras_asked = false;
            state.draft.time = null;
            state.draft.start_at = null;
            state.availableTimes = [];
            persistState();
            askExtras();
        });
        var confirm = el('button', 'ycc-primary', T.confirmBtn);
        confirm.type = 'button';
        confirm.addEventListener('click', function () { doBooking(confirm); });
        actions.appendChild(addMore);
        actions.appendChild(edit);
        actions.appendChild(confirm);
        card.appendChild(actions);
        box.appendChild(card);
    }

    function whenLabel() {
        if (!state.draft.start_at) { return ''; }
        var when = new Date(state.draft.start_at);
        if (isNaN(when.getTime())) { return state.draft.date || ''; }
        // Show the time the salon offered ("2:00 PM"), not the visitor's own
        // time zone, so the summary matches the slot that was picked.
        var ymd = /^(\d{4})-(\d{2})-(\d{2})/.exec(String(state.draft.date || ''));
        if (ymd && state.draft.time_label && state.draft.time_label_for === state.draft.start_at) {
            return new Date(+ymd[1], +ymd[2] - 1, +ymd[3], 12).toLocaleDateString(undefined, { weekday: 'long', month: 'short', day: 'numeric' })
                + ', ' + state.draft.time_label;
        }
        return when.toLocaleDateString(undefined, { weekday: 'long', month: 'short', day: 'numeric' })
            + ', ' + when.toLocaleTimeString(undefined, { hour: 'numeric', minute: '2-digit' });
    }

    /* The one write in the whole booking flow, and it is the wizard's own
     * endpoint with the wizard's own payload. */
    function bookingNeedsAnotherTime(response) {
        var data = response && response.data ? response.data : {};
        var code = String(data.error_code || data.code || '').toLowerCase();
        var message = String(data.message || '').toLowerCase();
        if (data.recovery === 'choose_time') { return true; }
        if (['staff_unavailable', 'slot_unavailable', 'slot_taken', 'booking_conflict'].indexOf(code) !== -1) {
            return true;
        }
        return /(?:time slot.*(?:taken|unavailable|busy)|time is busy|no longer available|choose another time|different time or staff)/i.test(message);
    }

    /* Validation can be stricter on the booking endpoint than in the browser
     * (for example, the server rejects impossible NANP numbers). Keep the
     * visitor in the concierge and reopen the editable contact form instead of
     * abandoning an otherwise complete booking at the generic fallback link. */
    function bookingNeedsContactReview(response) {
        var data = response && response.data ? response.data : {};
        var code = String(data.error_code || data.code || '').toLowerCase();
        var recovery = String(data.recovery || '').toLowerCase();
        var message = String(data.message || '').toLowerCase();
        if (['contact', 'contact_details', 'review_contact'].indexOf(recovery) !== -1) { return true; }
        if (['invalid_phone', 'phone_invalid', 'invalid_email', 'email_invalid', 'invalid_contact', 'contact_invalid', 'customer_validation_failed'].indexOf(code) !== -1) {
            return true;
        }
        return /(?:valid|invalid|required).{0,32}(?:phone|telephone|email|e-mail|customer name)|(?:phone|telephone|email|e-mail|customer name).{0,32}(?:valid|invalid|required)/i.test(message);
    }

    function doBooking(button) {
        var phone = String(state.draft.phone || '');
        if (phone.indexOf('@') !== -1 || phone.replace(/\D/g, '').length < 10) {
            button.disabled = false;
            say(T.phoneInvalid || 'Please enter a valid phone number, including the area code.');
            clearWidgets();
            askContact();
            return;
        }
        button.disabled = true;
        button.textContent = T.booking;

        // The endpoint has always accepted a whole visit through services_json -
        // it is what the booking widget's own cart posts. The chat simply never
        // used it and sent one service, which is the last place a multi-service
        // conversation could still collapse back to a single booking.
        var lines = cartLines();
        var durations = {};
        lines.forEach(function (line) {
            durations[line.service_id + '|' + (line.guest_label || 'Me')] = summaryForLine(line).duration || 0;
        });
        var startMs = new Date(state.draft.start_at).getTime();
        var guestOffset = {};
        var services = lines.map(function (line) {
            var guest = line.guest_label || 'Me';
            var offset = guestOffset[guest] || 0;
            // Each person's services run back to back from the appointment's
            // start; different people start together.
            var serviceStart = isFinite(startMs)
                ? new Date(startMs + offset * 60000).toISOString()
                : state.draft.start_at;
            guestOffset[guest] = offset + (durations[line.service_id + '|' + guest] || 0);
            return {
                service_id: line.service_id,
                staff_id: (line.staff_id === null || line.staff_id === undefined) ? 0 : line.staff_id,
                option_ids: line.option_ids || [],
                guest_label: guest,
                start_at: serviceStart
            };
        });
        var first = services[0] || {};

        post('yatoon_create_booking', {
            services_json: JSON.stringify(services),
            // For Any Professional, availability returned the exact Square
            // employee combination that made this selected slot valid. Reusing
            // it prevents checkout from doing a different random assignment.
            staff_map_json: state.selectedStaffMap ? JSON.stringify(state.selectedStaffMap) : '',
            booking_group_id: state.reference,
            // Legacy single-service fields, which the endpoint still reads as a
            // fallback. They describe the first line, never the whole visit.
            service_id: first.service_id || state.draft.service_id,
            staff_id: first.staff_id === undefined ? 0 : first.staff_id,
            selected_options: first.option_ids || state.draft.option_ids || [],
            guest_label: first.guest_label || 'Me',
            start_at: state.draft.start_at,
            customer_name: state.draft.name,
            customer_email: state.draft.email,
            customer_phone: state.draft.phone,
            notes: '',
            client_reference: state.reference,
            form_rendered_at: state.renderedAt,
            website: ''
        }).then(function (response) {
            if (response && response.success) {
                clearWidgets();
                say(T.booked);
                var box = widget();
                var done = el('div', 'ycc-done');
                done.appendChild(el('div', 'ycc-done-tick', '✓'));
                done.appendChild(el('p', null, whenLabel()));
                if (response.data && response.data.manage_url) {
                    var link = el('a', 'ycc-link', T.openBooking);
                    link.href = response.data.manage_url;
                    link.target = '_blank';
                    link.rel = 'noopener';
                    done.appendChild(link);
                }
                box.appendChild(done);
                // A second booking in the same window needs its own dedupe key.
                state.reference = 'YB-' + randomRef(12);
                state.draft = freshState().draft;
                state.contactReview = false;
                state.contactSuggestion = null;
                return;
            }
            button.disabled = false;
            button.textContent = T.confirmBtn;
            var message = (response && response.data && response.data.message) || T.networkError;
            if (bookingNeedsContactReview(response)) {
                clearWidgets();
                say(T.bookFailed + ' ' + message);
                // "Did you mean name@gmail.com?" -- carry the suggestion into the
                // form so fixing it is one tap on Continue, not a retype.
                state.contactReview = true;
                var suggested = (String(message).match(EMAIL_IN_TEXT) || [''])[0];
                state.contactSuggestion = (suggested && suggested.toLowerCase() !== String(state.draft.email || '').toLowerCase()) ? suggested : null;
                persistState();
                return askContact();
            }
            if (response && response.data && response.data.recovery === 'review_options') {
                clearWidgets();
                state.draft.option_ids = [];
            state.draft.time = null;
            state.draft.start_at = null;
            state.availableTimes = [];
            state.selectedStaffMap = null;
            state.optionsReviewed = false;
                state.pendingOptions = false;
                say(T.bookFailed + ' ' + message);
                return askOptions();
            }
            if (bookingNeedsAnotherTime(response) && state.draft.date) {
                clearWidgets();
                state.draft.time = null;
                state.draft.start_at = null;
                state.availableTimes = [];
                say(T.bookFailed + ' ' + message);
                return askTimes();
            }
            say(T.bookFailed + ' ' + message);
            offerFallbackLink();
        }).catch(function () {
            button.disabled = false;
            button.textContent = T.confirmBtn;
            say(T.networkError);
            offerFallbackLink();
        });
    }

    /* Deposits, OTP verification and consent signatures live in the full form.
     * When the endpoint refuses for one of those reasons, hand the customer
     * over rather than pretending the chat can finish it. */
    function offerFallbackLink() {
        var box = widget();
        var link = el('a', 'ycc-link', T.openBooking);
        link.href = CFG.bookingUrl;
        box.appendChild(link);
        if (CFG.canMessage) {
            var row = el('div', 'ycc-chips');
            var chip = el('button', 'ycc-chip');
            chip.type = 'button';
            chip.appendChild(el('span', 'ycc-chip-label', T.startMessage));
            chip.addEventListener('click', function () { clearWidgets(); startMessage(); });
            row.appendChild(chip);
            box.appendChild(row);
        }
    }

    /* ------------------------------------------------------------------
     * Move or cancel an existing appointment - portal OTP session
     * ------------------------------------------------------------------ */

    /**
     * Ask for a code only when we actually need one.
     *
     * A customer who signed in on the booking page already has a verified
     * session; making them prove who they are a second time, in the same
     * browser, to look at their own appointment is a hoop with no purpose.
     */
    function startManage() {
        state.mode = 'manage';
        var pending = typing();
        post('yatoon_portal_get_bookings', {}, 'portal').then(function (response) {
            pending.parentNode && pending.parentNode.removeChild(pending);
            if (response && response.success && response.data) {
                return renderBookings(response.data);
            }
            // The session lapsed between page load and now.
            askIdentity();
        }).catch(function () {
            pending.parentNode && pending.parentNode.removeChild(pending);
            askIdentity();
        });
    }

    function askIdentity() {
        state.mode = 'manage';
        var box = widget();
        box.appendChild(el('p', 'ycc-hint', T.identify));
        var form = el('form', 'ycc-contact');
        var input = el('input', 'ycc-input');
        input.type = 'text';
        input.autocomplete = 'email';
        input.placeholder = T.email + ' / ' + T.phone;
        form.appendChild(input);
        var submit = el('button', 'ycc-primary', T.continueBtn);
        submit.type = 'submit';
        form.appendChild(submit);

        var addService = el('button', 'ycc-secondary', T.addService || 'Add another service');
        addService.type = 'button';
        addService.addEventListener('click', function () {
            hear(T.addService || 'Add another service');
            clearWidgets();
            askWhoFor(function (label) { beginAdditionalService('', label); });
        });
        form.appendChild(addService);
        form.addEventListener('submit', function (event) {
            event.preventDefault();
            var identifier = input.value.trim();
            if (identifier.length < 5) { return; }
            submit.disabled = true;
            hear(identifier);
            post('yatoon_portal_send_otp', { identifier: identifier, channel: 'email', purpose: 'login' }, 'portal')
                .then(function (response) {
                    if (!response || !response.success) {
                        submit.disabled = false;
                        say((response && response.data && response.data.message) || T.networkError);
                        return;
                    }
                    state.manage.identifier = identifier;
                    clearWidgets();
                    askCode(response.data.masked_destination || identifier);
                }).catch(function () {
                    submit.disabled = false;
                    say(T.networkError);
                });
        });
        box.appendChild(form);
        input.focus();
    }

    function askCode(destination) {
        say((T.codeSent || '%s').replace('%s', destination));
        var box = widget();
        var form = el('form', 'ycc-contact');
        var input = el('input', 'ycc-input ycc-code');
        input.type = 'text';
        input.inputMode = 'numeric';
        input.autocomplete = 'one-time-code';
        input.maxLength = 6;
        input.placeholder = T.codeLabel;
        form.appendChild(input);
        var submit = el('button', 'ycc-primary', T.verifyBtn);
        submit.type = 'submit';
        form.appendChild(submit);
        form.addEventListener('submit', function (event) {
            event.preventDefault();
            var code = input.value.replace(/\D/g, '');
            if (code.length !== 6) { return; }
            submit.disabled = true;
            post('yatoon_portal_verify_otp', { code: code }, 'portal').then(function (response) {
                if (!response || !response.success) {
                    submit.disabled = false;
                    say((response && response.data && response.data.message) || T.networkError);
                    return;
                }
                clearWidgets();
                loadBookings();
            }).catch(function () {
                submit.disabled = false;
                say(T.networkError);
            });
        });
        box.appendChild(form);
        input.focus();
    }

    function loadBookings() {
        var pending = typing();
        post('yatoon_portal_get_bookings', {}, 'portal').then(function (response) {
            pending.parentNode && pending.parentNode.removeChild(pending);
            if (response && !response.success && response.data && response.data.code === 'not_logged_in') {
                // The 12-hour portal session lapsed mid-conversation. Ask for a
                // code rather than retry the signed-in path that just failed.
                return askIdentity();
            }
            renderBookings(response && response.data);
        }).catch(function () {
            pending.parentNode && pending.parentNode.removeChild(pending);
            say(T.networkError);
        });
    }

    /** Draw the customer's own upcoming appointments as cards they can act on. */
    function renderBookings(data) {
        var upcoming = (data && data.upcoming) || [];
        if (!upcoming.length) {
            say(T.noBookings);
            return;
        }
        state.manage.bookings = upcoming;
        say(T.yourBookings);
        var box = widget();
        upcoming.slice(0, 6).forEach(function (booking) {
            var card = el('div', 'ycc-mini');
            card.appendChild(el('strong', null, booking.services || ''));
            card.appendChild(el('span', 'ycc-mini-meta', [booking.date, booking.time, booking.staff].filter(Boolean).join(' · ')));
            var row = el('div', 'ycc-mini-actions');
            if (booking.can_reschedule) {
                var move = el('button', 'ycc-secondary', T.moveBtn);
                move.type = 'button';
                move.addEventListener('click', function () { startReschedule(booking); });
                row.appendChild(move);
            }
            if (booking.can_cancel) {
                var drop = el('button', 'ycc-danger', T.cancelBtn);
                drop.type = 'button';
                drop.addEventListener('click', function () { confirmCancel(booking); });
                row.appendChild(drop);
            }
            card.appendChild(row);
            box.appendChild(card);
        });
    }

    function confirmCancel(booking) {
        clearWidgets();
        say(T.cancelSure);
        var box = widget();
        chipRow(box, [{ label: T.yes, act: 'yes' }, { label: T.no, act: 'no' }], function (item) {
            clearWidgets();
            if (item.act !== 'yes') { return loadBookings(); }
            post('yatoon_portal_cancel_booking', { booking_id: booking.id }, 'portal').then(function (response) {
                say((response && response.data && response.data.message) || T.networkError);
                if (response && response.success) { loadBookings(); }
            }).catch(function () { say(T.networkError); });
        });
    }

    function startReschedule(booking) {
        state.manage.activeId = booking.id;
        clearWidgets();
        var box = widget();
        box.appendChild(el('p', 'ycc-hint', T.pickDate));
        var items = [];
        for (var offset = 0; offset < 14; offset++) {
            var day = new Date();
            day.setHours(12, 0, 0, 0);
            day.setDate(day.getDate() + offset);
            items.push({
                label: offset === 0 ? T.today : (offset === 1 ? T.tomorrow
                    : day.toLocaleDateString(undefined, { weekday: 'short', month: 'short', day: 'numeric' })),
                id: isoDate(day)
            });
        }
        chipRow(box, items, function (item) {
            state.manage.activeDate = item.id;
            hear(item.label);
            clearWidgets();
            loadRescheduleSlots(booking);
        });
    }

    function loadRescheduleSlots(booking) {
        var pending = typing();
        post('yatoon_portal_get_reschedule_slots', {
            booking_id: booking.id,
            date: state.manage.activeDate
        }, 'portal').then(function (response) {
            pending.parentNode && pending.parentNode.removeChild(pending);
            var slots = (response && response.success && response.data && response.data.slots) || [];
            if (!slots.length) {
                say(T.noTimes);
                return startReschedule(booking);
            }
            renderSlotChoices(slots, function (slot) {
                return {
                    label: slot.display,
                    id: slot.start_at,
                    staff: (slot.staff_ids && slot.staff_ids.length) ? slot.staff_ids[0] : ''
                };
            }, function (item) {
                clearWidgets();
                hear(item.label);
                post('yatoon_portal_reschedule_booking', {
                    booking_id: booking.id,
                    new_start_at: item.id,
                    staff_id: item.staff || ''
                }, 'portal').then(function (moved) {
                    say((moved && moved.data && moved.data.message) || T.networkError);
                    if (moved && moved.success) { loadBookings(); }
                }).catch(function () { say(T.networkError); });
            }, '');
        }).catch(function () {
            pending.parentNode && pending.parentNode.removeChild(pending);
            say(T.networkError);
        });
    }

    /* ------------------------------------------------------------------
     * Waitlist
     * ------------------------------------------------------------------ */

    function startWaitlist() {
        state.mode = 'waitlist';
        if (!state.draft.service_id) {
            say(T.pickService);
            return askService(state.lastTurn && (state.lastTurn.service_choices || state.lastTurn.services));
        }
        var box = widget();
        box.appendChild(el('p', 'ycc-hint', T.contactTitle));
        var form = el('form', 'ycc-contact');
        var inputs = {};
        [
            { key: 'name', label: T.name, type: 'text' },
            { key: 'phone', label: T.phone, type: 'tel' },
            { key: 'email', label: T.email, type: 'email' }
        ].forEach(function (field) {
            var wrap = el('label', 'ycc-field');
            wrap.appendChild(el('span', 'ycc-field-label', field.label));
            var input = el('input', 'ycc-input');
            input.type = field.type;
            input.required = true;
            input.value = state.draft[field.key] || '';
            wrap.appendChild(input);
            form.appendChild(wrap);
            inputs[field.key] = input;
        });
        var submit = el('button', 'ycc-primary', T.waitlistBtn);
        submit.type = 'submit';
        form.appendChild(submit);
        form.addEventListener('submit', function (event) {
            event.preventDefault();
            submit.disabled = true;
            post('yatoon_join_waitlist', {
                name: inputs.name.value.trim(),
                email: inputs.email.value.trim(),
                phone: inputs.phone.value.trim(),
                preferred_date: state.draft.date || isoDate(new Date()),
                preferred_time: state.draft.time_pref || 'any',
                service_ids: [state.draft.service_id]
            }).then(function (response) {
                clearWidgets();
                if (response && response.success) {
                    state.mode = 'book';
                    say(T.waitlistDone);
                    return;
                }
                submit.disabled = false;
                say((response && response.data && response.data.message) || T.networkError);
            }).catch(function () {
                submit.disabled = false;
                say(T.networkError);
            });
        });
        box.appendChild(form);
    }

    function restoreConversationView() {
        if (!state || !Array.isArray(state.history) || !state.history.length) {
            state = state || freshState();
            say(CFG.greeting);
            starters();
            return;
        }
        state.history.forEach(function (turn) {
            if (!turn || !turn.text) { return; }
            bubble(turn.text, turn.role === 'user' ? 'me' : 'bot');
        });

        if (state.mode === 'manage') { return startManage(); }
        if (state.mode === 'waitlist') { return startWaitlist(); }
        if (state.draft && state.draft.service_id) { return step(); }
        if (state.lastTurn && state.lastTurn.need === 'service') { return advance(state.lastTurn); }
        if (state.lastTurn && state.lastTurn.intent === 'faq') {
            offerQuickReplies(
                state.lastTurn.quick_replies || [],
                !!state.lastTurn.handoff,
                !!state.lastTurn.resume_booking
            );
            return starters();
        }
        starters();
    }

    function resetConversation() {
        if (!window.confirm(T.restartConfirm)) { return; }
        // Abandon any turn still in flight, otherwise its reply and its booking
        // widgets land in the conversation the customer just cleared.
        turnToken++;
        sending = false;
        clearSavedConversation();
        state = freshState();
        $log.innerHTML = '';
        $input.value = '';
        $input.style.height = 'auto';
        $consentBox.checked = false;
        if ($consentError) { $consentError.hidden = true; }
        say(CFG.greeting);
        starters();
        persistState();
        $input.focus();
    }

    /* ------------------------------------------------------------------
     * Panel wiring
     * ------------------------------------------------------------------ */

    function openPanel() {
        if (panelHideTimer) { window.clearTimeout(panelHideTimer); panelHideTimer = null; }
        $panel.hidden = false;
        $panel.classList.add('is-open');
        $launcher.setAttribute('aria-expanded', 'true');
        document.body.classList.add('ycc-open');
        if (!$log.childNodes.length) { restoreConversationView(); }
        persistState();
        window.setTimeout(function () { $input.focus(); }, 120);
    }

    function closePanel(focusLauncher) {
        persistState();
        $panel.classList.remove('is-open');
        $launcher.setAttribute('aria-expanded', 'false');
        document.body.classList.remove('ycc-open');
        if (panelHideTimer) { window.clearTimeout(panelHideTimer); }
        panelHideTimer = window.setTimeout(function () {
            $panel.hidden = true;
            panelHideTimer = null;
        }, 180);
        if (focusLauncher !== false) { $launcher.focus(); }
    }

    /* X is a real dismiss action: it removes the floating widget for this page
     * view, but does not erase the conversation. The confirmation before this
     * function catches accidental taps; a normal refresh starts with the widget
     * available again. */
    function hideChat() {
        closePanel(false);
        $launcher.hidden = true;
        $launcher.setAttribute('aria-hidden', 'true');
    }

    function closeHideDialog(restoreFocus) {
        if (!$hideDialog || $hideDialog.hidden) { return; }
        $hideDialog.hidden = true;
        document.body.classList.remove('ycc-hide-dialog-open');
        document.removeEventListener('keydown', handleHideDialogKeydown);
        var opener = hideDialogOpener;
        hideDialogOpener = null;
        if (restoreFocus !== false && opener && document.contains(opener)) { opener.focus(); }
    }

    function handleHideDialogKeydown(event) {
        if (!$hideDialog || $hideDialog.hidden) { return; }
        if (event.key === 'Escape') {
            event.preventDefault();
            closeHideDialog(true);
            return;
        }
        if (event.key !== 'Tab') { return; }
        var focusable = [$hideDismiss, $hideConfirmButton].filter(function (node) {
            return node && !node.disabled && !node.hidden;
        });
        if (!focusable.length) { return; }
        var first = focusable[0];
        var last = focusable[focusable.length - 1];
        if (event.shiftKey && document.activeElement === first) {
            event.preventDefault();
            last.focus();
        } else if (!event.shiftKey && document.activeElement === last) {
            event.preventDefault();
            first.focus();
        }
    }

    function openHideDialog() {
        if (!$hideDialog) { return; }
        hideDialogOpener = document.activeElement;
        $hideDialog.hidden = false;
        document.body.classList.add('ycc-hide-dialog-open');
        document.addEventListener('keydown', handleHideDialogKeydown);
        window.setTimeout(function () {
            if (!$hideDialog.hidden && $hideDismiss) { $hideDismiss.focus(); }
        }, 0);
    }

    // 4.9.0: the chat sits outside the booking container, so it never saw the
    // theme colour (seasonal themes, colour schemes, a changed primary) and
    // stayed on whatever accent PHP baked in. When the owner leaves "follow
    // the booking theme" on and a booking form is on this page, read the live
    // primary colour from it, nudge it darker if white text would be hard to
    // read, and paint the chat with it.
    function followTheme() {
        if (!$launcher || $launcher.getAttribute('data-follow-theme') !== '1') { return; }
        var host = document.querySelector('.sbs-booking-container');
        if (!host || !window.getComputedStyle) { return; }
        var raw = (window.getComputedStyle(host).getPropertyValue('--primary-color') || '').trim();
        if (!raw) { return; }
        var probe = document.createElement('span');
        probe.style.cssText = 'position:absolute;visibility:hidden;pointer-events:none;color:' + raw;
        document.body.appendChild(probe);
        var computed = window.getComputedStyle(probe).color || '';
        document.body.removeChild(probe);
        var m = computed.match(/^rgba?\(\s*(\d+(?:\.\d+)?)[,\s]+(\d+(?:\.\d+)?)[,\s]+(\d+(?:\.\d+)?)/);
        var rgb;
        if (m) {
            rgb = [Number(m[1]), Number(m[2]), Number(m[3])];
        } else {
            // color-mix() and friends compute to color(srgb r g b) with 0..1 channels.
            var cs = computed.match(/^color\(srgb\s+([\d.]+)\s+([\d.]+)\s+([\d.]+)/);
            if (!cs) { return; }
            rgb = [Number(cs[1]) * 255, Number(cs[2]) * 255, Number(cs[3]) * 255];
        }
        var lin = function (v) { v /= 255; return v <= 0.03928 ? v / 12.92 : Math.pow((v + 0.055) / 1.055, 2.4); };
        var lum = function (c) { return 0.2126 * lin(c[0]) + 0.7152 * lin(c[1]) + 0.0722 * lin(c[2]); };
        var guard = 0;
        while (1.05 / (lum(rgb) + 0.05) < 4.5 && guard++ < 20) {
            rgb = [rgb[0] * 0.92, rgb[1] * 0.92, rgb[2] * 0.92];
        }
        var accent = 'rgb(' + Math.round(rgb[0]) + ',' + Math.round(rgb[1]) + ',' + Math.round(rgb[2]) + ')';
        var soft = 'color-mix(in srgb, ' + accent + ' 12%, #fff)';
        var nodes = document.querySelectorAll('#yatoon-concierge-launcher, #yatoon-concierge-panel');
        for (var i = 0; i < nodes.length; i++) {
            nodes[i].style.setProperty('--ycc-accent', accent);
            nodes[i].style.setProperty('--ycc-accent-soft', soft);
        }
    }

    function boot() {
        $panel = document.getElementById('yatoon-concierge-panel');
        $launcher = document.getElementById('yatoon-concierge-launcher');
        if (!$panel || !$launcher) { return; }
        followTheme();

        // A customer often needs service advice while choosing services. When
        // the mobile cart is present, keep the concierge available as a compact
        // round control above the cart rather than removing it from the flow.
        // frontend.js dispatches `yatoon:cartbar` whenever that cart appears or
        // disappears. The initial check also covers a restored booking session.
        var $sbsCartBar = document.getElementById('sbs-mobile-cart-bar');
        function syncCartClearance() {
            var rect = $sbsCartBar ? $sbsCartBar.getBoundingClientRect() : null;
            var active = rect && $sbsCartBar.classList.contains('sbs-bar-visible') && window.innerWidth <= 782;
            var clearance = active ? Math.max(80, window.innerHeight - rect.top + 12) : 80;
            $launcher.style.setProperty('--ycc-slot', clearance + 'px');
        }
        syncCartClearance();
        window.addEventListener('resize', syncCartClearance, { passive: true });
        document.addEventListener('yatoon:cartbar', syncCartClearance);
        if ($sbsCartBar && window.ResizeObserver) { new ResizeObserver(syncCartClearance).observe($sbsCartBar); }
        if ($sbsCartBar && $sbsCartBar.classList.contains('sbs-bar-visible')) {
            $launcher.classList.add('is-compact-by-cartbar');
        }
        document.addEventListener('yatoon:cartbar', function (e) {
            var active = !!(e && e.detail && e.detail.visible);
            $launcher.classList.toggle('is-compact-by-cartbar', active);
        });

        $log = document.getElementById('yatoon-concierge-log');
        $form = document.getElementById('yatoon-concierge-form');
        $input = document.getElementById('yatoon-concierge-input');
        $consent = document.getElementById('yatoon-concierge-consent');
        $consentBox = document.getElementById('yatoon-concierge-consent-box');
        // A full-page cache can serve last week's markup to today's script, so
        // every optional node is looked up defensively. One missing element must
        // never take the whole window down.
        if (!$log || !$form || !$input || !$consent || !$consentBox) { return; }
        $consentError = $consent.querySelector('.ycc-consent-error');
        $restart = $panel.querySelector('.ycc-restart');
        $minimize = $panel.querySelector('.ycc-minimize');
        $hideChat = $panel.querySelector('.ycc-close');
        $hideDialog = document.getElementById('yatoon-concierge-hide-dialog');
        $hideDismiss = $hideDialog ? $hideDialog.querySelector('.ycc-hide-dismiss') : null;
        $hideConfirmButton = $hideDialog ? $hideDialog.querySelector('.ycc-hide-confirm') : null;

        var saved = restoreState();
        if (saved) {
            state = saved.state;
            $input.value = saved.input || '';
            $consentBox.checked = !!saved.consent;
        }
        // Tuck the label away shortly after load so the corner is a small
        // circle, and open it back up on hover or touch - the same behaviour
        // the Text Us button had, in the same corner.
        var tuckTimer = window.setTimeout(function () {
            $launcher.classList.add('is-tucked');
        }, 4000);

        function untuck() {
            window.clearTimeout(tuckTimer);
            $launcher.classList.remove('is-tucked');
        }
        function retuck(delay) {
            window.clearTimeout(tuckTimer);
            tuckTimer = window.setTimeout(function () {
                $launcher.classList.add('is-tucked');
            }, delay || 1500);
        }
        $launcher.addEventListener('mouseenter', untuck);
        $launcher.addEventListener('touchstart', untuck, { passive: true });
        $launcher.addEventListener('mouseleave', function () { retuck(2500); });

        $launcher.addEventListener('click', function () {
            if ($panel.classList.contains('is-open')) { closePanel(); retuck(); } else { untuck(); openPanel(); }
        });
        if ($minimize) { $minimize.addEventListener('click', function () { closePanel(true); }); }
        if ($hideChat) {
            $hideChat.addEventListener('click', openHideDialog);
        }
        if ($hideDialog) {
            $hideDialog.addEventListener('click', function (event) {
                if (event.target === $hideDialog) { closeHideDialog(true); }
            });
        }
        if ($hideDismiss) {
            $hideDismiss.addEventListener('click', function () { closeHideDialog(true); });
        }
        if ($hideConfirmButton) {
            $hideConfirmButton.addEventListener('click', function () {
                closeHideDialog(false);
                hideChat();
            });
        }
        if ($restart) { $restart.addEventListener('click', resetConversation); }
        $consentBox.addEventListener('change', function () {
            if ($consentBox.checked && $consentError) { $consentError.hidden = true; }
            persistState();
            if ($consentBox.checked) { $input.focus(); }
        });

        document.addEventListener('keydown', function (event) {
            if (event.key === 'Escape' && $panel.classList.contains('is-open')) { closePanel(); }
        });

        $form.addEventListener('submit', function (event) {
            event.preventDefault();
            var text = $input.value.trim();
            if (!text) { return; }
            if (sendMessage(text)) {
                $input.value = '';
                $input.style.height = 'auto';
                persistState();
            }
        });

        // Enter sends, Shift+Enter makes a new line - the convention every
        // customer already knows from other chat windows.
        $input.addEventListener('keydown', function (event) {
            if (event.key === 'Enter' && !event.shiftKey) {
                event.preventDefault();
                $form.dispatchEvent(new Event('submit', { cancelable: true }));
            }
        });
        $input.addEventListener('input', function () {
            $input.style.height = 'auto';
            $input.style.height = Math.min(96, $input.scrollHeight) + 'px';
            persistState();
        });
        window.addEventListener('pagehide', persistState);
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', boot, { once: true });
    } else {
        boot();
    }
}());
