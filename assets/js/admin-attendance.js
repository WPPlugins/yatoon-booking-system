/* Yatoon attendance screen: show/hide the inline forms. */
(function () {
	'use strict';
	var data = window.yatoonAttendance || { i18n: {} };
	var wrap = document.querySelector('.yat-wrap');
	if (!wrap) {
		return;
	}
	var range = wrap.querySelector('[data-yat-range]');
	if (range) {
		range.addEventListener('change', function () {
			var custom = range.value === 'custom';
			wrap.querySelectorAll('.yat-custom').forEach(function (el) {
				el.hidden = !custom;
			});
			if (!custom) {
				range.form.submit();
			}
		});
	}
	function closeAll() {
		wrap.querySelectorAll('[data-yat-edit-row]').forEach(function (row) {
			row.hidden = true;
		});
		var add = wrap.querySelector('[data-yat-add-form]');
		if (add) {
			add.hidden = true;
		}
	}
	wrap.addEventListener('click', function (event) {
		var target = event.target;
		var edit = target.closest('[data-yat-edit]');
		if (edit) {
			var row = wrap.querySelector('[data-yat-edit-row="' + edit.getAttribute('data-yat-edit') + '"]');
			var open = row && row.hidden;
			closeAll();
			if (row && open) {
				row.hidden = false;
				var first = row.querySelector('input[type="time"]');
				if (first) {
					first.focus();
				}
			}
			return;
		}
		if (target.closest('[data-yat-add]')) {
			var form = wrap.querySelector('[data-yat-add-form]');
			var show = form && form.hidden;
			closeAll();
			if (form && show) {
				form.hidden = false;
				var select = form.querySelector('select, input');
				if (select) {
					select.focus();
				}
			}
			return;
		}
		if (target.closest('[data-yat-cancel]')) {
			closeAll();
			return;
		}
		if (target.closest('[data-yat-delete]') && !window.confirm(data.i18n.confirmDelete || 'Delete?')) {
			event.preventDefault();
		}
	});
})();
