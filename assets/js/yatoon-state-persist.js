/* Yatoon Admin — remember filter state (v3.5.0)
 * Additive, defensive: only acts when the relevant elements exist on the
 * current screen, never touches anything else.
 */
(function ($) {
	'use strict';

	$(function () {
		/* ---------------- Bookings list: remember search + status filter ---------------- */
		var $search = $('#sbs-booking-search');
		var $status = $('#sbs-booking-status-filter');
		if ($search.length && $status.length) {
			var STORE_KEY = 'yatoon_bookings_filters_v1';

			// Only restore from storage if the URL didn't already set a value
			// (so a deep link with ?s=... always wins over a remembered filter).
			try {
				var saved = JSON.parse(localStorage.getItem(STORE_KEY) || '{}');
				var urlHasSearch = /[?&]s=/.test(window.location.search);
				if (!urlHasSearch && saved.search && !$search.val()) {
					$search.val(saved.search);
				}
				if (saved.status && !$status.val()) {
					$status.val(saved.status);
				}
				if ((!urlHasSearch && saved.search) || saved.status) {
					$search.trigger('input');
				}
			} catch (e) { /* localStorage unavailable — silently skip */ }

			function persistBookingFilters() {
				try {
					localStorage.setItem(STORE_KEY, JSON.stringify({
						search: $search.val() || '',
						status: $status.val() || ''
					}));
				} catch (e) {}
			}
			$search.add($status).on('input change', persistBookingFilters);
			$(document).on('click', '#sbs-booking-clear-filters', function () {
				try { localStorage.removeItem(STORE_KEY); } catch (e) {}
			});
		}

		/* ---------------- Calendar: remember last viewed date ---------------- */
		var $calWrap = $('#yatoon-calendar-wrap');
		if ($calWrap.length) {
			var DATE_KEY = 'yatoon_calendar_last_date_v1';
			var KEEP_MS = 30 * 60 * 1000; // only remember the viewed day for a short browsing session
			var params = new URLSearchParams(window.location.search);
			var urlDate = params.get('date');
			var pad = function (n) { return (n < 10 ? '0' : '') + n; };
			var nowDate = new Date();
			var today = nowDate.getFullYear() + '-' + pad(nowDate.getMonth() + 1) + '-' + pad(nowDate.getDate());

			if (urlDate) {
				try { localStorage.setItem(DATE_KEY, JSON.stringify({ d: urlDate, t: Date.now() })); } catch (e) {}
			} else {
				try {
					var saved = JSON.parse(localStorage.getItem(DATE_KEY) || 'null');
					if (saved && saved.d && saved.d !== today && Date.now() - saved.t < KEEP_MS && /^\d{4}-\d{2}-\d{2}$/.test(saved.d)) {
						params.set('date', saved.d);
						window.location.replace(window.location.pathname + '?' + params.toString());
					}
				} catch (e) {}
			}
		}
	});
})(jQuery);
