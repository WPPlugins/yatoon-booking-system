(function ($) {
    'use strict';

    if (typeof window.yatoonShareData === 'undefined') return;

    const config = window.yatoonShareData;
    const strings = config.strings || {};
    function sharePageLabel() {
        const configured = strings.sharePage || 'Share booking page';
        if (configured !== 'Share booking page') return configured;
        return window.wp && window.wp.i18n && typeof window.wp.i18n.__ === 'function'
            ? window.wp.i18n.__( 'Share booking page', 'yatoon-booking-system' ) : configured;
    }
    const params = new URLSearchParams(window.location.search || '');
    const incomingToken = cleanToken(params.get('yatoon_share'));
    const incomingChannel = cleanChannel(params.get('ys_source'));
    const shareIcon = '<svg viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M18 8a3 3 0 1 0-2.83-4 3 3 0 0 0 .12.83L8.91 8.02a3 3 0 0 0-4.08-.31 3 3 0 1 0 4.08 4.27l6.38 3.19A3 3 0 0 0 15 16a3 3 0 1 0 .83-2.07l-6.38-3.19a3.1 3.1 0 0 0 0-1.48l6.38-3.19A3 3 0 0 0 18 8Z"/></svg>';
    let activeShare = null;
    let modalReturnFocus = null;
    let decorateTimer = null;
    let readyHeld = false;
    let readyReleased = false;
    let lastSelection = [];
    let qrPromise = null;

    function cleanToken(value) {
        value = String(value || '').toLowerCase().replace(/[^a-z0-9]/g, '');
        return /^[a-z0-9]{16,64}$/.test(value) ? value : '';
    }

    function cleanChannel(value) {
        value = String(value || '').toLowerCase();
        return ['link', 'copy', 'native', 'qr', 'friend'].includes(value) ? value : 'link';
    }

    function sessionId() {
        try {
            let value = sessionStorage.getItem('yatoon_share_session');
            if (!/^[a-f0-9]{24,64}$/.test(value || '')) {
                const bytes = new Uint8Array(16);
                window.crypto.getRandomValues(bytes);
                value = Array.from(bytes, byte => byte.toString(16).padStart(2, '0')).join('');
                sessionStorage.setItem('yatoon_share_session', value);
            }
            return value;
        } catch (ignore) {
            return String(Date.now()) + Math.random().toString(16).slice(2);
        }
    }

    function storeContext(data) {
        const context = {
            token: cleanToken(data.token),
            channel: cleanChannel(data.channel),
            type: String(data.type || 'look'),
            session: sessionId(),
            createdAt: Date.now()
        };
        activeShare = context;
        try { sessionStorage.setItem('yatoon_share_context', JSON.stringify(context)); } catch (ignore) {}
    }

    function loadContext() {
        if (activeShare) return activeShare;
        try {
            const value = JSON.parse(sessionStorage.getItem('yatoon_share_context') || 'null');
            if (value && cleanToken(value.token) && value.createdAt && Date.now() - value.createdAt < 2 * 60 * 60 * 1000) {
                value.token = cleanToken(value.token);
                value.channel = cleanChannel(value.channel);
                value.session = /^[a-f0-9]{16,64}$/.test(value.session || '') ? value.session : sessionId();
                activeShare = value;
            }
        } catch (ignore) {}
        return activeShare;
    }

    function replaceBookingParams(data) {
        const url = new URL(window.location.href);
        url.searchParams.set('yatoon_share', data.token);
        url.searchParams.set('ys_source', cleanChannel(data.channel));
        if (data.serviceId) url.searchParams.set('yatoon_service', String(data.serviceId));
        if (data.staffId) url.searchParams.set('yatoon_staff', String(data.staffId));
        window.history.replaceState({}, '', url.toString());
    }

    function applyIncoming(data) {
        storeContext(data);
        if (data.mode === 'instant') {
            replaceBookingParams(data);
        } else if (data.mode === 'preset' && Array.isArray(data.services)) {
            const request = {
                version: 1,
                createdAt: Date.now(),
                services: data.services,
                groupIntent: !!data.groupIntent,
                shareToken: data.token
            };
            window.yatoonPendingRebookRequest = request;
            try { sessionStorage.setItem('yatoon_rebook_request', JSON.stringify(request)); } catch (ignore) {}
        }
        window.yatoonIncomingShare = data;
    }

    function releaseReady() {
        if (!readyHeld || readyReleased) return;
        readyReleased = true;
        $.holdReady(false);
    }

    if (incomingToken && typeof $.holdReady === 'function') {
        $.holdReady(true);
        readyHeld = true;
    }

    window.yatoonShareReady = incomingToken
        ? $.ajax({
            url: config.ajaxUrl,
            method: 'POST',
            timeout: 8000,
            data: {
                action: 'yatoon_resolve_share',
                nonce: config.nonce,
                token: incomingToken,
                channel: incomingChannel
            }
        }).then(function (response) {
            if (response && response.success && response.data) applyIncoming(response.data);
            return response;
        }).catch(function () { return null; }).always(releaseReady)
        : Promise.resolve(null);

    if (readyHeld) window.setTimeout(releaseReady, 8500);

    function genericGuestLabels(items) {
        const mapping = {};
        let nextGuest = 1;
        return items.map(function (item) {
            const original = String(item.guest || item.guestLabel || 'Me').trim();
            let generic = 'Me';
            if (original && original.toLowerCase() !== 'me') {
                if (!mapping[original]) mapping[original] = 'Guest ' + nextGuest++;
                generic = mapping[original];
            }
            item.guest = generic;
            return item;
        });
    }

    function selectionToItem(entry) {
        if (!entry || !entry.service || !parseInt(entry.service.id, 10)) return null;
        const options = Array.isArray(entry.options) ? entry.options : [];
        return {
            service_id: parseInt(entry.service.id, 10),
            staff_id: entry.staff ? (parseInt(entry.staff.id, 10) || 0) : 0,
            option_ids: options.map(option => parseInt(option.id, 10)).filter(Boolean).slice(0, 24),
            options_complete: entry.optionsComplete !== false,
            guest: entry.guestLabel || 'Me'
        };
    }

    function collectSelections() {
        const form = window._sbsFormInstance;
        if (!form) return [];
        let entries = [];
        (form.bookingCart || []).forEach(function (cartItem) {
            if (Array.isArray(cartItem.services)) entries = entries.concat(cartItem.services);
            else if (cartItem.service) entries.push(cartItem);
        });
        if (!entries.length) entries = (form.pendingServices || []).slice();
        if (form.selectedService) {
            const current = {
                service: form.selectedService,
                options: form.selectedOptions || [],
                optionsComplete: form.currentStep > 2,
                staff: form.selectedStaff || null,
                guestLabel: form._nextGuestLabel || 'Me'
            };
            if (!entries.some(entry => entry.service && String(entry.service.id) === String(current.service.id) && String(entry.guestLabel || 'Me') === String(current.guestLabel))) {
                entries.push(current);
            }
        }
        const items = genericGuestLabels(entries.map(selectionToItem).filter(Boolean).slice(0, 8));
        if (items.length) lastSelection = items;
        return items;
    }

    function captureSelections() {
        const items = collectSelections();
        if (!items.length) return;
        lastSelection = items;
        try { sessionStorage.setItem('yatoon_last_share_selection', JSON.stringify(items)); } catch (ignore) {}
    }

    function savedSelections() {
        const current = collectSelections();
        if (current.length) return current;
        try {
            const saved = JSON.parse(sessionStorage.getItem('yatoon_last_share_selection') || '[]');
            return Array.isArray(saved) ? saved.slice(0, 8) : [];
        } catch (ignore) { return []; }
    }

    function selectionForSharing(items) {
        return (items || []).map(function (item) {
            return Object.assign({}, item, {
                staff_id: 0,
                guest: 'Me'
            });
        });
    }

    function selectionShareLabel(items) {
        return (items || []).length === 1
            ? ((strings.shareService && strings.shareService !== 'Share this service') ? strings.shareService : (window.wp && window.wp.i18n ? window.wp.i18n.__( 'Share this service', 'yatoon-booking-system' ) : 'Share this service'))
            : (strings.shareServices || 'Share these services');
    }

    function bookingPageUrl() {
        return document.querySelector('.sbs-booking-container') ? window.location.href : '';
    }

    function plainBookingPageUrl() {
        const url = new URL(config.bookingUrl || window.location.href, window.location.href);
        ['yatoon_share', 'ys_source', 'yatoon_service', 'service_id', 'yatoon_staff', 'staff_id'].forEach(function (key) {
            url.searchParams.delete(key);
        });
        const locationId = currentLocationId();
        if (locationId) url.searchParams.set('yatoon_location', String(locationId));
        return url.toString();
    }

    function shareBookingPage(trigger) {
        openModal({
            token: '',
            url: plainBookingPageUrl(),
            title: sharePageLabel(),
            help: strings.pageShareHelp || 'Share this booking page so someone can choose their own services, professional, and time.'
        }, trigger);
    }

    function createShare(type, items, trigger) {
        items = genericGuestLabels((items || []).filter(Boolean).slice(0, 8));
        if (!items.length) {
            showNotice(strings.empty || 'Choose at least one service before sharing.');
            return;
        }
        if (trigger) trigger.disabled = true;
        $.ajax({
            url: config.ajaxUrl,
            method: 'POST',
            data: {
                action: 'yatoon_create_share',
                nonce: config.nonce,
                type: type,
                items: JSON.stringify(items),
                location_id: currentLocationId(),
                page_url: bookingPageUrl()
            }
        }).done(function (response) {
            if (!response || !response.success || !response.data) {
                showNotice(response && response.data && response.data.message ? response.data.message : strings.error, true);
                return;
            }
            openModal(response.data, trigger);
        }).fail(function (xhr) {
            const message = xhr.responseJSON && xhr.responseJSON.data && xhr.responseJSON.data.message;
            showNotice(message || strings.error || 'The share link could not be created.', true);
        }).always(function () {
            if (trigger) trigger.disabled = false;
        });
    }

    function currentLocationId() {
        const form = window._sbsFormInstance;
        if (form && form.selectedLocation) return parseInt(form.selectedLocation.id || form.selectedLocation, 10) || 0;
        if (window.yatoonData && window.yatoonData.locationId) return parseInt(window.yatoonData.locationId, 10) || 0;
        return parseInt($('.sbs-booking-container').data('location-id'), 10) || 0;
    }

    function channelUrl(base, channel) {
        const url = new URL(base, window.location.href);
        url.searchParams.set('ys_source', cleanChannel(channel));
        return url.toString();
    }

    function track(token, event, channel) {
        if (!cleanToken(token)) return;
        $.post(config.ajaxUrl, {
            action: 'yatoon_track_share',
            nonce: config.nonce,
            token: token,
            event: event,
            channel: channel
        });
    }

    function ensureModal() {
        let modal = document.getElementById('yatoon-share-modal');
        if (modal) return modal;
        modal = document.createElement('div');
        modal.id = 'yatoon-share-modal';
        modal.className = 'yatoon-share-modal';
        modal.hidden = true;
        modal.innerHTML = '<div class="yatoon-share-backdrop" data-yatoon-share-close></div>' +
            '<section class="yatoon-share-dialog" role="dialog" aria-modal="true" aria-labelledby="yatoon-share-title">' +
            '<button type="button" class="yatoon-share-close" data-yatoon-share-close aria-label="' + escapeHtml(strings.close || 'Close') + '">&#215;</button>' +
            '<div class="yatoon-share-kicker">Share &amp; Book</div>' +
            '<h2 id="yatoon-share-title"></h2><p class="yatoon-share-help">' + escapeHtml(strings.shareHelp || 'Anyone with this link can review and change the selection before choosing a time.') + '</p>' +
            '<div class="yatoon-share-actions">' +
            '<button type="button" class="yatoon-share-action is-primary" data-yatoon-share-native>' + shareIcon + '<span>' + escapeHtml(strings.nativeShare || 'Share to an app') + '</span></button>' +
            '<button type="button" class="yatoon-share-action" data-yatoon-share-copy><span class="yatoon-share-action-icon">&#128279;</span><span>' + escapeHtml(strings.copyLink || 'Copy link') + '</span></button>' +
            '<button type="button" class="yatoon-share-action" data-yatoon-share-qr><span class="yatoon-share-action-icon">&#9638;</span><span>' + escapeHtml(strings.showQr || 'Show QR code') + '</span></button>' +
            '</div><div class="yatoon-share-qr" hidden><div data-yatoon-share-qr-image></div><button type="button" class="yatoon-share-download" data-yatoon-share-download>' + escapeHtml(strings.downloadQr || 'Download QR') + '</button></div>' +
            '<div class="yatoon-share-live" role="status" aria-live="polite"></div></section>';
        document.body.appendChild(modal);
        return modal;
    }

    function openModal(data, trigger) {
        const modal = ensureModal();
        modalReturnFocus = trigger || document.activeElement;
        modal.dataset.token = data.token;
        modal.dataset.url = data.url;
        modal.dataset.title = data.title || config.businessName || 'Booking';
        modal.querySelector('#yatoon-share-title').textContent = data.title || selectionShareLabel(savedSelections());
        modal.querySelector('.yatoon-share-help').textContent = data.help || strings.shareHelp || '';
        modal.querySelector('[data-yatoon-share-native]').hidden = typeof navigator.share !== 'function';
        modal.querySelector('.yatoon-share-qr').hidden = true;
        modal.querySelector('[data-yatoon-share-qr-image]').innerHTML = '';
        modal.querySelector('.yatoon-share-live').textContent = '';
        modal.hidden = false;
        document.documentElement.classList.add('yatoon-share-open');
        window.setTimeout(function () {
            const first = modal.querySelector('button:not([hidden])');
            if (first) first.focus();
        }, 0);
    }

    function closeModal() {
        const modal = document.getElementById('yatoon-share-modal');
        if (!modal || modal.hidden) return;
        modal.hidden = true;
        document.documentElement.classList.remove('yatoon-share-open');
        if (modalReturnFocus && typeof modalReturnFocus.focus === 'function') modalReturnFocus.focus();
    }

    function modalData() {
        const modal = ensureModal();
        return { modal: modal, token: modal.dataset.token, url: modal.dataset.url, title: modal.dataset.title };
    }

    function copyText(value) {
        if (navigator.clipboard && window.isSecureContext) return navigator.clipboard.writeText(value);
        return new Promise(function (resolve, reject) {
            const area = document.createElement('textarea');
            area.value = value;
            area.setAttribute('readonly', '');
            area.style.position = 'fixed';
            area.style.opacity = '0';
            document.body.appendChild(area);
            area.select();
            try { document.execCommand('copy') ? resolve() : reject(new Error('copy')); }
            catch (error) { reject(error); }
            area.remove();
        });
    }

    function loadQr() {
        if (typeof window.qrcode === 'function') return Promise.resolve();
        if (qrPromise) return qrPromise;
        qrPromise = new Promise(function (resolve, reject) {
            const script = document.createElement('script');
            script.src = config.qrUrl;
            script.async = true;
            script.onload = function () { typeof window.qrcode === 'function' ? resolve() : reject(new Error('qr')); };
            script.onerror = reject;
            document.head.appendChild(script);
        });
        return qrPromise;
    }

    function renderQr(data) {
        const url = channelUrl(data.url, 'qr');
        const target = data.modal.querySelector('[data-yatoon-share-qr-image]');
        if (target.querySelector('svg')) return Promise.resolve();
        target.textContent = strings.creating || 'Creating your link...';
        return loadQr().then(function () {
            const qr = window.qrcode(0, 'M');
            qr.addData(url);
            qr.make();
            target.innerHTML = qr.createSvgTag({ cellSize: 5, margin: 12, scalable: true });
        }).catch(function () {
            target.textContent = url;
            throw new Error('qr');
        });
    }

    function downloadQr(data) {
        renderQr(data).then(function () {
            const svg = data.modal.querySelector('[data-yatoon-share-qr-image] svg');
            if (!svg) return;
            const blob = new Blob([new XMLSerializer().serializeToString(svg)], { type: 'image/svg+xml;charset=utf-8' });
            const href = URL.createObjectURL(blob);
            const link = document.createElement('a');
            link.href = href;
            link.download = 'yatoon-booking-qr.svg';
            document.body.appendChild(link);
            link.click();
            link.remove();
            window.setTimeout(function () { URL.revokeObjectURL(href); }, 1000);
            track(data.token, 'qr_download', 'qr');
        }).catch(function () { showNotice(strings.error, true); });
    }

    function showNotice(message, isError) {
        let notice = document.getElementById('yatoon-share-notice');
        if (!notice) {
            notice = document.createElement('div');
            notice.id = 'yatoon-share-notice';
            notice.className = 'yatoon-share-notice';
            notice.setAttribute('role', 'status');
            notice.setAttribute('aria-live', 'polite');
            document.body.appendChild(notice);
        }
        notice.textContent = message || '';
        notice.classList.toggle('is-error', !!isError);
        notice.classList.add('is-visible');
        window.clearTimeout(notice._timer);
        notice._timer = window.setTimeout(function () { notice.classList.remove('is-visible'); }, 3200);
    }

    function showIncomingBanner() {
        const data = window.yatoonIncomingShare;
        const container = document.querySelector('.sbs-booking-container');
        if (!data || !container || document.querySelector('.yatoon-share-banner')) return;
        const banner = document.createElement('div');
        banner.className = 'yatoon-share-banner';
        banner.setAttribute('role', 'status');
        const title = strings.sharedTitle;
        let message = strings.sharedMessage;
        if (data.partial) message = strings.unavailable;
        banner.innerHTML = '<span class="yatoon-share-banner-icon" aria-hidden="true">&#10024;</span><div><strong>' + escapeHtml(title || 'Selected for you') + '</strong><span>' + escapeHtml(message || '') + '</span></div>';
        container.parentNode.insertBefore(banner, container);
    }

    function decorateCards() {
        decorateBookingPageAction();
        decorateSuccessActions();
    }

    function decorateBookingPageAction() {
        const step = document.querySelector('.sbs-step-2');
        if (!step || step.querySelector('.yatoon-share-page-actions')) return;
        const actions = document.createElement('div');
        actions.className = 'yatoon-share-page-actions';
        actions.innerHTML = '<button type="button" class="yatoon-share-pill" data-yatoon-share-page>' + shareIcon + '<span>' + escapeHtml(sharePageLabel()) + '</span></button>';
        const heading = step.querySelector('.sbs-step-section-title');
        if (heading) heading.insertAdjacentElement('afterend', actions);
        else step.insertBefore(actions, step.firstChild);
    }

    function decorateSuccessActions() {
        const success = document.getElementById('sbs-success-actions');
        if (!success || success.querySelector('[data-yatoon-share-look]')) return;
        if (!savedSelections().length) return;
        const button = document.createElement('button');
        button.type = 'button';
        button.className = 'sbs-success-action-link';
        button.setAttribute('data-yatoon-share-look', '');
        button.textContent = selectionShareLabel(savedSelections());
        success.appendChild(button);
        activeShare = null;
        try { sessionStorage.removeItem('yatoon_share_context'); } catch (ignore) {}
    }

    function scheduleDecorate() {
        window.clearTimeout(decorateTimer);
        decorateTimer = window.setTimeout(decorateCards, 40);
    }

    function escapeHtml(value) {
        const span = document.createElement('span');
        span.textContent = String(value || '');
        return span.innerHTML;
    }

    $.ajaxPrefilter(function (options, originalOptions) {
        const context = loadContext();
        if (!context) return;
        let data = originalOptions.data;
        const isBooking = (typeof data === 'string' && /(?:^|&)action=yatoon_create_booking(?:&|$)/.test(data)) ||
            (data && typeof data === 'object' && !(data instanceof FormData) && data.action === 'yatoon_create_booking') ||
            (typeof FormData !== 'undefined' && data instanceof FormData && data.get('action') === 'yatoon_create_booking');
        if (!isBooking) return;
        const attribution = {
            yatoon_share_token: context.token,
            yatoon_share_channel: context.channel,
            yatoon_share_session: context.session
        };
        if (typeof data === 'string') {
            options.data = data + '&' + $.param(attribution);
        } else if (typeof FormData !== 'undefined' && data instanceof FormData) {
            Object.keys(attribution).forEach(key => data.set(key, attribution[key]));
            options.data = data;
        } else if (data && typeof data === 'object') {
            options.data = $.extend({}, data, attribution);
        }
    });

    $(document).on('click', '[data-yatoon-share-page]', function (event) {
        event.preventDefault();
        shareBookingPage(this);
    });

    $(document).on('click', '[data-yatoon-share-look]', function (event) {
        event.preventDefault();
        createShare('look', selectionForSharing(savedSelections()), this);
    });

    $(document).on('click', '[data-yatoon-share-close]', function (event) {
        event.preventDefault();
        closeModal();
    });

    $(document).on('click', '[data-yatoon-share-copy]', function () {
        const data = modalData();
        const url = channelUrl(data.url, 'copy');
        copyText(url).then(function () {
            data.modal.querySelector('.yatoon-share-live').textContent = strings.copied || 'Link copied';
            track(data.token, 'copy', 'copy');
        }).catch(function () { showNotice(strings.error, true); });
    });

    $(document).on('click', '[data-yatoon-share-native]', function () {
        const data = modalData();
        const url = channelUrl(data.url, 'native');
        navigator.share({ title: data.title, text: config.businessName || '', url: url }).then(function () {
            track(data.token, 'native', 'native');
        }).catch(function (error) {
            if (error && error.name !== 'AbortError') showNotice(strings.error, true);
        });
    });

    $(document).on('click', '[data-yatoon-share-qr]', function () {
        const data = modalData();
        data.modal.querySelector('.yatoon-share-qr').hidden = false;
        renderQr(data).then(function () { track(data.token, 'qr', 'qr'); }).catch(function () { showNotice(strings.error, true); });
    });

    $(document).on('click', '[data-yatoon-share-download]', function () { downloadQr(modalData()); });

    $(document).on('keydown', function (event) {
        const modal = document.getElementById('yatoon-share-modal');
        if (!modal || modal.hidden) return;
        if (event.key === 'Escape') closeModal();
        if (event.key !== 'Tab') return;
        const focusable = Array.from(modal.querySelectorAll('button:not([hidden]), a[href]')).filter(element => !element.disabled);
        if (!focusable.length) return;
        const first = focusable[0];
        const last = focusable[focusable.length - 1];
        if (event.shiftKey && document.activeElement === first) { event.preventDefault(); last.focus(); }
        else if (!event.shiftKey && document.activeElement === last) { event.preventDefault(); first.focus(); }
    });

    document.addEventListener('submit', function (event) {
        if (event.target && event.target.id === 'sbs-customer-form') captureSelections();
    }, true);

    $(function () {
        showIncomingBanner();
        scheduleDecorate();
        const observer = new MutationObserver(scheduleDecorate);
        observer.observe(document.body, { childList: true, subtree: true });
    });
})(jQuery);
