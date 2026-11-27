/* Yatoon walk-in self check-in (customer page and front-desk kiosk). */
(function () {
	'use strict';

	var cfg = window.yatoonWalkinCheckin || {};
	var t = cfg.i18n || {};
	var root = document.querySelector('[data-yatoon-walkin-checkin]');
	if (!root) {
		return;
	}

	// Opened from the home screen of a tablet: always the kiosk.
	if ((window.matchMedia && window.matchMedia('(display-mode: standalone)').matches) || window.navigator.standalone) {
		cfg.kiosk = true;
	}

	var STORE = 'yatoonWalkinToken';
	var idleTimer = null;
	var wakeLock = null;
	var token = '';
	var poll = null;
	var resetTimer = null;
	var sending = false;
	var glance = null;
	var currentWalkin = null;
	var RESUME = 'yatoonWalkinLanguage:' + window.location.pathname + ':' + (cfg.preview ? 'preview' : 'live') + ':' + (cfg.kiosk ? 'kiosk' : 'phone');

	function esc(value) {
		return String(value == null ? '' : value).replace(/[&<>"']/g, function (c) {
			return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
		});
	}

	function fmt(template, value) {
		return String(template || '').replace('%s', value).replace('%d', value);
	}

	function remember(value) {
		if (cfg.kiosk || cfg.preview) {
			return;
		}
		try {
			if (value) {
				window.localStorage.setItem(STORE, value);
			} else {
				window.localStorage.removeItem(STORE);
			}
		} catch (e) { /* Private mode: the status link in the URL still works. */ }
	}

	function recalled() {
		if (cfg.preview) { return ''; }
		var match = /[?&]walkin=([A-Za-z0-9]{20,64})/.exec(window.location.search);
		if (match) {
			return match[1];
		}
		if (cfg.kiosk) {
			return '';
		}
		try {
			return window.localStorage.getItem(STORE) || '';
		} catch (e) {
			return '';
		}
	}

	function pageUrl() {
		// The status link sent to a customer must never carry the tablet's private key.
		try {
			var u = new URL(window.location.href);
			['walkin', 'kiosk', 'key'].forEach(function (name) { u.searchParams.delete(name); });
			u.hash = '';
			return u.toString();
		} catch (e) {
			return window.location.origin + window.location.pathname;
		}
	}

	function post(action, data) {
		if (cfg.preview) {
			if (action === 'summary') { return Promise.resolve({ success: true, data: { open: true, free: true, waiting: 0, hours: cfg.hours } }); }
			if (action === 'checkin') {
				var chosen = (cfg.services || []).filter(function (s) { return (data.service_ids || []).indexOf(String(s.id)) !== -1; }).map(function (s) { return s.name; }).join(', ');
				return Promise.resolve({ success: true, data: { token: 'preview', walkin: { name: String(data.customer_name || '').split(/\s+/)[0], status: 'waiting', position: 1, eta: 10, services: chosen, sms: false, email: false } } });
			}
			if (action === 'leave') { return Promise.resolve({ success: true, data: { walkin: { status: 'left' } } }); }
			return Promise.resolve({ success: false, data: { code: 'missing' } });
		}
		var body = new FormData();
		body.append('action', 'yatoon_walkin_' + action);
		body.append('nonce', cfg.nonce);
		if (cfg.lang) {
			body.append('yatoon_booking_language', cfg.lang);
		}
		Object.keys(data || {}).forEach(function (key) {
			var value = data[key];
			if (Array.isArray(value)) {
				value.forEach(function (item) { body.append(key + '[]', item); });
			} else {
				body.append(key, value);
			}
		});
		return fetch(cfg.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: body })
			.then(function (response) { return response.json(); })
			.catch(function () { return { success: false, data: { message: t.error } }; });
	}

	function stopPolling() {
		if (poll) {
			clearInterval(poll);
			poll = null;
		}
		if (glance) {
			clearInterval(glance);
			glance = null;
		}
	}

	function languagePicker() {
		var languages = cfg.languages || [];
		if (languages.length < 2) { return ''; }
		var selected = languages.filter(function (l) { return l.code === cfg.langNow; })[0] || languages[0];
		return '<details class="ywc-language"><summary class="ywc-language-trigger" aria-label="' + esc(t.language) + '" title="' + esc(t.language) + '">' + (selected.flag || '') + '' + esc(selected.short || selected.label) + ' <span aria-hidden="true">⌄</span></summary><div class="ywc-language-panel" role="group" aria-label="' + esc(t.language) + '">' + languages.map(function (l) {
			return '<button type="button" class="ywc-language-choice" data-ywc-lang="' + esc(l.code) + '" lang="' + esc(l.html) + '"' + (l.code === cfg.langNow ? ' aria-current="true"' : '') + '>' + (l.flag || '') + '<span>' + esc(l.label) + '</span>' + (l.code === cfg.langNow ? ' ✓' : '') + '</button>';
		}).join('') + '</div></details>';
	}

	function hoursClosed(info) {
		return !!info && (info.state === 'closed_now' || info.state === 'closed_today');
	}

	// One slim line of small text: a dot, the state, and today's hours. Stronger only when closed or on a break.
	function renderHours(info) {
		var box = root.querySelector('[data-ywc-hours]');
		if (!box) { return; }
		var labels = { open_now: t.hoursOpen, closed_now: t.hoursClosed, closed_today: t.hoursTodayClosed, on_break: t.hoursBreak };
		var kinds = { open_now: 'open', closed_now: 'closed', closed_today: 'closed', on_break: 'break' };
		if (!info || !labels[info.state]) { box.hidden = true; box.textContent = ''; return; }
		box.hidden = false;
		box.className = 'ywc-hours is-' + kinds[info.state];
		var content = '<span class="ywc-hours-dot" aria-hidden="true"></span><span class="ywc-hours-label">' + esc(labels[info.state]) + '</span>' + (info.hours ? '<span class="ywc-hours-time">' + esc(info.hours) + '</span>' : '');
		if (box.innerHTML !== content) { box.innerHTML = content; }
	}

	// A customer's own phone: check-in belongs to the front-desk tablet.
	function lockedView() {
		currentWalkin = null;
		stopPolling();
		clearTimeout(idleTimer);
		root.innerHTML = languagePicker() + '<div class="ywc-card ywc-locked"><span class="ywc-lock-ico" aria-hidden="true"><svg viewBox="0 0 24 24" width="30" height="30" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><rect x="4.5" y="2.5" width="15" height="19" rx="2.5"/><path d="M10.5 18.5h3"/></svg></span>' +
			'<h2 class="ywc-title">' + esc(t.lockedTitle) + '</h2>' +
			'<div class="ywc-hours" data-ywc-hours hidden></div>' +
			'<p class="ywc-intro">' + esc(t.lockedText) + '</p></div>';
		renderHours(cfg.hours);
	}

	// Tablet welcome screen between customers: the live line says who is waiting, a tap starts the check-in.
	function attractView() {
		stopPolling();
		clearTimeout(idleTimer);
		clearInterval(resetTimer);
		token = '';

		var qrBox = '';
		if (cfg.bookUrl && typeof window.qrcode === 'function') {
			try {
				var qr = window.qrcode(0, 'M');
				qr.addData(cfg.bookUrl);
				qr.make();
				qrBox = '<div class="ywc-attract-qr"><img alt="" width="112" height="112" src="' + qr.createDataURL(5, 1) + '"><span>' + esc(t.bookQr) + '</span></div>';
			} catch (e) { /* No QR code; the welcome screen works without it. */ }
		}
		root.innerHTML = languagePicker() + '<div class="ywc-attract" role="button" tabindex="0" data-ywc-start>' + qrBox +
			'<div class="ywc-attract-in">' +
			'<span class="ywc-attract-tag">' + esc(t.welcomeTag) + '</span>' +
			'<h2 class="ywc-attract-title"><span class="ywc-attract-hi">' + esc(t.welcomeTitle) + '</span><span class="ywc-attract-sub">' + esc(t.welcomeSub) + '</span></h2>' +
			'<div class="ywc-hours" data-ywc-hours aria-live="polite" hidden></div>' +
			'<p class="ywc-attract-live" data-ywc-live aria-live="polite"></p>' +
			'<span class="ywc-btn ywc-attract-btn">' + esc(t.welcomeTap) + '</span>' +
			'</div></div>';
		renderHours(cfg.hours);
		var live = root.querySelector('[data-ywc-live]');
		var gate = root.querySelector('[data-ywc-start]');
		// Closed by the business hours or nobody clocked in: no tap, no promise to join a list.
		var applyClosed = function (closed, byHours) {
			gate.classList.toggle('is-closed', closed);
			gate.setAttribute('aria-disabled', closed ? 'true' : 'false');
			live.hidden = byHours;
		};
		applyClosed(hoursClosed(cfg.hours), hoursClosed(cfg.hours));
		var update = function () {
			if (document.hidden) {
				return;
			}
			post('summary', { location_id: cfg.location || 0 }).then(function (res) {
				if (!live.isConnected) {
					return;
				}
				if (!res || !res.success) {
					live.textContent = '';
					return;
				}
				var d = res.data;
				if (Object.prototype.hasOwnProperty.call(d, 'hours')) { renderHours(d.hours); }
				var byHours = hoursClosed(d.hours);
				live.textContent = !d.open ? t.welcomeClosed : (d.free ? t.welcomeNone : fmt(t.welcomeWaiting, d.waiting));
				live.classList.toggle('is-free', !!d.open && !!d.free && !byHours);
				// Nobody is clocked in, or the hours say closed: no point in filling the form only to be turned away.
				applyClosed(!d.open || byHours, byHours);
			});
		};
		update();
		glance = setInterval(update, 30000);
		var start = root.querySelector('[data-ywc-start]');
		start.addEventListener('keydown', function (event) {
			if ((event.key === 'Enter' || event.key === ' ') && !start.classList.contains('is-closed')) {
				event.preventDefault();
				formView();
			}
		});
	}

	// Carry the current view across a language reload; session storage is cleared on arrival.
	function switchLanguage(code, reset) {
		try {
			window.sessionStorage.removeItem(RESUME);
			if (!reset) {
				var form = root.querySelector('[data-ywc-form]');
				var saved = null;
				if (form) {
					saved = { kind: 'form', fields: {}, services: [], options: [] };
					['customer_name', 'customer_phone', 'customer_email', 'sms'].forEach(function (name) {
						var field = form.elements.namedItem(name);
						if (field) { saved.fields[name] = field.type === 'checkbox' ? field.checked : field.value; }
					});
					Array.prototype.forEach.call(form.querySelectorAll('.ywc-svc'), function (block) {
						var id = block.getAttribute('data-svc');
						if (block.querySelector('input[name="service_ids"]').checked) { saved.services.push(id); }
						Array.prototype.forEach.call(block.querySelectorAll('.ywc-grp input:checked'), function (input) { saved.options.push([id, input.value]); });
					});
				} else if (currentWalkin && (cfg.kiosk || cfg.preview)) {
					saved = { kind: 'status', walkin: currentWalkin, token: token };
				}
				if (saved) { saved.time = Date.now(); window.sessionStorage.setItem(RESUME, JSON.stringify(saved)); }
			}
		} catch (e) { /* Storage may be unavailable in private browsing. */ }
		var url = new URL(window.location.href);
		url.searchParams.set('yatoon_booking_language', code);
		if (cfg.kiosk) { url.searchParams.delete('walkin'); }
		window.location.replace(url.toString());
	}

	function restoreLanguageView() {
		var saved = null;
		try { saved = JSON.parse(window.sessionStorage.getItem(RESUME) || 'null'); window.sessionStorage.removeItem(RESUME); } catch (e) { return false; }
		var limit = saved && saved.kind === 'status' && cfg.kiosk ? 12 : (cfg.kiosk ? Math.max(20, parseInt(cfg.timeout, 10) || 90) : 1800);
		if (!saved || !saved.time || Date.now() - saved.time > limit * 1000) { return false; }
		if (saved.kind === 'status' && saved.walkin) {
			token = saved.token || '';
			statusView(saved.walkin);
			if (cfg.kiosk) { kioskReset(12); }
			return true;
		}
		if (saved.kind !== 'form') { return false; }
		formView();
		var form = root.querySelector('[data-ywc-form]');
		if (!form) { return false; }
		Object.keys(saved.fields || {}).forEach(function (name) {
			var field = form.elements.namedItem(name);
			if (field) { if (field.type === 'checkbox') { field.checked = !!saved.fields[name]; } else { field.value = saved.fields[name]; } }
		});
		Array.prototype.forEach.call(form.querySelectorAll('.ywc-svc'), function (block) {
			var id = block.getAttribute('data-svc');
			block.querySelector('input[name="service_ids"]').checked = (saved.services || []).indexOf(id) !== -1;
			Array.prototype.forEach.call(block.querySelectorAll('.ywc-grp input'), function (input) {
				input.checked = (saved.options || []).some(function (item) { return item[0] === id && item[1] === input.value; });
			});
			syncService(block);
		});
		return true;
	}

	// Only a completed or abandoned customer resets the kiosk to its main language.
	function resetHome() {
		currentWalkin = null;
		if (cfg.kiosk && cfg.langDefault && cfg.langNow !== cfg.langDefault) {
			switchLanguage(cfg.langDefault, true);
			return;
		}
		home();
	}

	// Where the tablet rests: the welcome screen if it is on, otherwise the form.
	function home() {
		if (cfg.kiosk && cfg.welcome) {
			attractView();
		} else {
			formView();
		}
	}

	// Before the choices are made, show the shortest this service can take, with a "+" when it can run longer.
	function leastMinutes(block, base) {
		var low = 0;
		var more = false;
		Array.prototype.forEach.call(block.querySelectorAll('.ywc-grp'), function (group) {
			var values = Array.prototype.map.call(group.querySelectorAll('input'), function (input) { return parseInt(input.getAttribute('data-minutes'), 10) || 0; });
			if (group.getAttribute('data-add') === '1') {
				more = more || values.some(function (v) { return v > 0; });
				return;
			}
			if (!values.some(function (v) { return v > 0; })) {
				return;
			}
			var options = values.map(function (v) { return v || base; });
			if (group.getAttribute('data-min') === '0') {
				options.push(base);
			}
			var least = Math.min.apply(null, options);
			low = low ? Math.min(low, least) : least;
			more = more || Math.max.apply(null, options) > least;
		});
		return { minutes: low || base, more: more };
	}

	// Open the choices of a ticked service and show the length that results from them.
	function syncService(block) {
		var head = block.querySelector('input[name="service_ids"]');
		var panel = block.querySelector('.ywc-opts');
		var open = head.checked;
		block.classList.toggle('is-on', open);
		if (panel) {
			panel.hidden = !open;
			block.classList.toggle('is-open', open);
		}
		var time = block.querySelector('[data-time]');
		if (!time) {
			return;
		}
		var minutes = parseInt(block.getAttribute('data-base'), 10) || 0;
		var plus = '';
		var least = leastMinutes(block, minutes);
		minutes = least.minutes;
		plus = least.more ? '+' : '';
		if (open && block.querySelector('.ywc-grp input:checked')) {
			minutes = parseInt(block.getAttribute('data-base'), 10) || 0;
			plus = '';
			var main = 0;
			var extra = 0;
			Array.prototype.forEach.call(block.querySelectorAll('.ywc-grp'), function (group) {
				Array.prototype.forEach.call(group.querySelectorAll('input:checked'), function (input) {
					var value = parseInt(input.getAttribute('data-minutes'), 10) || 0;
					if (group.getAttribute('data-add') === '1') {
						extra += value;
					} else if (!main && value) {
						main = value;
					}
				});
			});
			minutes = (main || minutes) + extra;
		}
		time.textContent = fmt(t.minutes, minutes + plus);
	}

	// Which options were ticked, per service; the name of a service that still needs a choice, if any.
	function readOptions(form) {
		var result = { map: {}, missing: '' };
		Array.prototype.forEach.call(form.querySelectorAll('.ywc-svc'), function (block) {
			if (!block.querySelector('input[name="service_ids"]:checked')) {
				return;
			}
			var picked = [];
			Array.prototype.forEach.call(block.querySelectorAll('.ywc-grp'), function (group) {
				var on = group.querySelectorAll('input:checked');
				if (on.length < (parseInt(group.getAttribute('data-min'), 10) || 0) && !result.missing) {
					result.missing = block.getAttribute('data-name');
					result.block = block;
				}
				Array.prototype.forEach.call(on, function (input) { picked.push(input.value); });
			});
			if (picked.length) {
				result.map[block.getAttribute('data-svc')] = picked;
			}
		});
		return result;
	}

	var PHONE_FAKE = ['1234567890', '0123456789', '9876543210', '5555555555', '1231231234'];

	function phoneMode() {
		return (cfg.phone && cfg.phone.mode) || 'us_only';
	}

	// Same rules as the server: the booking system's country decides the code, the length and the shape.
	// Returns '' when the number is acceptable, else the message to show.
	function phoneProblem(raw) {
		var p = cfg.phone || { mode: 'us_only', dial: '1', min: 10, max: 10, trunk: false };
		var value = String(raw || '').trim();
		if (!value) { return ''; }
		if (!/^\+?[0-9\s().\-]+$/.test(value)) { return t.badPhone; }
		var digits = value.replace(/\D/g, '');
		if (p.mode === 'us_only') {
			if (digits.length === 11 && digits.charAt(0) === '1' && value.charAt(0) !== '+') { digits = digits.slice(1); }
			if (value.charAt(0) === '+' && !/^1[0-9]{10}$/.test(digits)) { return t.badPhoneUs; }
			if (value.charAt(0) === '+') { digits = digits.slice(1); }
			if (!/^[2-9][0-9]{2}[2-9][0-9]{6}$/.test(digits)) { return t.badPhoneUs; }
			if (/^(\d)\1+$/.test(digits) || PHONE_FAKE.indexOf(digits) !== -1) { return t.badPhone; }
			return '';
		}
		if (value.charAt(0) === '+' || digits.indexOf('00') === 0) {
			digits = value.charAt(0) === '+' ? digits : digits.slice(2);
			return /^[1-9][0-9]{5,14}$/.test(digits) ? '' : t.badPhone;
		}
		if (p.trunk && digits.charAt(0) === '0') { digits = digits.slice(1); }
		else if (digits.indexOf(p.dial) === 0 && digits.length - p.dial.length >= p.min && digits.length - p.dial.length <= p.max) { digits = digits.slice(p.dial.length); }
		if (digits.length < p.min || digits.length > p.max) { return t.badPhone; }
		if (p.dial === '1' && !/^[2-9][0-9]{2}[2-9][0-9]{6}$/.test(digits)) { return t.badPhone; }
		return '';
	}

	// US numbers are shaped as the customer types: (212) 555-0123.
	function shapePhone(input) {
		if (phoneMode() !== 'us_only' || input.value.charAt(0) === '+' || input.selectionStart !== input.value.length) { return; }
		var d = input.value.replace(/\D/g, '');
		if (d.length > 10 && d.charAt(0) === '1') { d = d.slice(1); }
		d = d.slice(0, 10);
		var out = d;
		if (d.length > 6) { out = '(' + d.slice(0, 3) + ') ' + d.slice(3, 6) + '-' + d.slice(6); }
		else if (d.length > 3) { out = '(' + d.slice(0, 3) + ') ' + d.slice(3); }
		else if (d.length > 0 && d.length === 3 && input.value.length >= 3) { out = d; }
		if (out !== input.value) { input.value = out; }
	}

	function phoneField(needPhone) {
		var p = cfg.phone || {};
		var chip = p.dial ? '<span class="ywc-dial" title="' + esc(p.name || '') + '"><span class="ywc-dial-iso">' + esc(String(p.country || '').toUpperCase().replace(/^UK$/, 'GB')) + '</span><span class="ywc-dial-code">+' + esc(p.dial) + '</span></span>' : '';
		return '<div class="ywc-field ywc-phone"><label for="ywc-phone-input"><span>' + esc(t.phone) + (needPhone ? ' <b class="ywc-req" aria-hidden="true">*</b>' : ' <small>(' + esc(t.optional) + ')</small>') + '</span></label>' +
			'<div class="ywc-phone-row">' + chip + '<input id="ywc-phone-input" name="customer_phone"' + (needPhone ? ' required aria-required="true"' : '') + ' type="tel" inputmode="tel" maxlength="40" autocomplete="' + (cfg.kiosk ? 'off' : 'tel-national') + '"' + (cfg.phoneHint ? ' placeholder="' + esc(cfg.phoneHint) + '"' : '') + ' aria-describedby="ywc-phone-note"></div>' +
			'<small class="ywc-note ywc-phone-error" id="ywc-phone-problem" role="alert" hidden></small>' +
			'<small class="ywc-note" id="ywc-phone-note">' + esc(t.phoneNote) + '</small></div>';
	}

	function formView(message) {
		currentWalkin = null;
		stopPolling();
		clearTimeout(idleTimer);
		if (cfg.locked) {
			lockedView();
			return;
		}
		if (!cfg.services) {
			root.innerHTML = languagePicker() + '<div class="ywc-card"><h2 class="ywc-title">' + esc(t.title) + '</h2><p class="ywc-closed">' + esc(t.closed) + '</p></div>';
			return;
		}
		var services = (cfg.services || []).map(function (s) {
			var groups = (s.groups || []).map(function (g) {
				var options = (g.options || []).map(function (o) {
					return '<label class="ywc-opt"><input type="checkbox" value="' + o.id + '" data-minutes="' + (o.minutes || 0) + '"' + (o.on ? ' checked' : '') + '><i class="ywc-mark' + (g.single ? ' is-round' : '') + '" aria-hidden="true"></i><span class="ywc-opt-name">' + esc(o.name) + '</span>' +
						(o.minutes ? '<small>' + esc(fmt(t.minutes, (g.add ? '+' : '') + o.minutes)) + '</small>' : '') + '</label>';
				}).join('');
				return '<div class="ywc-grp" data-single="' + (g.single ? 1 : 0) + '" data-add="' + (g.add ? 1 : 0) + '" data-min="' + (g.required ? Math.max(1, g.min || 0) : (g.min || 0)) + '" data-max="' + (g.max || 0) + '"><p class="ywc-grp-t">' + esc(g.label) + '</p><div class="ywc-opts-list">' + options + '</div></div>';
			}).join('');
			return '<div class="ywc-svc" data-svc="' + s.id + '" data-base="' + (s.minutes || 0) + '" data-name="' + esc(s.name) + '">' +
				'<label class="ywc-svc-head"><input type="checkbox" name="service_ids" value="' + s.id + '"><i class="ywc-mark" aria-hidden="true"></i><span class="ywc-svc-name">' + esc(s.name) + '</span>' +
				(s.minutes ? '<small class="ywc-svc-time" data-time>' + esc(fmt(t.minutes, s.minutes)) + '</small>' : '') + '</label>' +
				(groups ? '<div class="ywc-opts" hidden>' + groups + '</div>' : '') + '</div>';
		}).join('');
		var needPhone = cfg.require === 'phone' || cfg.require === 'both' || (cfg.require === 'one' && !cfg.email);
		var needEmail = cfg.require === 'both' && cfg.email;
		if (cfg.kiosk && !cfg.preview && cfg.welcome && hoursClosed(cfg.hours)) {
			// Closed: the tablet rests on its welcome screen, whichever way the form was reached.
			attractView();
			return;
		}
		if (!cfg.preview && hoursClosed(cfg.hours)) {
			root.innerHTML = languagePicker() + '<div class="ywc-card"><h2 class="ywc-title">' + esc(t.title) + '</h2><div class="ywc-hours" data-ywc-hours hidden></div><p class="ywc-closed">' + esc(t.closedHours) + '</p></div>';
			renderHours(cfg.hours);
			return;
		}
		root.innerHTML = languagePicker() + '<form class="ywc-card" novalidate data-ywc-form>' +
			'<h2 class="ywc-title">' + esc(t.title) + '</h2>' +
			(cfg.kiosk ? '' : '<div class="ywc-hours" data-ywc-hours hidden></div>') +
			'<p class="ywc-intro">' + esc(t.intro) + '</p>' +
			'<p class="ywc-error" role="alert"' + (message ? '' : ' hidden') + '>' + esc(message || '') + '</p>' +
			'<p class="ywc-legend"><b class="ywc-req" aria-hidden="true">*</b> ' + esc(t.requiredNote) + '</p>' +
			'<label class="ywc-field"><span>' + esc(t.name) + ' <b class="ywc-req" aria-hidden="true">*</b></span><input name="customer_name" aria-required="true" required maxlength="60" autocomplete="given-name" autocapitalize="words"></label>' +
			(cfg.require === 'one' && cfg.email ? '<p class="ywc-hint">' + esc(t.contactHint) + '</p>' : '') +
			phoneField(needPhone) +
			(cfg.email ? '<label class="ywc-field"><span>' + esc(t.email) + (needEmail ? ' <b class="ywc-req" aria-hidden="true">*</b>' : ' <small>(' + esc(t.optional) + ')</small>') + '</span><input name="customer_email"' + (needEmail ? ' required' : '') + ' type="email" inputmode="email" maxlength="100" autocomplete="' + (cfg.kiosk ? 'off' : 'email') + '" autocapitalize="off"><small class="ywc-note">' + esc(t.emailNote) + '</small></label>' : '') +
			(cfg.sms ? '<label class="ywc-check"><input type="checkbox" name="sms" value="1"><span>' + esc(t.sms) + '<small>' + esc(t.smsNote) + '</small></span></label>' : '') +
			(services ? '<fieldset class="ywc-services"><legend>' + esc(t.services) + (cfg.needService ? ' <b class="ywc-req" aria-hidden="true">*</b>' : '') + '</legend><p class="ywc-service-error" id="ywc-service-error" role="alert" hidden></p><p class="ywc-hint">' + esc(cfg.needService ? t.servicesNeed : t.servicesHint) + '</p><div class="ywc-svc-list">' + services + '</div></fieldset>' : '') +
			'<input type="text" name="website" class="ywc-hp" tabindex="-1" autocomplete="off" aria-hidden="true">' +
			'<button type="submit" class="ywc-btn">' + esc(t.submit) + '</button>' +
			'</form>';
		renderHours(cfg.hours);
		var form = root.querySelector('[data-ywc-form]');
		var phoneInput = form.customer_phone;
		var phoneNote = form.querySelector('#ywc-phone-problem');
		var checkPhone = function (final) {
			var problem = phoneProblem(phoneInput.value);
			// While typing, only speak up once the number is complete or clearly wrong; on leaving the box, always.
			var show = problem && (final || /^[^+]*$/.test(phoneInput.value) === false || phoneInput.value.replace(/\D/g, '').length >= 10);
			phoneNote.hidden = !show;
			phoneNote.textContent = show ? problem : '';
			phoneInput.classList.toggle('is-bad', !!show);
			phoneInput.setAttribute('aria-invalid', show ? 'true' : 'false');
			return problem;
		};
		phoneInput.addEventListener('input', function () { shapePhone(phoneInput); if (phoneInput.classList.contains('is-bad') || phoneInput.value.replace(/\D/g, '').length >= 10) { checkPhone(false); } });
		phoneInput.addEventListener('blur', function () { checkPhone(true); });
		form.addEventListener('change', function (event) {
			var input = event.target;
			var block = input.closest ? input.closest('.ywc-svc') : null;
			if (!block) {
				return;
			}
			if (input.name === 'service_ids') {
				if (form.querySelectorAll('input[name="service_ids"]:checked').length > 4) {
					input.checked = false;
				}
			} else {
				var group = input.closest('.ywc-grp');
				if (group && input.checked) {
					var max = group.getAttribute('data-single') === '1' ? 1 : parseInt(group.getAttribute('data-max'), 10) || 0;
					var on = group.querySelectorAll('input:checked');
					if (max && on.length > max) {
						// Single choice: the new pick replaces the old one. Limited multi-choice: refuse the extra one.
						if (max === 1) {
							Array.prototype.forEach.call(on, function (other) { if (other !== input) { other.checked = false; } });
						} else {
							input.checked = false;
						}
					}
				}
			}
			syncService(block);
			var section = form.querySelector('.ywc-services');
			if (section && form.querySelector('input[name="service_ids"]:checked')) {
				section.classList.remove('has-error');
				section.removeAttribute('aria-describedby');
				section.querySelector('.ywc-service-error').hidden = true;
			}
			if (block.classList.contains('has-error') && (!block.querySelector('input[name="service_ids"]:checked') || Array.prototype.every.call(block.querySelectorAll('.ywc-grp'), function (group) { return group.querySelectorAll('input:checked').length >= (parseInt(group.getAttribute('data-min'), 10) || 0); }))) {
				block.classList.remove('has-error');
				var optionError = block.querySelector('.ywc-option-error');
				if (optionError) { optionError.remove(); }
			}
		});
		Array.prototype.forEach.call(form.querySelectorAll('.ywc-svc'), syncService);
		form.addEventListener('submit', submit);
		if (!cfg.kiosk) {
			return;
		}
		// Someone walked away halfway: clear their details before the next customer sees them.
		var idle = function () {
			clearTimeout(idleTimer);
			idleTimer = setTimeout(function () {
				if (root.querySelector('[data-ywc-form]') && !sending) {
					resetHome();
				}
			}, Math.max(20, parseInt(cfg.timeout, 10) || 90) * 1000);
		};
		// Any touch, typing or scrolling counts as "still here".
		['input', 'change', 'pointerdown', 'keydown'].forEach(function (name) { form.addEventListener(name, idle); });
		form.addEventListener('scroll', idle, true);
		// Touch devices (iPad/iPhone Safari) only raise the keyboard for a focus() made inside a tap;
		// focusing here (auto-reset, idle return, language switch) leaves a field that looks focused but never opens it.
		if (!(window.matchMedia && window.matchMedia('(any-pointer: coarse)').matches)) { form.customer_name.focus(); }
		idle();
	}

	// Keep the tablet screen on while the kiosk is open (where the browser allows it).
	function keepAwake() {
		if (cfg.preview || !cfg.kiosk || !navigator.wakeLock || document.hidden || wakeLock) {
			return;
		}
		navigator.wakeLock.request('screen').then(function (lock) {
			wakeLock = lock;
			lock.addEventListener('release', function () { wakeLock = null; });
		}).catch(function () { /* Not allowed here; the tablet's own auto-lock setting applies. */ });
	}

	function submit(event) {
		event.preventDefault();
		if (sending) {
			return;
		}
		var form = event.currentTarget;
		var error = form.querySelector('.ywc-error');
		var name = form.customer_name.value.trim();
		if (!name) {
			error.textContent = t.name;
			error.hidden = false;
			form.customer_name.focus();
			return;
		}
		var phoneValue = form.customer_phone.value.trim();
		var phoneIssue = phoneProblem(phoneValue);
		if (phoneIssue) {
			var phoneProblemBox = form.querySelector('#ywc-phone-problem');
			phoneProblemBox.textContent = phoneIssue;
			phoneProblemBox.hidden = false;
			form.customer_phone.classList.add('is-bad');
			form.customer_phone.setAttribute('aria-invalid', 'true');
			error.hidden = true;
			form.customer_phone.focus();
			return;
		}
		var emailValue = form.customer_email ? form.customer_email.value.trim() : '';
		var missing = '';
		if (cfg.require === 'phone') {
			missing = !phoneValue ? 'phone' : '';
		} else if (cfg.require === 'both') {
			missing = !phoneValue ? 'phone' : (cfg.email && !emailValue ? 'email' : '');
		} else if (cfg.require === 'one' && !phoneValue && !emailValue) {
			missing = cfg.email ? 'contact' : 'phone';
		}
		if (missing) {
			error.textContent = missing === 'contact' ? t.contactHint : (missing === 'email' ? t.needEmail : t.needPhone);
			error.hidden = false;
			(missing === 'email' ? form.customer_email : form.customer_phone).focus();
			return;
		}
		error.hidden = true;
		var ids = Array.prototype.map.call(form.querySelectorAll('input[name="service_ids"]:checked'), function (input) { return input.value; });
		if (cfg.needService && !ids.length && form.querySelector('input[name="service_ids"]')) {
			var services = form.querySelector('.ywc-services');
			var serviceError = services.querySelector('.ywc-service-error');
			serviceError.textContent = t.needService;
			serviceError.hidden = false;
			services.classList.add('has-error');
			services.setAttribute('aria-describedby', 'ywc-service-error');
			if (services.scrollIntoView) { services.scrollIntoView({ behavior: 'smooth', block: 'start' }); }
			return;
		}
		var chosen = readOptions(form);
		if (chosen.missing) {
			var optionError = chosen.block.querySelector('.ywc-option-error');
			if (!optionError) {
				optionError = document.createElement('p');
				optionError.className = 'ywc-option-error';
				optionError.setAttribute('role', 'alert');
				chosen.block.appendChild(optionError);
			}
			optionError.textContent = fmt(t.needOption, chosen.missing);
			chosen.block.classList.add('has-error');
			if (chosen.block.scrollIntoView) { chosen.block.scrollIntoView({ behavior: 'smooth', block: 'center' }); }
			return;
		}
		clearTimeout(idleTimer);
		var button = form.querySelector('.ywc-btn');
		sending = true;
		button.disabled = true;
		button.textContent = t.sending;
		post('checkin', {
			location_id: cfg.location || 0,
			customer_name: name,
			customer_phone: form.customer_phone.value.trim(),
			customer_email: form.customer_email ? form.customer_email.value.trim() : '',
			sms: form.sms && form.sms.checked ? 1 : 0,
			service_ids: ids,
			options: JSON.stringify(chosen.map),
			website: form.website.value,
			device: cfg.device || '',
			stamp: cfg.stamp || '',
			page_url: pageUrl()
		}).then(function (res) {
			sending = false;
			if (!res || !res.success) {
				button.disabled = false;
				button.textContent = t.submit;
				error.textContent = (res && res.data && res.data.message) || t.error;
				error.hidden = false;
				if (error.scrollIntoView) {
					error.scrollIntoView({ behavior: 'smooth', block: 'center' });
				}
				return;
			}
			token = res.data.token;
			remember(token);
			statusView(res.data.walkin);
			if (cfg.kiosk) {
				kioskReset(12);
			} else if (!cfg.preview) {
				startPolling();
			}
		});
	}

	function statusView(w) {
		currentWalkin = w;
		var title = fmt(t.hello, w.name);
		var body = '';
		var done = false;
		if (w.status === 'waiting') {
			var wait = w.eta === null || w.eta === undefined ? t.unknown : (w.eta <= 0 ? t.soon : fmt(t.aboutMin, w.eta));
			body = '<div class="ywc-stats">' +
				'<div class="ywc-stat"><span>' + esc(t.position) + '</span><strong>' + esc(w.position || '—') + '</strong></div>' +
				'<div class="ywc-stat"><span>' + esc(t.wait) + '</span><strong class="ywc-wait">' + esc(wait) + '</strong></div></div>' +
				'<p class="ywc-hint">' + esc(w.sms && w.email ? t.willBoth : (w.sms ? t.willText : (w.email ? t.willEmail : (cfg.kiosk ? t.takeSeat : t.stayClose)))) + '</p>' +
				(cfg.kiosk ? '' : '<button type="button" class="ywc-link" data-ywc-leave>' + esc(t.leave) + '</button>');
		} else if (w.status === 'in_service') {
			title = t.yourTurn;
			body = '<p class="ywc-intro">' + esc(w.staff ? fmt(t.withStaff, w.staff) : t.readyNoName) + '</p>';
		} else {
			title = w.status === 'done' ? t.done : t.left;
			done = true;
		}
		root.innerHTML = languagePicker() + '<div class="ywc-card ywc-status is-' + esc(w.status) + '" role="status" aria-live="polite">' +
			'<div class="ywc-badge" aria-hidden="true">' + (w.status === 'in_service' ? '★' : (w.status === 'left' ? '–' : '✓')) + '</div>' +
			'<h2 class="ywc-title">' + esc(title) + '</h2>' +
			(w.services && !done ? '<p class="ywc-services-line">' + esc(w.services) + '</p>' : '') +
			body +
			(cfg.kiosk ? '<p class="ywc-hint" data-ywc-reset></p>' : '') +
			((done || cfg.kiosk) ? '<button type="button" class="ywc-btn ywc-btn-light" data-ywc-again>' + esc(t.again) + '</button>' : '') +
			'</div>';
		if (done) {
			stopPolling();
			remember('');
		}
	}

	function refresh() {
		if (!token || document.hidden) {
			return;
		}
		post('status', { token: token }).then(function (res) {
			if (res && res.success) {
				statusView(res.data.walkin);
			} else if (res && res.data && res.data.code === 'missing') {
				token = '';
				remember('');
				if (cfg.kiosk) { home(); } else { formView(); }
			}
		});
	}

	function startPolling() {
		stopPolling();
		poll = setInterval(refresh, 30000);
	}

	function kioskReset(seconds) {
		clearInterval(resetTimer);
		var left = seconds;
		var tick = function () {
			var line = root.querySelector('[data-ywc-reset]');
			if (line) {
				line.textContent = fmt(t.kioskReset, left);
			}
			if (left <= 0) {
				clearInterval(resetTimer);
				token = '';
				resetHome();
			}
			left--;
		};
		tick();
		resetTimer = setInterval(tick, 1000);
	}

	root.addEventListener('click', function (event) {
		var target = event.target;
		var langButton = target.closest('[data-ywc-lang]');
		if (langButton) {
			if (langButton.getAttribute('data-ywc-lang') !== cfg.langNow) {
				switchLanguage(langButton.getAttribute('data-ywc-lang'));
			}
			return;
		}
		var starter = target.closest('[data-ywc-start]');
		if (starter) {
			if (!starter.classList.contains('is-closed')) {
				formView();
			}
			return;
		}
		if (target.closest('[data-ywc-again]')) {
			clearInterval(resetTimer);
			token = '';
			remember('');
			if (window.location.search.indexOf('walkin=') !== -1 && window.history && window.history.replaceState) {
				window.history.replaceState(null, '', pageUrl());
			}
			if (cfg.kiosk) { resetHome(); } else { formView(); }
			return;
		}
		if (target.closest('[data-ywc-leave]') && token) {
			if (!window.confirm(t.confirmLeave)) {
				return;
			}
			post('leave', { token: token }).then(function (res) {
				if (res && res.success) {
					statusView(res.data.walkin);
				}
			});
		}
	});

	document.addEventListener('visibilitychange', function () {
		if (!document.hidden && poll) {
			refresh();
		}
		keepAwake();
	});
	keepAwake();

	token = recalled();
	if (restoreLanguageView()) {
		// The active form or preview result was restored in the chosen language.
	} else if (token) {
		root.innerHTML = '<div class="ywc-card"><p class="ywc-intro">…</p></div>';
		post('status', { token: token }).then(function (res) {
			if (res && res.success) {
				statusView(res.data.walkin);
				if (res.data.walkin.status === 'waiting' || res.data.walkin.status === 'in_service') {
					startPolling();
				}
			} else {
				token = '';
				remember('');
				if (cfg.kiosk) { home(); } else { formView(); }
			}
		});
	} else {
		home();
	}
}());
