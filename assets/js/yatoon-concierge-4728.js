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
    var $mic, $speaker, $restart, $voiceNote;
    var recognition = null;
    var listening = false;
    var recognitionStarting = false;
    var voiceWatchdog = null;
    var voiceBaseText = '';
    var gotResult = false;
    var lastVoiceEnd = 0;
    var voiceFailures = 0;
    var voiceDisabled = false;
    var $voiceStatus = null;
    var speakReplies = false;
    var sending = false;
    var turnToken = 0;
    // How long to wait for the browser's permission prompt, how long a live
    // microphone may stay silent before we admit nothing is coming through, and
    // how long the audio engine needs between two sessions.
    var START_MS = 45000;
    var SILENCE_MS = 7000;
    var COOLDOWN_MS = 1400;
    var STORAGE_KEY = 'yatoon_concierge_session_v2';
    var STORAGE_TTL = 4 * 60 * 60 * 1000;

    /* ------------------------------------------------------------------
     * Conversation state
     * ------------------------------------------------------------------ */

    var state = null;

    function freshState() {
        return {
            mode: 'book',
            draft: {
                service_id: null, option_ids: [], staff_id: null,
                date: null, time: null, start_at: null, time_pref: null,
                name: null, phone: null, email: null
            },
            history: [],
            availableTimes: [],
            summary: {},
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
                version: 2,
                savedAt: Date.now(),
                state: state,
                input: $input ? $input.value : '',
                consent: !!($consentBox && $consentBox.checked),
                speakReplies: speakReplies
            }));
        } catch (error) { /* Storage can be disabled; chat still works in-page. */ }
    }

    function restoreState() {
        try {
            var saved = JSON.parse(sessionStorage.getItem(STORAGE_KEY) || 'null');
            if (!saved || saved.version !== 2 || !saved.state || !saved.savedAt || Date.now() - saved.savedAt > STORAGE_TTL) {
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

    function post(action, data, nonceKey) {
        var body = new URLSearchParams();
        body.append('action', action);
        body.append('nonce', nonceKey === 'portal' ? CFG.portalNonce : CFG.nonce);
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

    function bubble(text, who) {
        var row = el('div', 'ycc-row ycc-row-' + who);
        var node = el('div', 'ycc-bubble ycc-bubble-' + who, text);
        row.appendChild(node);
        $log.appendChild(row);
        scrollDown();
        return row;
    }

    function say(text) {
        state.history.push({ role: 'assistant', text: text });
        persistState();
        speak(text);
        return bubble(text, 'bot');
    }

    function hear(text) {
        state.history.push({ role: 'user', text: text });
        persistState();
        return bubble(text, 'me');
    }

    function speak(text) {
        if (!speakReplies || !window.speechSynthesis || !window.SpeechSynthesisUtterance) { return; }
        // Speaking and listening share one audio session on iOS. Talking over an
        // open microphone wedges recognition so that the next tap does nothing.
        if (listening || recognitionStarting) { return; }
        window.speechSynthesis.cancel();
        var content = String(text || '');
        var utterance = new SpeechSynthesisUtterance(content);
        utterance.lang = /[\u3400-\u9fff]/.test(content)
            ? 'zh-CN'
            : (document.documentElement.lang || navigator.language || 'en-US').replace('_', '-');
        var voices = window.speechSynthesis.getVoices ? window.speechSynthesis.getVoices() : [];
        var language = utterance.lang.toLowerCase().split('-')[0];
        var matchingVoice = null;
        for (var i = 0; i < voices.length; i++) {
            if (String(voices[i].lang || '').toLowerCase().split('-')[0] === language) {
                matchingVoice = voices[i];
                break;
            }
        }
        if (matchingVoice) { utterance.voice = matchingVoice; }
        window.speechSynthesis.speak(utterance);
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
            var chip = el('button', 'ycc-chip');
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

    function sendMessage(text) {
        if (!text || sending) { return false; }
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
            state.draft = data.draft || state.draft;
            state.summary = data.summary || {};
            if (data.customer) { state.knownCustomer = data.customer; }
            state.lastTurn = {
                intent: data.intent || '',
                need: data.need || 'none',
                services: data.services || [],
                quick_replies: data.quick_replies || []
            };
            persistState();
            say(data.reply);

            if (data.intent === 'manage' && CFG.canManage) { return startManage(); }
            if (data.intent === 'waitlist' && CFG.canWaitlist) { return startWaitlist(); }
            if (data.intent === 'faq') { return offerQuickReplies(data.quick_replies); }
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
            $input.focus();
        });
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

    function offerQuickReplies(replies) {
        if (!replies || !replies.length) { return; }
        var box = widget();
        chipRow(box, replies.map(function (reply) { return { label: reply }; }), function (item) {
            sendMessage(item.label);
        });
    }

    /** Draw whatever the server says is still missing. */
    function advance(data) {
        switch (data.need) {
            case 'service':  return askService(data.services);
            case 'options':  return askOptions();
            case 'staff':    return askStaff();
            case 'date':     return askDate();
            case 'times':    return askTimes();
            case 'contact':  return askContact();
            case 'confirm':  return showSummary();
            default:         return offerQuickReplies(data.quick_replies);
        }
    }

    /** Re-derive the next step locally after a chip pick, without a model call. */
    function step() {
        var draft = state.draft;
        if (!draft.service_id) { return askService(null); }
        if (state.pendingOptions) { return askOptions(); }
        if (draft.staff_id === null) { return askStaff(); }
        if (!draft.date) { return askDate(); }
        if (!draft.start_at) { return askTimes(); }
        if (!draft.name || !draft.phone || !draft.email) { return askContact(); }
        return showSummary();
    }

    /* ------------------------------------------------------------------
     * Booking steps - each one reads from the endpoints the wizard uses
     * ------------------------------------------------------------------ */

    function askService(services) {
        var box = widget();
        if (!services || !services.length) {
            box.appendChild(el('p', 'ycc-hint', T.pickService));
            var link = el('a', 'ycc-link', T.openBooking);
            link.href = CFG.bookingUrl;
            box.appendChild(link);
            return;
        }
        box.appendChild(el('p', 'ycc-hint', T.pickService));
        chipRow(box, services.map(function (service) {
            var bits = [];
            if (service.duration) { bits.push(service.duration + ' ' + T.minutes); }
            if (parseFloat(service.price) > 0) { bits.push(T.priceFrom + ' ' + money(service.price)); }
            return { label: service.name, meta: bits.join(' · '), id: service.id };
        }), function (item) {
            state.draft.service_id = item.id;
            state.draft.option_ids = [];
            hear(item.label);
            clearWidgets();
            askOptions();
        });
    }

    function askOptions() {
        post('yatoon_get_service_options', {
            service_id: state.draft.service_id,
            option_ids: JSON.stringify(state.draft.option_ids || [])
        }).then(function (response) {
            var options = (response && response.success && response.data && response.data.options) || [];
            var required = options.filter(function (option) {
                return parseInt(option.is_required, 10) === 1
                    || option.group_required === true
                    || parseInt(option.group_required, 10) === 1;
            });
            if (!required.length) {
                state.pendingOptions = false;
                return step();
            }

            // Ask one required group at a time, in the order the owner set them.
            // Walking the groups rather than reading required[0] matters: a
            // service with two required groups used to skip the second, because
            // required[0] still pointed at the group that had just been answered.
            var chosen = state.draft.option_ids || [];
            var groupOrder = [];
            var groups = {};
            required.forEach(function (option) {
                var key = (option.option_group_id || option.group_name || 'main').toString();
                if (!groups[key]) { groups[key] = []; groupOrder.push(key); }
                groups[key].push(option);
            });

            var group = null;
            var inGroup = null;
            for (var i = 0; i < groupOrder.length; i++) {
                var candidate = groups[groupOrder[i]];
                var answered = candidate.some(function (option) {
                    return chosen.indexOf(parseInt(option.id, 10)) !== -1;
                });
                if (!answered) { group = groupOrder[i]; inGroup = candidate; break; }
            }
            if (!inGroup) {
                state.pendingOptions = false;
                return step();
            }

            state.pendingOptions = true;
            var box = widget();
            var groupLabel = (inGroup[0].option_group_label || inGroup[0].group_name || T.pickOption).toString();
            box.appendChild(el('p', 'ycc-hint', groupLabel));
            chipRow(box, inGroup.map(function (option) {
                var bits = [];
                if (parseInt(option.duration_minutes, 10) > 0) { bits.push(option.duration_minutes + ' ' + T.minutes); }
                if (parseFloat(option.absolute_price) > 0) { bits.push(money(option.absolute_price)); }
                return { label: option.name, meta: bits.join(' · '), id: parseInt(option.id, 10) };
            }), function (item) {
                state.draft.option_ids = (state.draft.option_ids || []).concat([item.id]);
                hear(item.label);
                clearWidgets();
                askOptions();
            });
        }).catch(function (error) {
            state.pendingOptions = false;
            say(friendlyError(error));
            offerFallbackLink();
        });
    }

    function askStaff() {
        post('yatoon_get_available_staff', { service_id: state.draft.service_id }).then(function (response) {
            var staff = (response && response.success && response.data && response.data.staff) || [];
            var bookable = staff.filter(function (member) { return parseInt(member.id, 10) > 0; });
            if (!bookable.length) {
                state.draft.staff_id = 0;
                return step();
            }
            var box = widget();
            box.appendChild(el('p', 'ycc-hint', T.pickStaff));
            var items = [{ label: T.anyStaff, id: 0 }].concat(bookable.map(function (member) {
                return { label: member.name, id: parseInt(member.id, 10) };
            }));
            chipRow(box, items, function (item) {
                state.draft.staff_id = item.id;
                hear(item.label);
                clearWidgets();
                step();
            });
        }).catch(function () { say(T.networkError); });
    }

    function askDate() {
        var box = widget();
        box.appendChild(el('p', 'ycc-hint', T.pickDate));
        var items = [];
        for (var offset = 0; offset < 14; offset++) {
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

    function askTimes() {
        var pending = typing();
        post('yatoon_get_available_times', {
            service_id: state.draft.service_id,
            staff_id: state.draft.staff_id === null ? 0 : state.draft.staff_id,
            date: state.draft.date,
            option_ids: JSON.stringify(state.draft.option_ids || [])
        }).then(function (response) {
            pending.parentNode && pending.parentNode.removeChild(pending);
            var times = (response && response.success && response.data && response.data.times) || [];
            // The whole day goes to the model. Capping this at 12 was why the
            // assistant announced that the last opening of the day was at lunchtime.
            state.availableTimes = times.slice(0, 80).map(function (slot) { return slot.display || slot.time; });

            if (!times.length) {
                say(T.noTimes);
                var box = widget();
                var actions = [{ label: T.pickDate, act: 'date' }];
                if (CFG.canWaitlist) { actions.push({ label: T.waitlistBtn, act: 'waitlist' }); }
                chipRow(box, actions, function (item) {
                    clearWidgets();
                    if (item.act === 'waitlist') { return startWaitlist(); }
                    state.draft.date = null;
                    state.availableTimes = [];
                    askDate();
                });
                return;
            }

            renderSlotChoices(
                times,
                function (slot) { return { label: slot.display || slot.time, id: slot.start_at, time: slot.time }; },
                chooseTime,
                state.draft.time_pref
            );
        }).catch(function () {
            pending.parentNode && pending.parentNode.removeChild(pending);
            state.availableTimes = [];
            say(T.networkError);
        });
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
        box.appendChild(el('p', 'ycc-hint', T.contactTitle));
        var form = el('form', 'ycc-contact');

        var fields = [
            { key: 'name', label: T.name, type: 'text', autocomplete: 'name' },
            { key: 'phone', label: T.phone, type: 'tel', autocomplete: 'tel' },
            { key: 'email', label: T.email, type: 'email', autocomplete: 'email' }
        ];
        var inputs = {};
        fields.forEach(function (field) {
            var wrap = el('label', 'ycc-field');
            wrap.appendChild(el('span', 'ycc-field-label', field.label));
            var input = el('input', 'ycc-input');
            input.type = field.type;
            input.required = true;
            input.autocomplete = field.autocomplete;
            // Anything already on file for a signed-in customer is filled in for
            // them. They can still change it - it is only a starting point.
            input.value = state.draft[field.key] || (state.knownCustomer && state.knownCustomer[field.key]) || '';
            wrap.appendChild(input);
            form.appendChild(wrap);
            inputs[field.key] = input;
        });

        var error = el('p', 'ycc-error');
        error.hidden = true;
        form.appendChild(error);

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
            if (name.length < 2) { problem = T.name; }
            else if (digits.length < 10) { problem = T.phone; }
            else if (!/^[^@\s]+@[^@\s]+\.[^@\s]+$/.test(email)) { problem = T.email; }
            if (problem) {
                error.textContent = problem;
                error.hidden = false;
                return;
            }
            state.draft.name = name;
            state.draft.phone = phone;
            state.draft.email = email;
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

        line(T.service, summary.service || '');
        if (summary.options && summary.options.length) { line(T.options, summary.options.join(', ')); }
        line(T.professional, summary.staff || T.anyStaff);
        line(T.when, whenLabel());
        line(T.contact, [draft.name, draft.phone, draft.email].filter(Boolean).join(' · '));

        var total = el('div', 'ycc-card-total');
        total.appendChild(el('span', null, T.total));
        var amount = summary.varies
            ? (summary.price > 0 ? money(summary.price) + '+' : T.priceVaries)
            : money(summary.price);
        total.appendChild(el('strong', null, amount + (summary.duration ? '  ·  ' + summary.duration + ' ' + T.minutes : '')));
        card.appendChild(total);

        var actions = el('div', 'ycc-card-actions');
        var edit = el('button', 'ycc-secondary', T.editBtn);
        edit.type = 'button';
        edit.addEventListener('click', function () {
            clearWidgets();
            say(T.pickDate);
            state.draft.start_at = null;
            state.draft.date = null;
            state.availableTimes = [];
            askDate();
        });
        var confirm = el('button', 'ycc-primary', T.confirmBtn);
        confirm.type = 'button';
        confirm.addEventListener('click', function () { doBooking(confirm); });
        actions.appendChild(edit);
        actions.appendChild(confirm);
        card.appendChild(actions);
        box.appendChild(card);
    }

    function whenLabel() {
        if (!state.draft.start_at) { return ''; }
        var when = new Date(state.draft.start_at);
        if (isNaN(when.getTime())) { return state.draft.date || ''; }
        return when.toLocaleDateString(undefined, { weekday: 'long', month: 'short', day: 'numeric' })
            + ', ' + when.toLocaleTimeString(undefined, { hour: 'numeric', minute: '2-digit' });
    }

    /* The one write in the whole booking flow, and it is the wizard's own
     * endpoint with the wizard's own payload. */
    function doBooking(button) {
        button.disabled = true;
        button.textContent = T.booking;

        post('yatoon_create_booking', {
            service_id: state.draft.service_id,
            staff_id: state.draft.staff_id === null ? 0 : state.draft.staff_id,
            start_at: state.draft.start_at,
            customer_name: state.draft.name,
            customer_email: state.draft.email,
            customer_phone: state.draft.phone,
            selected_options: state.draft.option_ids || [],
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
                return;
            }
            button.disabled = false;
            button.textContent = T.confirmBtn;
            var message = (response && response.data && response.data.message) || T.networkError;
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
            return;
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
                say(response && response.success ? T.waitlistDone
                    : ((response && response.data && response.data.message) || T.networkError));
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
            offerQuickReplies(state.lastTurn.quick_replies || []);
            return starters();
        }
        starters();
    }

    function resetConversation() {
        if (!window.confirm(T.restartConfirm)) { return; }
        if (recognition && (listening || recognitionStarting)) {
            try { recognition.abort(); } catch (error) { /* already ended */ }
        }
        recognition = null;
        listening = false;
        recognitionStarting = false;
        if (voiceWatchdog) { window.clearTimeout(voiceWatchdog); voiceWatchdog = null; }
        if ($mic) {
            $mic.classList.remove('is-listening');
            $mic.setAttribute('aria-pressed', 'false');
        }
        if (window.speechSynthesis) { window.speechSynthesis.cancel(); }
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

    /**
     * A live line under the composer saying what the microphone is doing.
     * Without it, a session that opens the mic and returns nothing looks
     * identical to a session that was never started.
     */
    function showVoiceStatus(text) {
        if (!$voiceStatus) {
            $voiceStatus = el('p', 'ycc-voice-status');
            $voiceStatus.setAttribute('role', 'status');
            $voiceStatus.setAttribute('aria-live', 'polite');
            if ($form && $form.parentNode) {
                $form.parentNode.insertBefore($voiceStatus, $form);
            }
        }
        $voiceStatus.textContent = text || '';
        $voiceStatus.hidden = !text;
        $voiceStatus.classList.add('is-live');
    }

    function hideVoiceStatus() {
        if (!$voiceStatus) { return; }
        $voiceStatus.hidden = true;
        $voiceStatus.classList.remove('is-live');
    }

    function initVoice() {
        // Off unless the owner switched it on. See OPT_VOICE in the PHP: the
        // browsers cannot currently be relied on to deliver a second dictation,
        // and a microphone button that does nothing is worse than none.
        if (!CFG.voice) { return; }
        var Recognition = window.SpeechRecognition || window.webkitSpeechRecognition;
        if (window.speechSynthesis && window.SpeechSynthesisUtterance && $speaker) {
            $speaker.hidden = false;
            $speaker.classList.toggle('is-active', speakReplies);
            $speaker.setAttribute('aria-pressed', speakReplies ? 'true' : 'false');
            $speaker.setAttribute('aria-label', speakReplies ? T.stopReading : T.readAloud);
            $speaker.title = speakReplies ? T.stopReading : T.readAloud;
            $speaker.addEventListener('click', function () {
                speakReplies = !speakReplies;
                $speaker.classList.toggle('is-active', speakReplies);
                $speaker.setAttribute('aria-pressed', speakReplies ? 'true' : 'false');
                $speaker.setAttribute('aria-label', speakReplies ? T.stopReading : T.readAloud);
                $speaker.title = speakReplies ? T.stopReading : T.readAloud;
                if (!speakReplies) { window.speechSynthesis.cancel(); }
                persistState();
            });
        }
        if (!Recognition || !$mic) { return; }

        $mic.hidden = false;
        if ($voiceNote) { $voiceNote.hidden = false; }
        // iOS Safari can leave a SpeechRecognition instance in an ended or
        // starting state after the panel is closed. Create a fresh instance for
        // every recording session and discard it on end so the second tap is as
        // reliable as the first.
        // Put the button back into its idle state no matter how the session
        // ended. Safari can drop a recognition instance without ever firing
        // onend, and the old code then left the mic stuck "listening" forever -
        // which is why the second tap appeared to do nothing.
        function resetMicUi() {
            listening = false;
            recognitionStarting = false;
            recognition = null;
            if (voiceWatchdog) { window.clearTimeout(voiceWatchdog); voiceWatchdog = null; }
            $mic.classList.remove('is-listening');
            $mic.setAttribute('aria-pressed', 'false');
            $mic.setAttribute('aria-label', T.speakMessage);
            $mic.title = T.speakMessage;
            persistState();
        }

        function armWatchdog(ms) {
            if (voiceWatchdog) { window.clearTimeout(voiceWatchdog); }
            voiceWatchdog = window.setTimeout(function () {
                voiceWatchdog = null;
                if (!listening && !recognitionStarting) { return; }
                var heardNothing = !gotResult;
                if (recognition) {
                    try { recognition.abort(); } catch (error) { /* already gone */ }
                }
                lastVoiceEnd = Date.now();
                resetMicUi();
                hideVoiceStatus();

                if (!heardNothing) { return; }
                // The microphone was open and produced nothing. Say so: sitting
                // there with a live recording indicator and no words on screen is
                // the part that leaves someone wondering whether it is broken.
                voiceFailures++;
                if (voiceFailures >= 2) {
                    bubble(T.voiceGiveUp, 'bot');
                    disableVoice();
                } else {
                    bubble(T.voiceNoSpeech, 'bot');
                }
                $input.focus();
            }, ms);
        }

        function newRecognition() {
            var instance = new Recognition();
            instance.continuous = false;
            instance.interimResults = true;
            instance.lang = (document.documentElement.lang || navigator.language || 'en-US').replace('_', '-');
            instance.onstart = function () {
                recognitionStarting = false;
                listening = true;
                gotResult = false;
                voiceBaseText = $input.value.trim();
                $mic.classList.add('is-listening');
                $mic.setAttribute('aria-pressed', 'true');
                $mic.setAttribute('aria-label', T.stopListening);
                $mic.title = T.stopListening;
                showVoiceStatus(T.listening);
                // WebKit has a long-standing bug where a session after the first
                // one opens the microphone - the phone even shows the recording
                // indicator - and then never fires onresult, onerror or onend.
                // Nothing arrives to react to, so the only way out is our own
                // clock: if no words appear, say so instead of sitting silent.
                armWatchdog(SILENCE_MS);
            };
            instance.onresult = function (event) {
                var transcript = '';
                for (var i = 0; i < event.results.length; i++) {
                    transcript += event.results[i][0].transcript;
                }
                gotResult = true;
                voiceFailures = 0;
                $input.value = (voiceBaseText ? voiceBaseText + ' ' : '') + transcript.trim();
                $input.dispatchEvent(new Event('input'));
                showVoiceStatus(T.listening);
                armWatchdog(SILENCE_MS);
                persistState();
            };
            instance.onerror = function (event) {
                var code = event && event.error ? event.error : '';
                if (recognition === instance) { endSession(); }
                if (code === 'not-allowed' || code === 'service-not-allowed') {
                    hideVoiceStatus();
                    bubble(T.voiceBlocked, 'bot');
                    disableVoice();
                    return;
                }
                if (code && code !== 'aborted' && code !== 'no-speech') {
                    hideVoiceStatus();
                    bubble(T.voiceError, 'bot');
                }
            };
            instance.onend = function () {
                if (recognition === instance) { endSession(); }
                $input.focus();
            };
            return instance;
        }

        /** Close out a session and remember when, so the next one can wait. */
        function endSession() {
            lastVoiceEnd = Date.now();
            resetMicUi();
            hideVoiceStatus();
        }

        /** Hide the microphone for the rest of the visit and explain why once. */
        function disableVoice() {
            voiceDisabled = true;
            $mic.hidden = true;
            if ($voiceNote) { $voiceNote.hidden = true; }
        }

        function beginSession() {
            recognition = newRecognition();
            recognitionStarting = true;
            showVoiceStatus(T.voiceStarting);
            // Long enough to outlast the browser's microphone permission prompt
            // on a first-ever use: the customer is reading a dialog, not stalling.
            armWatchdog(START_MS);
            try {
                recognition.start();
            } catch (error) {
                // An already-started error means the previous session has not
                // finished tearing down. Drop it and let them tap again.
                try { recognition.abort(); } catch (ignored) { /* already gone */ }
                endSession();
                bubble(T.voiceError, 'bot');
            }
        }

        function startListening() {
            if (voiceDisabled) { return; }

            // Reading a reply aloud and listening share one audio channel on
            // iPhones, and playback is what leaves recognition open but deaf.
            // Turn reading off the first time the microphone is used rather than
            // let the two quietly break each other.
            if (speakReplies) {
                speakReplies = false;
                if ($speaker) {
                    $speaker.classList.remove('is-active');
                    $speaker.setAttribute('aria-pressed', 'false');
                    $speaker.setAttribute('aria-label', T.readAloud);
                    $speaker.title = T.readAloud;
                }
                bubble(T.voiceMutedReading, 'bot');
            }
            if (window.speechSynthesis) {
                try { window.speechSynthesis.cancel(); } catch (error) { /* not fatal */ }
            }

            // The audio engine needs a moment between sessions. Starting too
            // soon after the last one is the reliable way to get a microphone
            // that is open but deaf.
            var since = Date.now() - lastVoiceEnd;
            if (lastVoiceEnd && since < COOLDOWN_MS) {
                recognitionStarting = true;
                showVoiceStatus(T.voiceStarting);
                armWatchdog(START_MS + COOLDOWN_MS);
                window.setTimeout(function () {
                    if (!recognitionStarting || listening) { return; }
                    recognitionStarting = false;
                    beginSession();
                }, COOLDOWN_MS - since);
                return;
            }
            beginSession();
        }

        $mic.addEventListener('click', function () {
            if (listening || recognitionStarting) {
                var active = recognition;
                if (active) {
                    try {
                        if (listening) { active.stop(); } else { active.abort(); }
                    } catch (error) { /* the browser has already ended it */ }
                }
                // Stopping on purpose is not a failed session: suppress the
                // "I did not catch that" path, then reset without waiting on an
                // onend the browser may never send.
                gotResult = true;
                armWatchdog(1200);
                return;
            }
            startListening();
        });
    }

    /* ------------------------------------------------------------------
     * Panel wiring
     * ------------------------------------------------------------------ */

    function openPanel() {
        $panel.hidden = false;
        $panel.classList.add('is-open');
        $launcher.setAttribute('aria-expanded', 'true');
        document.body.classList.add('ycc-open');
        if (!$log.childNodes.length) { restoreConversationView(); }
        persistState();
        window.setTimeout(function () { $input.focus(); }, 120);
    }

    function closePanel() {
        if (recognition && (listening || recognitionStarting)) {
            try { recognition.abort(); } catch (error) { /* already ended */ }
        }
        recognition = null;
        listening = false;
        recognitionStarting = false;
        if (voiceWatchdog) { window.clearTimeout(voiceWatchdog); voiceWatchdog = null; }
        if ($mic) {
            $mic.classList.remove('is-listening');
            $mic.setAttribute('aria-pressed', 'false');
        }
        if (window.speechSynthesis) { window.speechSynthesis.cancel(); }
        persistState();
        $panel.classList.remove('is-open');
        $launcher.setAttribute('aria-expanded', 'false');
        document.body.classList.remove('ycc-open');
        window.setTimeout(function () { $panel.hidden = true; }, 180);
        $launcher.focus();
    }

    function boot() {
        $panel = document.getElementById('yatoon-concierge-panel');
        $launcher = document.getElementById('yatoon-concierge-launcher');
        if (!$panel || !$launcher) { return; }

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
        $mic = $panel.querySelector('.ycc-mic');
        $speaker = $panel.querySelector('.ycc-audio-toggle');
        $restart = $panel.querySelector('.ycc-restart');
        $voiceNote = $panel.querySelector('.ycc-voice-note');

        var saved = restoreState();
        if (saved) {
            state = saved.state;
            $input.value = saved.input || '';
            $consentBox.checked = !!saved.consent;
            speakReplies = !!saved.speakReplies;
        }
        initVoice();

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
        var $close = $panel.querySelector('.ycc-close');
        if ($close) { $close.addEventListener('click', closePanel); }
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
