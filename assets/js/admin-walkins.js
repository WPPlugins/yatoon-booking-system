/* Yatoon walk-in queue and turn list (admin). */
(function () {
	'use strict';

	var cfg = window.yatoonWalkins || {};
	var t = cfg.i18n || {};
	var app = document.getElementById('ywi-app');
	var meta = document.querySelector('[data-ywi-meta]');
	if (!app) {
		return;
	}

	var state = null;
	var locationId = 0;
	var busy = false;
	var formOpen = false;
	var timer = null;
	var draft = null;

	function esc(value) {
		return String(value == null ? '' : value).replace(/[&<>"']/g, function (c) {
			return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
		});
	}

	function fmt(template, value) {
		return String(template || '').replace('%s', value).replace('%d', value);
	}

	function notice(message, isError) {
		var box = document.querySelector('.ywi-notice');
		if (!box) {
			box = document.createElement('div');
			box.className = 'ywi-notice';
			box.setAttribute('role', 'status');
			app.parentNode.insertBefore(box, app);
		}
		box.textContent = message || '';
		box.classList.toggle('is-error', !!isError);
		box.hidden = !message;
		if (message) {
			clearTimeout(box._t);
			box._t = setTimeout(function () { box.hidden = true; }, 4000);
		}
	}

	function post(action, data) {
		var body = new FormData();
		body.append('action', 'yatoon_walkins_' + action);
		body.append('nonce', cfg.nonce);
		body.append('location_id', locationId);
		Object.keys(data || {}).forEach(function (key) {
			var value = data[key];
			if (Array.isArray(value)) {
				value.forEach(function (item) { body.append(key + '[]', item); });
			} else {
				body.append(key, value);
			}
		});
		busy = true;
		app.classList.add('is-busy');
		return fetch(cfg.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: body })
			.then(function (r) { return r.json(); })
			.then(function (resp) {
				var payload = resp && resp.data ? resp.data : {};
				if (payload.state) {
					state = payload.state;
					render();
				}
				if (!resp || !resp.success) {
					notice(payload.message || t.error, true);
					return false;
				}
				if (payload.message) {
					notice(payload.message, false);
				}
				return true;
			})
			.catch(function () {
				notice(t.error, true);
				return false;
			})
			.then(function (ok) {
				busy = false;
				app.classList.remove('is-busy');
				return ok;
			});
	}

	function staffColor(id) {
		var found = null;
		(state.staff || []).forEach(function (s) { if (String(s.id) === String(id)) { found = s; } });
		return (found && found.color) || '#cbd5e1';
	}

	function staffOptions(selected, includeAny) {
		var html = includeAny ? '<option value="0">' + esc(t.anyTech) + '</option>' : '';
		(state.staff || []).forEach(function (s) {
			html += '<option value="' + s.id + '"' + (String(s.id) === String(selected) ? ' selected' : '') + '>' + esc(s.name) + '</option>';
		});
		return html;
	}

	function statusChip(s) {
		if (s.clocked_out) {
			return '<span class="ywi-chip is-off">' + esc(t.clockedOut) + '</span>';
		}
		if (!s.clocked_in) {
			return '<span class="ywi-chip is-off">' + esc(t.notIn) + '</span>';
		}
		if (s.on_break) {
			return '<span class="ywi-chip is-break">' + esc(fmt(t.onBreak, fmt(t.until, s.break_until))) + '</span>';
		}
		if (s.busy) {
			return '<span class="ywi-chip is-busy">' + esc(fmt(t.busy, fmt(t.until, s.busy_until))) + '</span>';
		}
		var html = '<span class="ywi-chip is-free">' + esc(t.available) + '</span>';
		if (s.next_appt) {
			html += ' <span class="ywi-chip is-appt">' + esc(fmt(t.nextAppt, s.next_appt)) + '</span>';
		}
		return html;
	}

	function reasonText(suggest) {
		var map = { busy: t.reasonBusy, not_in: t.reasonNotIn, service: t.reasonService, appointment: t.reasonAppt };
		return map[suggest.reason] ? fmt(map[suggest.reason], suggest.name) : '';
	}

	function queueCard(w) {
		var s = w.suggest;
		var primary = '';
		var warn = '';
		if (s && (s.reason === 'next' || s.reason === 'requested')) {
			primary = '<button type="button" class="button button-primary ywi-assign" data-assign="' + w.id + '" data-staff="' + s.staff_id + '">' + esc(fmt(t.assignTo, s.name)) + '</button>';
		} else if (s) {
			warn = '<p class="ywi-warn">' + esc(reasonText(s)) + '</p>';
		} else {
			warn = '<p class="ywi-warn">' + esc(t.noOneFree) + '</p>';
		}
		var hold = '';
		if (w.holding) {
			hold = '<div class="ywi-hold"><span class="ywi-hold-t"><i style="background:' + esc(staffColor(w.holding.staff_id)) + '"></i>' + esc(fmt(t.holdingFor, w.holding.name)) + ' · ' + esc(w.holding.from) + ' – ' + esc(w.holding.to) + '</span>' +
				(w.requested ? '<span class="ywi-hold-note">' + esc(t.holdRequested) + '</span>' :
					'<label class="ywi-hold-pick"><span>' + esc(t.holdChange) + '</span><select data-hold="' + w.id + '"><option value="0"' + (w.hold ? '' : ' selected') + '>' + esc(t.holdAuto) + '</option>' + staffOptions(w.hold || '', false) + '</select></label>') + '</div>';
		} else if (w.hold) {
			hold = '<div class="ywi-hold is-off"><span class="ywi-hold-t">' + esc(t.holdNone) + '</span><label class="ywi-hold-pick"><span>' + esc(t.holdChange) + '</span><select data-hold="' + w.id + '"><option value="0">' + esc(t.holdAuto) + '</option>' + staffOptions(w.hold, false) + '</select></label></div>';
		}
		return '<article class="ywi-card" data-walkin="' + w.id + '">' +
			'<div class="ywi-card-main"><strong>' + esc(w.name) + '</strong>' +
			(w.services ? '<span>' + esc(w.services) + ' · ' + esc(fmt(t.minutes, w.minutes)) + '</span>' : '') +
			(w.requested_name ? '<span class="ywi-req">' + esc(t.requested) + ': ' + esc(w.requested_name) + '</span>' : '') +
			(w.note ? '<span class="ywi-note">' + esc(w.note) + '</span>' : '') +
			clientInfo(w, false) +
			hold +
			'<em>' + esc(w.checked) + ' · ' + esc(fmt(t.waitMin, w.wait)) +
			(w.eta !== null && w.eta !== undefined ? ' · ' + esc(w.eta > 0 ? fmt(t.etaMin, w.eta) : t.etaNow) : '') + '</em>' +
			((w.source === 'self' || w.source === 'kiosk' || w.sms || w.email) ? '<span class="ywi-tags">' +
				(w.source === 'self' || w.source === 'kiosk' ? '<span class="ywi-tag">' + esc(w.source === 'kiosk' ? t.viaKiosk : t.viaPhone) + '</span>' : '') +
				(w.sms ? '<span class="ywi-tag is-sms">' + esc(t.textsOn) + '</span>' : '') + (w.email ? '<span class="ywi-tag is-sms">' + esc(t.emailsOn) + '</span>' : '') + '</span>' : '') +
			'</div>' +
			warn +
			'<div class="ywi-card-actions">' + primary +
			'<select class="ywi-other" data-other="' + w.id + '" aria-label="' + esc(t.chooseTech) + '"><option value="">' + esc(t.chooseTech) + '</option>' + staffOptions('', false) + '</select>' +
			'<button type="button" class="button-link ywi-left" data-left="' + w.id + '">' + esc(t.left) + '</button></div>' +
			'</article>';
	}

	// What the desk should know about the customer profile linked by phone number.
	function clientInfo(w, short) {
		var c = w.client;
		if (!c) {
			return '';
		}
		var tag = c.visits > 0 ? '<span class="ywi-tag is-returning">' + esc(fmt(t.visits, c.visits)) + '</span>'
			: (c.new ? '<span class="ywi-tag is-new">' + esc(t.newClient) + '</span>' : '<span class="ywi-tag">' + esc(t.knownClient) + '</span>');
		var lines = '';
		if (c.allergies) {
			lines += '<span class="ywi-client-alert">' + esc(t.allergies) + ': ' + esc(c.allergies) + '</span>';
		}
		if (!short) {
			if (c.staff) {
				lines += '<span class="ywi-client-line">' + esc(t.prefersStaff) + ': ' + esc(c.staff) + '</span>';
			}
			if (c.preferences) {
				lines += '<span class="ywi-client-line">' + esc(t.preferences) + ': ' + esc(c.preferences) + '</span>';
			}
			if (c.notes) {
				lines += '<span class="ywi-client-line">' + esc(t.clientNotes) + ': ' + esc(c.notes) + '</span>';
			}
		}
		return '<span class="ywi-client">' + tag + ' <a href="' + esc(c.url) + '" target="_blank" rel="noopener">' + esc(t.profile) + '</a></span>' + lines;
	}

	function serviceCard(w) {
		return '<article class="ywi-card is-service' + (w.overdue ? ' is-overdue' : '') + '">' +
			'<div class="ywi-card-main"><strong>' + esc(w.name) + ' → ' + esc(w.staff_name) + '</strong>' +
			(w.services ? '<span>' + esc(w.services) + '</span>' : '') +
			clientInfo(w, true) +
			'<em>' + esc(t.started.replace('%1$s', w.started).replace('%2$s', w.ends)) + (w.overdue ? ' · ' + esc(t.overdue) : '') + '</em></div>' +
			'<div class="ywi-card-actions"><button type="button" class="button button-primary" data-finish="' + w.id + '">' + esc(t.done) + '</button>' +
			'<button type="button" class="button-link" data-requeue="' + w.id + '">' + esc(t.backToQueue) + '</button></div></article>';
	}

	function staffRow(s, index) {
		var actions;
		if (s.clocked_in) {
			actions = (s.on_break
				? '<button type="button" class="button" data-clock="back" data-staff="' + s.id + '">' + esc(t.back) + '</button>'
				: '<button type="button" class="button" data-clock="break" data-staff="' + s.id + '">' + esc(t.break) + '</button>') +
				'<button type="button" class="button-link" data-clock="out" data-staff="' + s.id + '" data-name="' + esc(s.name) + '">' + esc(t.clockOut) + '</button>';
		} else {
			actions = '<button type="button" class="button button-primary" data-clock="in" data-staff="' + s.id + '">' + esc(t.clockIn) + '</button>';
		}
		return '<li class="ywi-staff' + (s.clocked_in ? '' : ' is-out') + '">' +
			'<span class="ywi-pos">' + (s.clocked_in ? (index + 1) : '') + '</span>' +
			'<span class="ywi-dot" style="background:' + esc(s.color || '#cbd5e1') + '"></span>' +
			'<div class="ywi-staff-main"><strong>' + esc(s.name) + '</strong><div>' + statusChip(s) + '</div></div>' +
			'<div class="ywi-turns" title="' + esc(t.turns) + '"><button type="button" aria-label="−½" data-adjust="-0.5" data-staff="' + s.id + '">−</button><b>' + esc(s.turns) + '</b><button type="button" aria-label="+½" data-adjust="0.5" data-staff="' + s.id + '">+</button></div>' +
			'<div class="ywi-staff-actions">' + actions + '</div></li>';
	}

	function addForm() {
		var d = draft || {};
		var services = (state.services || []).map(function (s) {
			var on = (d.services || []).indexOf(String(s.id)) !== -1;
			var picked = d.options && d.options[s.id];
			var groups = (s.groups || []).map(function (g) {
				var options = (g.options || []).map(function (o) {
					var ticked = picked ? picked.indexOf(String(o.id)) !== -1 : !!o.on;
					return '<label class="ywi-opt"><input type="checkbox" value="' + o.id + '" data-minutes="' + (o.minutes || 0) + '"' + (ticked ? ' checked' : '') + '> <span>' + esc(o.name) + '</span>' +
						(o.minutes ? ' <small>' + esc(fmt(t.minutes, (g.add ? '+' : '') + o.minutes)) + '</small>' : '') + '</label>';
				}).join('');
				return '<div class="ywi-grp" data-single="' + (g.single ? 1 : 0) + '" data-add="' + (g.add ? 1 : 0) + '" data-min="' + (g.required ? Math.max(1, g.min || 0) : (g.min || 0)) + '" data-max="' + (g.max || 0) + '"><b>' + esc(g.label) + '</b><div class="ywi-opts-list">' + options + '</div></div>';
			}).join('');
			return '<div class="ywi-svcbox' + (on && groups ? ' is-open' : '') + '" data-svc="' + s.id + '" data-base="' + (s.minutes || 0) + '" data-name="' + esc(s.name) + '">' +
				'<label class="ywi-svc"><input type="checkbox" name="service_ids" value="' + s.id + '"' + (on ? ' checked' : '') + '> <span>' + esc(s.name) + ' <small data-time>' + esc(fmt(t.minutes, s.minutes)) + '</small></span></label>' +
				(groups ? '<div class="ywi-opts"' + (on ? '' : ' hidden') + '>' + groups + '</div>' : '') + '</div>';
		}).join('');
		return '<form class="ywi-add" data-add-form>' +
			'<div class="ywi-grid"><label>' + esc(t.name) + '<input name="customer_name" required maxlength="120" value="' + esc(d.name || '') + '" autocomplete="off"></label>' +
			'<label>' + esc(t.phone) + '<input name="customer_phone" type="tel" maxlength="40" value="' + esc(d.phone || '') + '" autocomplete="off"></label>' +
			(state.checkin && state.checkin.email ? '<label>' + esc(t.email) + '<input name="customer_email" type="email" maxlength="100" value="' + esc(d.email || '') + '" autocomplete="off"></label>' : '') +
			'<label>' + esc(t.requested) + '<select name="requested_staff_id">' + staffOptions(d.requested || 0, true) + '</select></label>' +
			'<label>' + esc(t.guests) + '<input name="guests" type="number" min="1" max="6" value="' + esc(d.guests || 1) + '"></label></div>' +
			(state.checkin && state.checkin.sms ? '<label class="ywi-check"><input type="checkbox" name="sms" value="1"' + (d.sms ? ' checked' : '') + '> ' + esc(t.textWhenReady) + '</label>' : '') +
			(services ? '<fieldset class="ywi-svcs"><legend>' + esc(t.services) + '</legend>' + services + '</fieldset>' : '') +
			'<label class="ywi-full">' + esc(t.note) + '<input name="note" maxlength="200" value="' + esc(d.note || '') + '"></label>' +
			'<div class="ywi-form-actions"><button class="button button-primary">' + esc(t.add) + '</button> <button type="button" class="button" data-close-add>' + esc(t.cancel) + '</button></div>' +
			'</form>';
	}

	function settingsPanel() {
		if (!state.can_settings) {
			return '';
		}
		var st = state.settings || {};
		var half = (st.half_turn_services || []).map(String);
		var hidden = (st.hidden_services || []).map(String);
		var all = state.all_services || state.services || [];
		var services = all.map(function (s) {
			return '<label class="ywi-svc"><input type="checkbox" name="half_turn_services" value="' + s.id + '"' + (half.indexOf(String(s.id)) !== -1 ? ' checked' : '') + '> <span>' + esc(s.name) + '</span></label>';
		}).join('');
		var hiddenList = all.map(function (s) {
			return '<label class="ywi-svc"><input type="checkbox" name="hidden_services" value="' + s.id + '"' + (hidden.indexOf(String(s.id)) !== -1 ? ' checked' : '') + '> <span>' + esc(s.name) + '</span></label>';
		}).join('');
		return '<details class="ywi-panel ywi-settings"' + (draft && draft.settingsOpen ? ' open' : '') + '><summary>' + esc(t.settings) + '</summary><form data-settings-form>' +
			(hiddenList ? '<fieldset class="ywi-svcs"><legend>' + esc(t.hiddenServices) + '</legend>' + hiddenList + '</fieldset>' : '') +
			(services ? '<fieldset class="ywi-svcs"><legend>' + esc(t.halfServices) + '</legend>' + services + '</fieldset>' : '') +
			'<label class="ywi-full">' + esc(t.halfBelow) + '<input type="number" min="0" step="0.01" name="half_turn_below" value="' + esc(st.half_turn_below || 0) + '"></label>' +
			'<label class="ywi-check"><input type="checkbox" name="request_counts" value="1"' + (st.request_counts ? ' checked' : '') + '> ' + esc(t.requestCounts) + '</label>' +
			'<label class="ywi-check"><input type="checkbox" name="appointments_count" value="1"' + (st.appointments_count ? ' checked' : '') + '> ' + esc(t.apptCounts) + '</label>' +
			'<label class="ywi-check"><input type="checkbox" name="block_online" value="1"' + (st.block_online ? ' checked' : '') + '> ' + esc(t.blockOnline) + '</label>' +
			'<label class="ywi-check"><input type="checkbox" name="hold_waiting" value="1"' + (st.hold_waiting ? ' checked' : '') + '> ' + esc(t.holdWaiting) + '</label>' +
			'<label class="ywi-full" data-no-service-minutes' + (st.require_service ? ' hidden' : '') + '>' + esc(t.defaultMinutes) + '<input type="number" min="5" max="480" name="default_minutes" value="' + esc(st.default_minutes || 30) + '"></label>' +
			'<label class="ywi-full">' + esc(t.autoLeave) + '<input type="number" min="0" max="600" name="auto_leave_minutes" value="' + esc(st.auto_leave_minutes === undefined ? 90 : st.auto_leave_minutes) + '"></label>' +
			'<label class="ywi-check"><input type="checkbox" name="kiosk_welcome" value="1"' + (st.kiosk_welcome ? ' checked' : '') + '> ' + esc(t.kioskWelcome) + '</label>' +
			'<label class="ywi-check"><input type="checkbox" name="kiosk_languages" value="1"' + (st.kiosk_languages ? ' checked' : '') + '> ' + esc(t.kioskLanguages) + '</label>' +
			'<label class="ywi-check"><input type="checkbox" name="kiosk_qr" value="1"' + (st.kiosk_qr ? ' checked' : '') + '> ' + esc(t.kioskQr) + '</label>' +
			'<label class="ywi-check"><input type="checkbox" name="kiosk_logo" value="1"' + (st.kiosk_logo ? ' checked' : '') + '> ' + esc(t.kioskLogo) + '</label>' +
			'<label class="ywi-check"><input type="checkbox" name="kiosk_name" value="1"' + (st.kiosk_name ? ' checked' : '') + '> ' + esc(t.kioskName) + '</label>' +
			'<label class="ywi-full">' + esc(t.kioskTimeout) + '<input type="number" min="20" max="600" name="kiosk_timeout" value="' + esc(st.kiosk_timeout || 90) + '"></label>' +
			'<label class="ywi-full">' + esc(t.requireContact) + '<select name="require_contact">' + [['phone', t.requirePhone], ['one', t.requireOne], ['both', t.requireBoth], ['none', t.requireNone]].map(function (o) { return '<option value="' + o[0] + '"' + ((st.require_contact || 'phone') === o[0] ? ' selected' : '') + '>' + esc(o[1]) + '</option>'; }).join('') + '</select></label>' +
			'<label class="ywi-check"><input type="checkbox" name="require_service" value="1"' + (st.require_service ? ' checked' : '') + '> ' + esc(t.requireService) + '</label>' +
			'<label class="ywi-check"><input type="checkbox" name="fit_before_close" value="1"' + (st.fit_before_close ? ' checked' : '') + '> ' + esc(t.fitBeforeClose) + '</label>' +
			'<label class="ywi-check"><input type="checkbox" name="notify_email" value="1"' + (st.notify_email ? ' checked' : '') + '> ' + esc(t.notifyEmail) + '</label>' +
			(state.checkin && state.checkin.sms_capable ? '<label class="ywi-check"><input type="checkbox" name="notify_sms" value="1"' + (st.notify_sms ? ' checked' : '') + '> ' + esc(t.notifySms) + '</label>' : '') +
			(state.checkin && (state.checkin.sms || state.checkin.email) ? '<label class="ywi-full">' + esc(t.nextMinutes) + '<input type="number" min="0" max="60" name="next_minutes" value="' + esc(st.next_minutes === undefined ? 10 : st.next_minutes) + '"></label>' : '') +
			'<p><button class="button button-primary">' + esc(t.save) + '</button></p></form></details>';
	}

	function checkinMessage(c) {
		var msg = c.sms && c.email ? t.checkinBoth : (c.email ? t.checkinEmail : (c.sms ? t.checkinSms : t.checkinNone));
		return c.sms_capable && !c.sms ? msg + ' ' + t.smsHint : msg;
	}

	function checkinUrl(kiosk) {
		var url = state.checkin && state.checkin.url ? state.checkin.url : '';
		if (!url) {
			return '';
		}
		var params = [];
		if (locationId) {
			params.push('location=' + encodeURIComponent(locationId));
		}
		if (kiosk) {
			params.push('kiosk=1');
		}
		return params.length ? url + (url.indexOf('?') === -1 ? '?' : '&') + params.join('&') : url;
	}

	var pairLink = null;

	// Paired tablets, and the one-time link that pairs another.
	function devicesBlock() {
		if (!state.can_settings) {
			return '';
		}
		var devices = (state.checkin && state.checkin.devices) || [];
		var live = pairLink && pairLink.until > Date.now() ? pairLink : null;
		var list = devices.length ? '<ul class="ywi-devices">' + devices.map(function (d) {
			return '<li><span><strong>' + esc(d.label) + '</strong> <small class="ywi-muted">' + esc(fmt(t.pairedOn, d.paired)) + (d.last ? ' · ' + esc(fmt(t.lastUsed, d.last)) : '') + '</small></span>' +
				'<button type="button" class="button" data-unpair="' + esc(d.id) + '">' + esc(t.removeTablet) + '</button></li>';
		}).join('') + '</ul>' : '<p class="ywi-muted">' + esc(t.noTablet) + '</p>';
		var pair = live ? '<div class="ywi-pair"><div class="ywi-qr" data-pair-qr="' + esc(live.url) + '"></div><div>' +
			'<p><strong>' + esc(t.pairTitle) + '</strong> ' + esc(t.pairHelp) + '</p>' +
			'<p><input class="large-text ywi-url" readonly value="' + esc(live.url) + '" aria-label="' + esc(t.pairLinkLabel) + '"></p></div></div>' : '';
		return '<div class="ywi-devices-box"><h4>' + esc(t.pairedTablets) + '</h4>' + list + pair +
			'<p><button type="button" class="button button-primary" data-pair-new>' + esc(live ? t.pairNewAgain : t.pairNew) + '</button></p></div>';
	}

	function pairNew() {
		var body = new FormData();
		body.append('action', 'yatoon_walkins_pair_new');
		body.append('nonce', cfg.nonce);
		body.append('location_id', locationId);
		fetch(cfg.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: body })
			.then(function (r) { return r.json(); })
			.then(function (resp) {
				if (resp && resp.success) {
					pairLink = { url: resp.data.link, until: Date.now() + (resp.data.expires || 10) * 60000 };
					draft = draft || {};
					draft.checkinOpen = true;
					render();
				} else {
					notice((resp && resp.data && resp.data.message) || t.error, true);
				}
			})
			.catch(function () { notice(t.error, true); });
	}

	function modeSelect(st) {
		if (!state.can_settings) { return ''; }
		var now = !st.self_checkin ? 'off' : ((st.checkin_access || 'tablet') === 'phones' ? 'phones' : 'tablet');
		return '<p class="ywi-mode"><label><span class="screen-reader-text">' + esc(t.accessLabel) + '</span><select data-checkin-mode>' + [['off', t.off], ['tablet', t.accessTablet], ['phones', t.accessPhones]].map(function (o) {
			return '<option value="' + o[0] + '"' + (now === o[0] ? ' selected' : '') + '>' + esc(o[1]) + '</option>';
		}).join('') + '</select></label></p>';
	}

	function checkinPanel() {
		var st = state.settings || {};
		if (!state.can_settings && !st.self_checkin) {
			return '';
		}
		var url = checkinUrl(false);
		var body;
		if (!st.self_checkin) {
			body = '<p>' + esc(t.checkinOff) + '</p>';
		} else if (!url) {
			body = '<p>' + esc(t.checkinNoPage) + '</p>' +
				(state.can_settings ? '<p><button type="button" class="button button-primary" data-create-page>' + esc(t.createPage) + '</button></p>' : '');
		} else {
			var anyIn = (state.staff || []).some(function (m) { return m.clocked_in; });
			if ((st.checkin_access || 'tablet') !== 'phones') {
				// Tablet only: a tablet must be paired once; there is no public link or QR code to print.
				body = '<p>' + esc(t.checkinTabletOn) + '</p>' +
					(anyIn ? '' : '<p class="ywi-notice">' + esc(t.checkinNobody) + '</p>') +
					devicesBlock() +
					'<p class="ywi-muted">' + esc(checkinMessage(state.checkin)) + '</p>' +
					'<p class="ywi-muted"><strong>' + esc(t.tabletTitle) + '</strong> ' + esc(t.tabletHelp) + '</p>';
			} else {
				body = '<p>' + esc(t.checkinOn) + '</p>' +
					(anyIn ? '' : '<p class="ywi-notice">' + esc(t.checkinNobody) + '</p>') +
					'<div class="ywi-qr-row"><div class="ywi-qr" data-qr="' + esc(url) + '"></div><div>' +
					'<p><input class="regular-text ywi-url" readonly value="' + esc(url) + '" aria-label="' + esc(t.checkinLink) + '"></p>' +
					'<p><a class="button" href="' + esc(url) + '" target="_blank" rel="noopener">' + esc(t.openPage) + ' ↗</a> ' +
					'<button type="button" class="button" data-print-qr>' + esc(t.printQr) + '</button>' +
					'</p>' + devicesBlock() +
					'<p class="ywi-muted">' + esc(checkinMessage(state.checkin)) + '</p>' +
					'<p class="ywi-muted"><strong>' + esc(t.tabletTitle) + '</strong> ' + esc(t.tabletHelp) + '</p></div></div>';
			}
		}
		body = modeSelect(st) + body;
		body += '<div class="ywi-preview"><p class="ywi-muted">' + esc(t.previewHelp) + '</p><p><a class="button" href="' + esc(cfg.previewPhone) + '" target="_blank" rel="noopener">' + esc(t.previewPhone) + ' ↗</a> <a class="button" href="' + esc(cfg.previewTablet) + '" target="_blank" rel="noopener">' + esc(t.previewTablet) + ' ↗</a></p></div>';
		return '<details class="ywi-panel ywi-checkin"' + (draft && draft.checkinOpen ? ' open' : '') + '><summary>' + esc(t.selfCheckinTitle) +
			' <span class="ywi-chip ' + (st.self_checkin ? 'is-free' : 'is-off') + '">' + esc(st.self_checkin ? t.on : t.off) + '</span></summary>' + body + '</details>';
	}

	function drawQr() {
		var pairBox = app.querySelector('[data-pair-qr]');
		if (pairBox && typeof window.qrcode === 'function') {
			var pq = window.qrcode(0, 'M');
			pq.addData(pairBox.getAttribute('data-pair-qr'));
			pq.make();
			pairBox.innerHTML = '<img alt="' + esc(t.pairQrAlt) + '" width="160" height="160" src="' + pq.createDataURL(6, 2) + '">';
		}
		var box = app.querySelector('[data-qr]');
		if (!box || typeof window.qrcode !== 'function') {
			return;
		}
		var qr = window.qrcode(0, 'M');
		qr.addData(box.getAttribute('data-qr'));
		qr.make();
		box.innerHTML = '<img alt="' + esc(t.qrAlt) + '" width="160" height="160" src="' + qr.createDataURL(6, 2) + '">';
	}

	function printQr() {
		var box = app.querySelector('[data-qr] img');
		if (!box) {
			return;
		}
		var win = window.open('', '_blank');
		if (!win) {
			return;
		}
		win.document.write('<!doctype html><title>' + esc(t.selfCheckinTitle) + '</title><body style="font-family:sans-serif;text-align:center;padding:48px">' +
			'<h1 style="font-size:40px;margin:0 0 8px">' + esc(t.scanTitle) + '</h1><p style="font-size:22px;margin:0 0 24px">' + esc(t.scanText) + '</p>' +
			'<img src="' + box.src + '" width="360" height="360" style="image-rendering:pixelated"><p style="font-size:14px;color:#555">' + esc(checkinUrl(false)) + '</p></body>');
		win.document.close();
		win.focus();
		setTimeout(function () { win.print(); }, 300);
	}

	function render() {
		if (!state) {
			return;
		}
		if (meta) {
			var loc = '';
			if (state.locations && state.locations.length) {
				loc = '<label class="ywi-loc">' + esc(t.location) + ' <select data-location>' + state.locations.map(function (l) {
					return '<option value="' + l.id + '"' + (String(l.id) === String(locationId) ? ' selected' : '') + '>' + esc(l.name) + '</option>';
				}).join('') + '</select></label>';
			}
			meta.innerHTML = '<span class="ywi-clock">' + esc(state.date) + ' · ' + esc(state.time) + '</span>' + loc;
		}
		var clockedIn = (state.staff || []).filter(function (s) { return s.clocked_in; });
		var others = (state.staff || []).filter(function (s) { return !s.clocked_in; });
		app.innerHTML =
			'<div class="ywi-cols">' +
			'<section class="ywi-panel"><div class="ywi-panel-head"><h2>' + esc(t.waiting) + ' <span class="ywi-count">' + state.queue.length + '</span></h2>' +
			(formOpen ? '' : '<button type="button" class="button button-primary" data-open-add>+ ' + esc(t.addWalkin) + '</button>') + '</div>' +
			(formOpen ? addForm() : '') +
			(state.queue.length ? state.queue.map(queueCard).join('') : '<p class="ywi-empty">' + esc(t.emptyQueue) + '</p>') +
			'<h2 class="ywi-sub-h">' + esc(t.inService) + ' <span class="ywi-count">' + state.in_service.length + '</span></h2>' +
			(state.in_service.length ? state.in_service.map(serviceCard).join('') : '<p class="ywi-empty">' + esc(t.emptyService) + '</p>') +
			'<p class="ywi-muted">' + esc(fmt(t.doneToday, state.done)) + '</p>' +
			'</section>' +
			'<section class="ywi-panel"><div class="ywi-panel-head"><h2>' + esc(t.turnList) + '</h2></div>' +
			'<ol class="ywi-staff-list">' + clockedIn.map(staffRow).join('') + '</ol>' +
			(others.length ? '<h3 class="ywi-sub-h">' + esc(t.notIn) + '</h3><ul class="ywi-staff-list">' + others.map(function (s) { return staffRow(s, -1); }).join('') + '</ul>' : '') +
			'</section></div>' +
			checkinPanel() +
			settingsPanel() +
			'<p class="ywi-muted ywi-help">' + esc(t.help) + '</p>';
		drawQr();
		if (formOpen) {
			Array.prototype.forEach.call(app.querySelectorAll('.ywi-svcbox'), syncBox);
			var first = app.querySelector('[data-add-form] input[name="customer_name"]');
			if (first && !first.value) { first.focus(); }
		}
	}

	function load() {
		if (busy || formOpen || document.hidden) {
			return;
		}
		post('state', {});
	}

	// Before the choices are made, show the shortest this service can take, with a "+" when it can run longer.
	function leastMinutes(block, base) {
		var low = 0;
		var more = false;
		Array.prototype.forEach.call(block.querySelectorAll('.ywi-grp'), function (group) {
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

	// Show the choices of a ticked service and the length they add up to.
	function syncBox(box) {
		var on = box.querySelector('input[name="service_ids"]').checked;
		var panel = box.querySelector('.ywi-opts');
		if (panel) {
			panel.hidden = !on;
			box.classList.toggle('is-open', on);
		}
		var minutes = parseInt(box.getAttribute('data-base'), 10) || 0;
		var plus = '';
		var least = leastMinutes(box, minutes);
		minutes = least.minutes;
		plus = least.more ? '+' : '';
		if (on && box.querySelector('.ywi-grp input:checked')) {
			minutes = parseInt(box.getAttribute('data-base'), 10) || 0;
			plus = '';
			var main = 0;
			var extra = 0;
			Array.prototype.forEach.call(box.querySelectorAll('.ywi-grp'), function (group) {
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
		var time = box.querySelector('[data-time]');
		if (time) {
			time.textContent = fmt(t.minutes, minutes + plus);
		}
	}

	function readOptions(form) {
		var result = { map: {}, missing: '' };
		Array.prototype.forEach.call(form.querySelectorAll('.ywi-svcbox'), function (box) {
			if (!box.querySelector('input[name="service_ids"]:checked')) {
				return;
			}
			var picked = [];
			Array.prototype.forEach.call(box.querySelectorAll('.ywi-grp'), function (group) {
				var on = group.querySelectorAll('input:checked');
				if (on.length < (parseInt(group.getAttribute('data-min'), 10) || 0) && !result.missing) {
					result.missing = box.getAttribute('data-name');
				}
				Array.prototype.forEach.call(on, function (input) { picked.push(input.value); });
			});
			if (picked.length) {
				result.map[box.getAttribute('data-svc')] = picked;
			}
		});
		return result;
	}

	function captureDraft(form) {
		draft = draft || {};
		draft.name = form.customer_name.value;
		draft.phone = form.customer_phone.value;
		draft.email = form.customer_email ? form.customer_email.value : '';
		draft.requested = form.requested_staff_id.value;
		draft.guests = form.guests.value;
		draft.note = form.note.value;
		draft.sms = !!(form.sms && form.sms.checked);
		draft.services = Array.prototype.map.call(form.querySelectorAll('input[name="service_ids"]:checked'), function (i) { return i.value; });
		draft.options = readOptions(form).map;
	}

	app.addEventListener('click', function (event) {
		var el = event.target.closest('button, [data-open-add]');
		if (!el || busy) {
			return;
		}
		if (el.hasAttribute('data-open-add')) {
			formOpen = true;
			draft = null;
			render();
		} else if (el.hasAttribute('data-close-add')) {
			formOpen = false;
			draft = null;
			render();
		} else if (el.dataset.assign) {
			post('assign', { walkin_id: el.dataset.assign, staff_id: el.dataset.staff });
		} else if (el.dataset.left) {
			if (window.confirm(t.confirmLeft)) {
				post('remove', { walkin_id: el.dataset.left });
			}
		} else if (el.dataset.finish) {
			post('finish', { walkin_id: el.dataset.finish });
		} else if (el.dataset.requeue) {
			post('requeue', { walkin_id: el.dataset.requeue });
		} else if (el.dataset.clock) {
			if (el.dataset.clock === 'out' && !window.confirm(fmt(t.confirmOut, el.dataset.name))) {
				return;
			}
			post('clock', { staff_id: el.dataset.staff, op: el.dataset.clock, minutes: 15 });
		} else if (el.dataset.adjust) {
			post('adjust', { staff_id: el.dataset.staff, delta: el.dataset.adjust });
		} else if (el.hasAttribute('data-create-page')) {
			post('checkin_page', {});
		} else if (el.hasAttribute('data-pair-new')) {
			pairNew();
		} else if (el.hasAttribute('data-unpair')) {
			if (window.confirm(t.confirmRemove)) {
				post('unpair', { device_id: el.getAttribute('data-unpair') });
			}
		} else if (el.hasAttribute('data-print-qr')) {
			printQr();
		}
	});

	app.addEventListener('change', function (event) {
		if (event.target && event.target.name === 'require_service') {
			// Minutes for "no service" only matter when a service may be skipped.
			var minutesRow = app.querySelector('[data-no-service-minutes]');
			if (minutesRow) {
				minutesRow.hidden = event.target.checked;
			}
		}
		var holdSelect = event.target.closest('[data-hold]');
		if (holdSelect) {
			post('hold', { walkin_id: holdSelect.dataset.hold, staff_id: holdSelect.value });
			return;
		}
		var box = event.target.closest('.ywi-svcbox');
		var addForm = box && event.target.closest('[data-add-form]');
		if (box && addForm) {
			var input = event.target;
			var group = input.closest('.ywi-grp');
			if (group && input.checked) {
				var max = group.getAttribute('data-single') === '1' ? 1 : parseInt(group.getAttribute('data-max'), 10) || 0;
				var ticked = group.querySelectorAll('input:checked');
				if (max && ticked.length > max) {
					if (max === 1) {
						Array.prototype.forEach.call(ticked, function (other) { if (other !== input) { other.checked = false; } });
					} else {
						input.checked = false;
					}
				}
			}
			syncBox(box);
			captureDraft(addForm);
			return;
		}
		var select = event.target.closest('[data-other]');
		if (select && select.value) {
			post('assign', { walkin_id: select.dataset.other, staff_id: select.value });
		}
	});

	app.addEventListener('change', function (event) {
		var mode = event.target.closest && event.target.closest('[data-checkin-mode]');
		if (mode && !busy) {
			draft = draft || {};
			draft.checkinOpen = true;
			post('checkin_mode', { mode: mode.value });
		}
	});

	app.addEventListener('input', function (event) {
		var form = event.target.closest('[data-add-form]');
		if (form) {
			captureDraft(form);
		}
	});

	app.addEventListener('toggle', function (event) {
		if (event.target.classList && event.target.classList.contains('ywi-settings')) {
			draft = draft || {};
			draft.settingsOpen = event.target.open;
		}
		if (event.target.classList && event.target.classList.contains('ywi-checkin')) {
			draft = draft || {};
			draft.checkinOpen = event.target.open;
		}
	}, true);

	app.addEventListener('submit', function (event) {
		var form = event.target;
		event.preventDefault();
		if (busy) {
			return;
		}
		if (form.hasAttribute('data-add-form')) {
			captureDraft(form);
			var chosen = readOptions(form);
			if (chosen.missing) {
				notice(fmt(t.needOption, chosen.missing), true);
				return;
			}
			post('add', {
				customer_name: form.customer_name.value,
				customer_phone: form.customer_phone.value,
				customer_email: draft.email || '',
				requested_staff_id: form.requested_staff_id.value,
				guests: form.guests.value,
				note: form.note.value,
				sms: draft.sms ? 1 : '',
				service_ids: draft.services,
				options: JSON.stringify(chosen.map)
			}).then(function (ok) {
				if (ok) {
					formOpen = false;
					draft = null;
					render();
				}
			});
		} else if (form.hasAttribute('data-settings-form')) {
			post('settings', {
				half_turn_services: Array.prototype.map.call(form.querySelectorAll('input[name="half_turn_services"]:checked'), function (i) { return i.value; }),
				hidden_services: Array.prototype.map.call(form.querySelectorAll('input[name="hidden_services"]:checked'), function (i) { return i.value; }),
				half_turn_below: form.half_turn_below.value,
				request_counts: form.request_counts.checked ? 1 : '',
				appointments_count: form.appointments_count.checked ? 1 : '',
				block_online: form.block_online.checked ? 1 : '',
				hold_waiting: form.hold_waiting.checked ? 1 : '',
				default_minutes: form.default_minutes.value,
				auto_leave_minutes: form.auto_leave_minutes.value,
				kiosk_welcome: form.kiosk_welcome.checked ? 1 : '',
				kiosk_languages: form.kiosk_languages.checked ? 1 : '',
				kiosk_qr: form.kiosk_qr.checked ? 1 : '',
				kiosk_logo: form.kiosk_logo.checked ? 1 : '',
				kiosk_name: form.kiosk_name.checked ? 1 : '',
				kiosk_timeout: form.kiosk_timeout.value,
				require_contact: form.require_contact.value,
				require_service: form.require_service.checked ? 1 : '',
				fit_before_close: form.fit_before_close.checked ? 1 : '',
				notify_email: form.notify_email.checked ? 1 : '',
				notify_sms: form.notify_sms ? (form.notify_sms.checked ? 1 : '') : (state.settings && state.settings.notify_sms ? 1 : ''),
				next_minutes: form.next_minutes ? form.next_minutes.value : 10
			});
		}
	});

	if (meta) {
		meta.addEventListener('change', function (event) {
			if (event.target.matches('[data-location]')) {
				locationId = parseInt(event.target.value, 10) || 0;
				post('state', {});
			}
		});
	}

	document.addEventListener('visibilitychange', load);
	post('state', {}).then(function () {
		if (state && state.locations && state.locations.length && !locationId) {
			locationId = state.locations[0].id;
			post('state', {});
		}
	});
	timer = setInterval(load, 20000);
	window.addEventListener('beforeunload', function () { clearInterval(timer); });
}());
