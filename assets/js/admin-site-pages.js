(function () {
	'use strict';
	var box = document.getElementById('yatoon-site-pages');
	var cfg = window.yatoonSitePages;
	if (!box || !cfg) { return; }
	var msg = box.querySelector('.ysp-msg');

	function say(text, bad) {
		msg.textContent = text || '';
		msg.className = 'ysp-msg' + (bad ? ' is-error' : '');
	}

	function post(data, button) {
		var body = new URLSearchParams();
		body.append('action', 'yatoon_site_page');
		body.append('nonce', cfg.nonce);
		Object.keys(data).forEach(function (k) { body.append(k, data[k]); });
		button.disabled = true;
		say(cfg.working, false);
		fetch(cfg.ajax, { method: 'POST', credentials: 'same-origin', body: body })
			.then(function (r) { return r.json(); })
			.then(function (res) {
				button.disabled = false;
				if (!res || !res.success) {
					say(res && res.data && res.data.message ? res.data.message : cfg.failed, true);
					return;
				}
				var rows = res.data.rows || {};
				Object.keys(rows).forEach(function (key) {
					var old = box.querySelector('tr.ysp-row[data-key="' + key + '"]');
					if (!old) { return; }
					var holder = document.createElement('tbody');
					holder.innerHTML = rows[key].trim();
					if (holder.firstElementChild) { old.parentNode.replaceChild(holder.firstElementChild, old); }
				});
				var top = box.querySelector('[data-ysp="essentials"]');
				if (top) { top.hidden = !res.data.essentials; }
				say(res.data.message, false);
			})
			.catch(function () {
				button.disabled = false;
				say(cfg.failed, true);
			});
	}

	function copy(text) {
		if (navigator.clipboard && navigator.clipboard.writeText) {
			return navigator.clipboard.writeText(text);
		}
		return new Promise(function (resolve, reject) {
			var ta = document.createElement('textarea');
			ta.value = text;
			ta.style.position = 'fixed';
			ta.style.opacity = '0';
			document.body.appendChild(ta);
			ta.select();
			try { document.execCommand('copy') ? resolve() : reject(); } catch (e) { reject(e); }
			document.body.removeChild(ta);
		});
	}

	box.addEventListener('click', function (e) {
		var copyBtn = e.target.closest('[data-ysp-copy]');
		if (copyBtn) {
			copy(copyBtn.getAttribute('data-ysp-copy')).then(function () { say(cfg.copied, false); }, function () { say(cfg.failed, true); });
			return;
		}
		var btn = e.target.closest('[data-ysp]');
		if (!btn) { return; }
		post({ 'do': btn.getAttribute('data-ysp'), key: btn.getAttribute('data-key') || '' }, btn);
	});
})();
