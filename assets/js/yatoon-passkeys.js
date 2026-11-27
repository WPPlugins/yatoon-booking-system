/**
 * Passkey sign-in for the Yatoon customer portal.
 * Works next to customer-portal.js: it only adds passkey parts to the screens that script draws.
 */
(function () {
    'use strict';

    var cfg = window.yatoonPortal;
    var wrap = document.getElementById('sbs-portal-wrap');
    if (!cfg || !wrap) return;

    var D = 'yatoon-booking-system';
    var __ = (window.wp && wp.i18n && wp.i18n.__) ? function (s) { return wp.i18n.__(s, D); } : function (s) { return s; };
    var supported = !!(window.PublicKeyCredential && navigator.credentials && window.isSecureContext);
    if (!supported) return;

    var DISMISS_KEY = 'yatoon_passkey_prompt_dismissed';
    var platformReady = false;
    var busy = false;
    var status = null;       // { eligible, passkeys, offer } for the signed-in customer
    var statusLoading = false;
    var offerShown = false;

    function $(sel, root) { return (root || document).querySelector(sel); }
    function $all(sel, root) { return Array.prototype.slice.call((root || document).querySelectorAll(sel)); }
    function el(tag, cls, text) {
        var node = document.createElement(tag);
        if (cls) node.className = cls;
        if (text != null) node.textContent = text;
        return node;
    }

    function toBuffer(b64u) {
        var b64 = String(b64u).replace(/-/g, '+').replace(/_/g, '/');
        while (b64.length % 4) b64 += '=';
        var bin = atob(b64), out = new Uint8Array(bin.length);
        for (var i = 0; i < bin.length; i++) out[i] = bin.charCodeAt(i);
        return out.buffer;
    }
    function toB64u(buf) {
        if (!buf) return '';
        var bytes = new Uint8Array(buf), bin = '';
        for (var i = 0; i < bytes.length; i++) bin += String.fromCharCode(bytes[i]);
        return btoa(bin).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');
    }

    function post(action, data) {
        var body = new FormData();
        body.append('action', action);
        body.append('nonce', cfg.nonce || '');
        Object.keys(data || {}).forEach(function (k) { body.append(k, data[k]); });
        return fetch(cfg.ajaxurl, { method: 'POST', body: body, credentials: 'same-origin' })
            .then(function (r) { return r.json(); })
            .then(function (res) {
                if (!res || !res.success) {
                    var msg = res && res.data && typeof res.data.message === 'string' ? res.data.message : __('Something went wrong. Please try again.');
                    var err = new Error(msg);
                    err.server = true;
                    throw err;
                }
                return res.data || {};
            });
    }

    function deviceLabel() {
        var ua = navigator.userAgent || '';
        if (/iPhone/.test(ua)) return 'iPhone';
        if (/iPad/.test(ua) || (/Macintosh/.test(ua) && navigator.maxTouchPoints > 1)) return 'iPad';
        if (/Android/.test(ua)) return 'Android';
        if (/Macintosh|Mac OS X/.test(ua)) return 'Mac';
        if (/Windows/.test(ua)) return 'Windows';
        if (/CrOS/.test(ua)) return 'Chromebook';
        if (/Linux/.test(ua)) return 'Linux';
        return __('This device');
    }

    function friendlyError(err, fallback) {
        var name = err && err.name;
        if (name === 'NotAllowedError' || name === 'AbortError') return __('Passkey request was cancelled.');
        if (name === 'InvalidStateError') return __('This device already has a passkey for your account.');
        if (name === 'SecurityError') return __('Passkeys are not available on this page address.');
        return (err && err.server && err.message) ? err.message : fallback;
    }

    function setMsg(node, text, isError) {
        if (!node) return;
        node.setAttribute('role', isError ? 'alert' : 'status');
        node.textContent = text || '';
        node.classList.remove('success', 'error');
        if (text) node.classList.add(isError ? 'error' : 'success');
    }

    function dismissed() {
        try { return window.localStorage.getItem(DISMISS_KEY) === '1'; } catch (e) { return false; }
    }
    function dismiss() {
        try { window.localStorage.setItem(DISMISS_KEY, '1'); } catch (e) {}
    }

    function icon() {
        var ns = 'http://www.w3.org/2000/svg';
        var svg = document.createElementNS(ns, 'svg');
        svg.setAttribute('viewBox', '0 0 24 24');
        svg.setAttribute('width', '20');
        svg.setAttribute('height', '20');
        svg.setAttribute('aria-hidden', 'true');
        svg.setAttribute('focusable', 'false');
        svg.setAttribute('fill', 'none');
        svg.setAttribute('stroke', 'currentColor');
        svg.setAttribute('stroke-width', '2');
        svg.setAttribute('stroke-linecap', 'round');
        svg.setAttribute('stroke-linejoin', 'round');
        [['circle', { cx: 9, cy: 8, r: 4 }], ['path', { d: 'M2 21a7 7 0 0 1 11-5.7' }], ['circle', { cx: 18, cy: 13, r: 2.5 }], ['path', { d: 'M18 15.5V21l-1.5-1.5M18 18.5h1.5' }]].forEach(function (part) {
            var node = document.createElementNS(ns, part[0]);
            Object.keys(part[1]).forEach(function (k) { node.setAttribute(k, part[1][k]); });
            svg.appendChild(node);
        });
        return svg;
    }

    /* ── Sign in ─────────────────────────────────────────────────────── */

    function signIn(button) {
        if (busy) return;
        busy = true;
        button.disabled = true;
        var card = button.closest('.sbs-portal-login');
        var msg = card ? $('.sbs-portal-msg', card) : null;
        setMsg(msg, '', false);
        var token = '';
        post('yatoon_portal_passkey_login_options')
            .then(function (data) {
                token = data.token;
                var pk = data.publicKey;
                pk.challenge = toBuffer(pk.challenge);
                return navigator.credentials.get({ publicKey: pk });
            })
            .then(function (cred) {
                setMsg(msg, __('Signing in...'), false);
                return post('yatoon_portal_passkey_login', {
                    token: token,
                    id: cred.id,
                    clientDataJSON: toB64u(cred.response.clientDataJSON),
                    authenticatorData: toB64u(cred.response.authenticatorData),
                    signature: toB64u(cred.response.signature),
                    userHandle: toB64u(cred.response.userHandle)
                });
            })
            .then(function () {
                if (cfg.returnUrl) { window.location.assign(cfg.returnUrl); return; }
                window.location.reload();
            })
            .catch(function (err) {
                var text = (err && (err.name === 'NotAllowedError' || err.name === 'AbortError'))
                    ? __('No passkey was used. If you have not added one yet, sign in with a code, Google or Apple first, then add a passkey from your account.')
                    : friendlyError(err, __('Could not sign you in.'));
                setMsg(msg, text, true);
                busy = false;
                button.disabled = false;
            });
    }

    function addSignIn(card) {
        var box = el('div', 'yatoon-pk-signin');
        var button = el('button', 'sbs-portal-btn yatoon-pk-login');
        button.type = 'button';
        button.appendChild(icon());
        button.appendChild(el('span', '', __('Sign in with a passkey')));
        box.appendChild(button);
        box.appendChild(el('p', 'yatoon-pk-hint', __('Use Face ID, Touch ID, or your screen lock. No code needed.')));
        var divider = el('div', 'sbs-portal-login-divider');
        divider.appendChild(el('span', '', __('or')));
        box.appendChild(divider);
        var anchor = $('.sbs-portal-social-signin', card) || $('.sbs-portal-auth-tabs', card) || $('.sbs-portal-msg', card);
        if (anchor) card.insertBefore(box, anchor); else card.appendChild(box);
    }

    /* ── Add, list, remove ───────────────────────────────────────────── */

    function addPasskey(button) {
        if (busy) return;
        busy = true;
        $all('.yatoon-pk-add').forEach(function (b) { b.disabled = true; });
        var holder = button.closest('.yatoon-pk-section, .yatoon-pk-prompt, .yatoon-pk-toast');
        var msg = holder ? $('.yatoon-pk-msg', holder) : null;
        setMsg(msg, '', false);
        var token = '';
        post('yatoon_portal_passkey_register_options')
            .then(function (data) {
                token = data.token;
                var pk = data.publicKey;
                pk.challenge = toBuffer(pk.challenge);
                pk.user.id = toBuffer(pk.user.id);
                pk.excludeCredentials = (pk.excludeCredentials || []).map(function (c) { return { type: c.type, id: toBuffer(c.id) }; });
                return navigator.credentials.create({ publicKey: pk });
            })
            .then(function (cred) {
                return post('yatoon_portal_passkey_register', {
                    token: token,
                    clientDataJSON: toB64u(cred.response.clientDataJSON),
                    attestationObject: toB64u(cred.response.attestationObject),
                    label: deviceLabel()
                });
            })
            .then(function (data) {
                if (status) status.passkeys = data.passkeys || [];
                var text = __('Passkey added. Next time, tap “Sign in with a passkey”.');
                renderList();
                $all('.yatoon-pk-msg').forEach(function (m) { if (m.closest('.yatoon-pk-section')) setMsg(m, text, false); });
                if (holder && holder.classList.contains('yatoon-pk-toast')) {
                    setMsg(msg, text, false);
                    $all('.yatoon-pk-actions', holder).forEach(function (a) { a.hidden = true; });
                    setTimeout(closeToast, 3500);
                } else if (holder && holder.classList.contains('yatoon-pk-prompt')) {
                    holder.parentNode.removeChild(holder);
                }
                closeToastIfIdle();
            })
            .catch(function (err) {
                setMsg(msg, friendlyError(err, __('This device could not create a passkey. Please try again or use another device.')), true);
            })
            .then(function () {
                busy = false;
                $all('.yatoon-pk-add').forEach(function (b) { b.disabled = false; });
            });
    }

    function removePasskey(button) {
        // Two taps instead of a browser dialog: the first one asks, the second removes.
        if (button.getAttribute('data-confirm') !== '1') {
            button.setAttribute('data-confirm', '1');
            button.textContent = __('Tap again to remove');
            setTimeout(function () {
                if (button.isConnected) { button.removeAttribute('data-confirm'); button.textContent = __('Remove'); }
            }, 4000);
            return;
        }
        button.disabled = true;
        var msg = $('.yatoon-pk-section .yatoon-pk-msg');
        post('yatoon_portal_passkey_delete', { id: button.getAttribute('data-id') })
            .then(function (data) {
                if (status) status.passkeys = data.passkeys || [];
                renderList();
                setMsg(msg, __('Passkey removed. You can still delete it from your device settings.'), false);
            })
            .catch(function (err) { button.disabled = false; setMsg(msg, err.message, true); });
    }

    function formatDate(iso) {
        var d = new Date(iso);
        if (isNaN(d.getTime())) return '';
        try { return d.toLocaleDateString(document.documentElement.lang || undefined, { year: 'numeric', month: 'short', day: 'numeric' }); }
        catch (e) { return d.toDateString(); }
    }

    function renderList() {
        var list = $('.yatoon-pk-list');
        if (!list || !status) return;
        list.textContent = '';
        (status.passkeys || []).forEach(function (key) {
            var li = el('li', 'yatoon-pk-item');
            var info = el('div', 'yatoon-pk-info');
            info.appendChild(el('strong', '', key.label || __('Passkey')));
            var meta = __('Added') + ' ' + formatDate(key.created);
            if (key.lastUsed) meta += ' · ' + __('Last used') + ' ' + formatDate(key.lastUsed);
            info.appendChild(el('span', '', meta));
            var remove = el('button', 'yatoon-pk-remove', __('Remove'));
            remove.type = 'button';
            remove.setAttribute('data-id', key.id);
            li.appendChild(info);
            li.appendChild(remove);
            list.appendChild(li);
        });
    }

    function addSection(profile) {
        var section = el('section', 'yatoon-pk-section');
        section.appendChild(el('h4', '', __('Passkeys')));
        section.appendChild(el('p', 'yatoon-pk-hint', __('Sign in with Face ID, Touch ID, or your screen lock instead of a code. Passkeys stay on your devices.')));
        section.appendChild(el('ul', 'yatoon-pk-list'));
        var add = el('button', 'sbs-portal-btn-sm sbs-portal-btn-outline yatoon-pk-add', __('Add a passkey'));
        add.type = 'button';
        section.appendChild(add);
        var msg = el('p', 'sbs-portal-msg yatoon-pk-msg');
        msg.setAttribute('aria-live', 'polite');
        section.appendChild(msg);
        var note = $('.sbs-portal-privacy-note', profile);
        if (note) profile.insertBefore(section, note); else profile.appendChild(section);
        renderList();
    }

    function promptCard() {
        var card = el('div', 'yatoon-pk-prompt');
        var badge = el('div', 'yatoon-pk-badge');
        badge.appendChild(icon());
        card.appendChild(badge);
        var text = el('div', 'yatoon-pk-text');
        text.appendChild(el('strong', '', __('Sign in faster next time')));
        text.appendChild(el('span', '', __('Add a passkey to sign in with Face ID, Touch ID, or your screen lock.')));
        var actions = el('div', 'yatoon-pk-actions');
        var add = el('button', 'sbs-portal-btn-sm yatoon-pk-add', __('Add a passkey'));
        add.type = 'button';
        var later = el('button', 'sbs-portal-btn-sm sbs-portal-btn-outline yatoon-pk-dismiss', __('Not now'));
        later.type = 'button';
        actions.appendChild(add);
        actions.appendChild(later);
        text.appendChild(actions);
        var msg = el('span', 'sbs-portal-msg yatoon-pk-msg');
        msg.setAttribute('aria-live', 'polite');
        text.appendChild(msg);
        card.appendChild(text);
        return card;
    }

    function wantsOffer() {
        return !!(status && status.eligible && platformReady && !(status.passkeys || []).length && !dismissed());
    }

    function addPrompt(header) {
        if (!wantsOffer() || $('.yatoon-pk-prompt') || $('.yatoon-pk-toast')) return;
        var after = header.nextElementSibling && header.nextElementSibling.classList.contains('sbs-portal-link-account') ? header.nextElementSibling : header;
        after.parentNode.insertBefore(promptCard(), after.nextSibling);
    }

    // Right after a sign-in, offer a passkey once at the bottom of the screen.
    function showToast() {
        if (offerShown || !wantsOffer() || $('.yatoon-pk-toast')) return;
        offerShown = true;
        var toast = promptCard();
        toast.className = 'yatoon-pk-toast';
        toast.setAttribute('role', 'region');
        toast.setAttribute('aria-label', __('Sign in faster next time'));
        document.body.appendChild(toast);
        var prompt = $('.yatoon-pk-prompt');
        if (prompt) prompt.parentNode.removeChild(prompt);
    }
    function closeToast() {
        var toast = $('.yatoon-pk-toast');
        if (toast && toast.parentNode) toast.parentNode.removeChild(toast);
    }
    function closeToastIfIdle() {
        var toast = $('.yatoon-pk-toast');
        if (toast && !$('.yatoon-pk-msg.success', toast)) closeToast();
    }

    /* ── Wiring ──────────────────────────────────────────────────────── */

    function loadStatus() {
        if (statusLoading) return;
        statusLoading = true;
        post('yatoon_portal_passkey_status')
            .then(function (data) {
                status = data;
                statusLoading = false;
                decorate();
                if (data.offer) showToast();
            })
            .catch(function () { statusLoading = false; });
    }

    function decorate() {
        var inner = document.getElementById('sbs-portal-inner');
        if (!inner) return;
        var login = $('.sbs-portal-login', inner);
        if (login && !login.classList.contains('sbs-portal-register') && !$('.yatoon-pk-signin', login)) {
            addSignIn(login);
        }
        var header = $('.sbs-portal-header', inner);
        if (!header) {
            if (!login) return;   // Still loading.
            status = null;        // Signed out.
            closeToast();
            return;
        }
        if (!status) { loadStatus(); return; }
        if (!status.eligible) return;
        addPrompt(header);
        var profile = $('.sbs-portal-profile', inner);
        if (profile && !$('.yatoon-pk-section', profile)) addSection(profile);
    }

    document.addEventListener('click', function (e) {
        var t = e.target && e.target.closest ? e.target : null;
        if (!t) return;
        var btn;
        if ((btn = t.closest('.yatoon-pk-login'))) { e.preventDefault(); signIn(btn); return; }
        if ((btn = t.closest('.yatoon-pk-add'))) { e.preventDefault(); addPasskey(btn); return; }
        if ((btn = t.closest('.yatoon-pk-remove'))) { e.preventDefault(); removePasskey(btn); return; }
        if (t.closest('.yatoon-pk-dismiss')) {
            dismiss();
            closeToast();
            var prompt = $('.yatoon-pk-prompt');
            if (prompt) prompt.parentNode.removeChild(prompt);
        }
    });

    var pending = false;
    var observer = new MutationObserver(function () {
        if (pending) return;
        pending = true;
        setTimeout(function () { pending = false; decorate(); }, 0);
    });
    observer.observe(wrap, { childList: true, subtree: true });

    if (PublicKeyCredential.isUserVerifyingPlatformAuthenticatorAvailable) {
        PublicKeyCredential.isUserVerifyingPlatformAuthenticatorAvailable()
            .then(function (ok) {
                platformReady = !!ok;
                if (status && status.offer) showToast();
                decorate();
            })
            .catch(function () {});
    }
    decorate();
})();
