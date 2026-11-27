(function ($) {
	'use strict';
	var cfg = window.yatoonGallery;
	var $grid = $('#yg-grid');
	if (!cfg || !$grid.length) { return; }
	var t = cfg.i18n;
	var photos = (cfg.photos || []).map(function (p) { return $.extend({}, p); });
	var limit = parseInt(cfg.limit, 10) || 50;
	var dirty = false;
	var frame = null;
	var $msg = $('#yg-msg');

	function say(text, cls) {
		$msg.text(text || '').attr('class', 'yg-msg' + (cls ? ' ' + cls : ''));
	}

	function setDirty(on) {
		dirty = on;
		if (on) { say(t.unsaved, 'is-dirty'); }
	}

	function serviceSelect(current) {
		var $s = $('<select class="yg-service"></select>');
		$s.append($('<option></option>').attr('value', 0).text(t.noService));
		(cfg.services || []).forEach(function (s) {
			$s.append($('<option></option>').attr('value', s.id).text(s.name));
		});
		$s.val(String(current || 0));
		return $s;
	}

	function render() {
		$grid.empty();
		photos.forEach(function (p, i) {
			var $card = $('<div class="yg-card"></div>').attr('data-index', i);
			if (cfg.focus && p.service === cfg.focus) { $card.addClass('is-focus'); }
			if (i >= limit) { $card.addClass('is-off'); }
			var $img = $('<div class="yg-img"></div>').attr('title', t.dragHint);
			$img.append($('<img alt="">').attr('src', p.thumb || p.url));
			if (i >= limit) { $img.append($('<span class="yg-off"></span>').text(t.hidden)); }
			$img.append($('<button type="button" class="yg-del"></button>').attr('aria-label', t.remove).html('&times;'));
			var $fields = $('<div class="yg-fields"></div>');
			$fields.append($('<input type="text" class="yg-caption" maxlength="255">').attr('placeholder', t.caption).val(p.caption || ''));
			$fields.append(serviceSelect(p.service));
			$card.append($img, $fields);
			$grid.append($card);
		});
		$('#yg-empty').prop('hidden', photos.length > 0);
		$('#yg-count').text(t.count.replace('%d', photos.length));
		$grid.sortable({
			items: '.yg-card',
			handle: '.yg-img',
			tolerance: 'pointer',
			start: function (e, ui) { ui.item.addClass('is-dragging'); },
			stop: function (e, ui) { ui.item.removeClass('is-dragging'); },
			update: function () {
				pull();
				var next = [];
				$grid.children('.yg-card').each(function () { next.push(photos[parseInt($(this).attr('data-index'), 10)]); });
				photos = next;
				setDirty(true);
				render();
			}
		});
	}

	function pull() {
		// Copy what is typed in the cards back into the list.
		$grid.children('.yg-card').each(function () {
			var i = parseInt($(this).attr('data-index'), 10);
			if (!photos[i]) { return; }
			photos[i].caption = $(this).find('.yg-caption').val();
			photos[i].service = parseInt($(this).find('.yg-service').val(), 10) || 0;
		});
	}

	function addPhotos() {
		if (!window.wp || !wp.media) { return; }
		if (!frame) {
			frame = wp.media({ title: t.chooseTitle, button: { text: t.chooseBtn }, multiple: 'add', library: { type: 'image' } });
			frame.on('select', function () {
				pull();
				frame.state().get('selection').toJSON().forEach(function (a) {
					var url = a.url;
					var thumb = a.sizes && a.sizes.medium ? a.sizes.medium.url : url;
					if (photos.some(function (p) { return p.url === url; })) { return; }
					photos.push({ id: 0, url: url, thumb: thumb, caption: '', service: 0 });
				});
				setDirty(true);
				render();
			});
		}
		frame.open();
	}

	function save() {
		pull();
		var $btn = $('#yg-save').prop('disabled', true);
		say(t.saving);
		$.post(cfg.ajax, {
			action: 'yatoon_gallery_save',
			nonce: cfg.nonce,
			limit: $('#yg-limit').val(),
			title: $('#yg-title').val(),
			subtitle: $('#yg-subtitle').val(),
			items: JSON.stringify(photos.map(function (p) { return { id: p.id, url: p.url, caption: p.caption, service: p.service }; }))
		}).done(function (res) {
			$btn.prop('disabled', false);
			if (res && res.success) {
				photos = res.data.photos;
				limit = parseInt(res.data.limit, 10) || limit;
				$('#yg-limit').val(limit);
				dirty = false;
				render();
				say(res.data.message || t.saved);
			} else {
				say(res && res.data && res.data.message ? res.data.message : t.failed, 'is-error');
			}
		}).fail(function () {
			$btn.prop('disabled', false);
			say(t.failed, 'is-error');
		});
	}

	$('#yg-add, #yg-add-empty').on('click', addPhotos);
	$('#yg-save').on('click', save);
	$('#yg-title, #yg-subtitle').on('input change', function () { setDirty(true); });
	$('#yg-limit').on('input change', function () {
		var v = parseInt($(this).val(), 10);
		if (v >= 1) { limit = Math.min(200, v); pull(); render(); }
		setDirty(true);
	});
	$grid.on('click', '.yg-del', function (e) {
		e.preventDefault();
		pull();
		photos.splice(parseInt($(this).closest('.yg-card').attr('data-index'), 10), 1);
		setDirty(true);
		render();
	});
	$grid.on('input change', '.yg-caption, .yg-service', function () { setDirty(true); });
	$(window).on('beforeunload', function () { if (dirty) { return t.unsaved; } });

	render();
})(jQuery);
