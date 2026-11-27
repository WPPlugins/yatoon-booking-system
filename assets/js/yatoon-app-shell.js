/* Yatoon App Shell interactions (v3.5.0) */
(function ($) {
	'use strict';

	$(function () {
		var $sidebar = $('.yatoon-app-sidebar');
		var $toggle = $('.yatoon-app-menu-toggle');
		var $backdrop = $('<button type="button" class="yatoon-app-backdrop" aria-label="Close navigation"></button>');
		if ($sidebar.length) {
			$sidebar.after($backdrop);
		}
		var $search = $('#yatoon-app-search-input');
		var $results = $('#yatoon-app-search-results');
		function setGroupCollapsed($group, collapsed) {
			$group.toggleClass('is-collapsed', collapsed);
			$group.children('.yatoon-app-nav-label').attr('aria-expanded', collapsed ? 'false' : 'true');
		}

		$('.yatoon-app-nav-group').each(function (index) {
			var $group = $(this);
            if (!$group.children('.yatoon-app-nav-label').length) return;
			var collapsed = !$group.hasClass('has-active');
			setGroupCollapsed($group, collapsed);
		});

		$('.yatoon-app-nav-label').on('click', function () {
			var $group = $(this).closest('.yatoon-app-nav-group');
			var opening = $group.hasClass('is-collapsed');
			if (opening) {
				$('.yatoon-app-nav-group').not($group).has('.yatoon-app-nav-label').each(function () { setGroupCollapsed($(this), true); });
			}
			setGroupCollapsed($group, !opening);
		});

		$toggle.on('click', function () {
			var open = !$sidebar.hasClass('is-open');
			$sidebar.toggleClass('is-open', open);
			$backdrop.toggleClass('is-visible', open);
			$toggle.attr('aria-expanded', open ? 'true' : 'false');
			$('body').toggleClass('yatoon-nav-open', open);
			if (open) {
				$sidebar.find('.yatoon-app-nav a:visible').first().trigger('focus');
			} else {
				$toggle.trigger('focus');
			}
		});

		function closeMobileNav() {
			if (!$sidebar.hasClass('is-open')) return;
			$sidebar.removeClass('is-open');
			$backdrop.removeClass('is-visible');
			$toggle.attr('aria-expanded', 'false').trigger('focus');
			$('body').removeClass('yatoon-nav-open');
		}

		$backdrop.on('click', closeMobileNav);
		$sidebar.on('click', '.yatoon-app-nav a', function () {
			if (window.matchMedia && window.matchMedia('(max-width: 782px)').matches) {
				$sidebar.removeClass('is-open');
				$backdrop.removeClass('is-visible');
				$toggle.attr('aria-expanded', 'false');
				$('body').removeClass('yatoon-nav-open');
			}
		});
		$(document).on('keydown', function (e) {
			if (e.key === 'Escape') {
				closeMobileNav();
				$results.removeClass('is-open');
			}
		});

		// Click outside closes mobile sidebar
		$(document).on('click', function (e) {
			if (!$sidebar.hasClass('is-open')) return;
			if ($(e.target).closest('.yatoon-app-sidebar, .yatoon-app-menu-toggle').length) return;
			closeMobileNav();
		});

		if (!$search.length || typeof yatoonAppShell === 'undefined') return;

		var items = yatoonAppShell.searchIndex || [];
		var matcher = window.YatoonNavigationSearch;
		// Individual settings are fetched the first time search is used, so every admin page stays light.
		var settingsSearch = yatoonAppShell.settingsSearch || {};
		var settingsState = settingsSearch.url ? 0 : 2;
		function loadSettingsIndex() {
			if (settingsState) return;
			settingsState = 1;
			var cached = null;
			try { cached = JSON.parse(window.sessionStorage.getItem(settingsSearch.cacheKey) || 'null'); } catch (e) { cached = null; }
			if (Array.isArray(cached)) { items = items.concat(cached); settingsState = 2; return; }
			$.post(settingsSearch.url, { action: 'yatoon_settings_search', nonce: settingsSearch.nonce }).done(function (response) {
				if (!response || !response.success || !Array.isArray(response.data)) { settingsState = 0; return; }
				items = items.concat(response.data);
				settingsState = 2;
				try { window.sessionStorage.setItem(settingsSearch.cacheKey, JSON.stringify(response.data)); } catch (e) { /* Storage is optional. */ }
				if ($search.val()) renderResults($search.val());
			}).fail(function () { settingsState = 0; });
		}
		var composing = false;
		var active = -1;
		var $status = $('#yatoon-app-search-status');
        // Reuse the real input and result links inside a native, focus-managed dialog.
        var $container = $search.closest('.yatoon-app-search');
        var $trigger = $('<button type="button" class="yat-command-trigger" aria-haspopup="dialog"></button>');
        $('<span class="dashicons dashicons-search" aria-hidden="true"></span>').appendTo($trigger);
        $('<span></span>').text(yatoonAppShell.searchHeading).appendTo($trigger);
        $('<kbd></kbd>').text(/Mac|iPhone|iPad/.test(navigator.platform) ? '⌘ K' : 'Ctrl K').appendTo($trigger);
        $trigger.insertBefore($container);
        var dialog = document.createElement('dialog');
        dialog.className = 'yat-command-dialog';
        dialog.setAttribute('aria-label', yatoonAppShell.searchHeading);
        dialog.appendChild($container[0]);
        document.body.appendChild(dialog);
        var closeButton = $('<button type="button" class="yat-command-close"></button>').attr('aria-label', yatoonAppShell.closeSearch).text('Esc');
        $container.append(closeButton);
        function showCommandSearch() {
            loadSettingsIndex();
            closeMobileNav();
            $container.prop('inert', false);
            if (!dialog.open) dialog.showModal();
            $search.removeAttr('readonly').trigger('focus');
        }
        $trigger.on('click', showCommandSearch);
        closeButton.on('click', function () { closeSearch(); });
        dialog.addEventListener('cancel', function (event) { event.preventDefault(); closeSearch(); });
        dialog.addEventListener('click', function (event) {
            if (event.target !== dialog) return;
            var rect = dialog.getBoundingClientRect();
            if (event.clientX < rect.left || event.clientX > rect.right || event.clientY < rect.top || event.clientY > rect.bottom) closeSearch();
        });

		function closeSearch() {
			$results.removeClass('is-open');
			$search.attr('aria-expanded', 'false');
			active = -1;
            if (dialog.open) dialog.close();
		}
		function openSearch() {
			$results.addClass('is-open');
			$search.attr('aria-expanded', 'true');
		}
		function format(text, values) {
			values.forEach(function (value) { text = text.replace('%d', String(value)); });
			return text;
		}
		function addSuggestions() {
			$('<div class="yat-search-heading"></div>').text(yatoonAppShell.suggestionsText).appendTo($results);
			var $suggestions = $('<div class="yat-search-suggestions"></div>').appendTo($results);
			(yatoonAppShell.suggestions || []).forEach(function (term) {
				$('<button type="button"></button>').text(term).on('click', function () {
					$search.val(term).trigger('focus');
					renderResults(term);
				}).appendTo($suggestions);
			});
		}
		function renderResults(query) {
			query = String(query || '').trim();
			active = -1;
			$results.empty();
			if (!query) {
				addSuggestions();
				$status.text(yatoonAppShell.suggestionsText);
				openSearch();
				return;
			}
			var allMatches = matcher.find(items, query);
			var matches = allMatches.slice(0, 12);
			var summary = format(yatoonAppShell.resultsText, [allMatches.length]);
			$status.text(summary);
			$('<div class="yat-search-heading"></div>').text(summary).appendTo($results);
			if (!matches.length) {
				$('<div class="yatoon-app-search-empty"></div>').text(yatoonAppShell.noResultsText).appendTo($results);
				addSuggestions();
			} else {
				matches.forEach(function (it) {
					var $a = $('<a class="yat-search-result"></a>').attr('href', it.url);
					$('<span aria-hidden="true"></span>').addClass('dashicons ' + (it.icon || 'dashicons-admin-generic')).appendTo($a);
					var $copy = $('<span class="yat-search-copy"></span>').appendTo($a);
					$('<strong></strong>').text(it.label || '').appendTo($copy);
					$('<small class="yat-search-path"></small>').text(it.path || '').appendTo($copy);
					if (it.description) $('<small class="yat-search-description"></small>').text(it.description).appendTo($copy);
					if (it.locked) $('<span class="yat-pro-badge">Pro</span>').appendTo($a);
					$results.append($a);
				});
				if (allMatches.length > matches.length) {
					$('<div class="yat-search-heading"></div>').text(format(yatoonAppShell.moreResultsText, [matches.length, allMatches.length])).appendTo($results);
				}
			}
			openSearch();
		}
		$search.on('compositionstart', function () { composing = true; });
		$search.on('compositionend', function () { composing = false; renderResults(this.value); });
		$search.on('input', function () { if (!composing) renderResults(this.value); });
		$search.on('focus', function () { loadSettingsIndex(); this.removeAttribute('readonly'); renderResults(this.value); });
		$search.add($results).on('keydown', function (event) {
			if (composing || event.originalEvent && event.originalEvent.isComposing || event.keyCode === 229) return;
			if (event.key === 'Escape') {
				event.preventDefault();
				event.stopPropagation();
				$search.trigger('focus');
				closeSearch();
				return;
			}
			if (event.key !== 'ArrowDown' && event.key !== 'ArrowUp' && event.key !== 'Enter') return;
			if (!$results.hasClass('is-open') && event.key !== 'Enter') renderResults($search.val());
			var $links = $results.find('.yat-search-result');
			if (!$links.length || !$results.hasClass('is-open')) return;
			if (event.key === 'Enter') {
				if (event.target !== $search[0]) return; // Real links retain native Enter behavior.
				event.preventDefault();
				$links.eq(active < 0 ? 0 : active)[0].click();
				return;
			}
			event.preventDefault();
			var current = $links.index(document.activeElement);
			active = event.key === 'ArrowDown' ? (current + 1) % $links.length : (current <= 0 ? $links.length - 1 : current - 1);
			$links.removeClass('is-selected').eq(active).addClass('is-selected').trigger('focus');
		});
		$(document).on('click', function (event) {
			if (!$(event.target).closest('.yatoon-app-search, .yat-command-trigger').length) closeSearch();
		});
		$('.yatoon-app-search').on('focusout', function () {
			window.setTimeout(function () {
				if (!$(document.activeElement).closest('.yatoon-app-search').length) closeSearch();
			}, 0);
		});
		// Local tool search uses /; Ctrl/Cmd+K always opens the global search.
		$(document).on('keydown', function (event) {
			var tag = (event.target.tagName || '').toLowerCase();
			var globalShortcut = (event.ctrlKey || event.metaKey) && event.key.toLowerCase() === 'k';
			if (!globalShortcut && (['input', 'textarea', 'select'].indexOf(tag) !== -1 || event.target.isContentEditable)) return;
			if (globalShortcut || event.key === '/' && !event.ctrlKey && !event.metaKey && !event.altKey) {
				event.preventDefault();
				var local = document.getElementById('yat-tools-search');
				if (!globalShortcut && local) local.focus();
				else showCommandSearch();
			}
		});

	});
})(jQuery);

/* Search results can point at one setting (?yfocus=field_name): open whatever hides it, scroll to it and highlight it. */
(function () {
	'use strict';
	var match = /[?&]yfocus=([^&#]+)/.exec(window.location.search);
	if (!match) return;
	var key;
	try { key = decodeURIComponent(match[1].replace(/\+/g, ' ')); } catch (e) { return; }
	function find() {
		var scope = document.getElementById('wpbody-content') || document;
		if (key.charAt(0) === '#') return document.getElementById(key.slice(1));
		if (key.indexOf('h:') === 0) {
			var wanted = key.slice(2).trim().toLowerCase();
			var heads = scope.querySelectorAll('h2, h3, legend, summary');
			for (var i = 0; i < heads.length; i++) { if (heads[i].textContent.replace(/\s+/g, ' ').trim().toLowerCase() === wanted) return heads[i]; }
			return null;
		}
		var controls = scope.getElementsByTagName('*');
		for (var j = 0; j < controls.length; j++) {
			if (controls[j].getAttribute && (controls[j].getAttribute('name') === key || controls[j].id === key)) return controls[j];
		}
		return null;
	}
	function reveal(el) {
		var details = el.closest('details');
		while (details) { details.open = true; details = details.parentElement ? details.parentElement.closest('details') : null; }
		if (el.offsetParent === null) {
			var toggles = document.querySelectorAll('#wpbody-content button, #wpbody-content a');
			for (var i = 0; i < toggles.length; i++) { if (/^\s*show advanced\s*$/i.test(toggles[i].textContent)) { toggles[i].click(); break; } }
		}
	}
	function row(el) { return el.closest('tr, .yt-field, .sbs-field, .form-field, li, p') || el.parentElement || el; }
	var tries = 0;
	function run() {
		var el = find();
		if (!el) { if (++tries < 12) window.setTimeout(run, 250); return; }
		reveal(el);
		var target = row(el);
		if (target.offsetParent === null && el.offsetParent === null) { if (++tries < 12) window.setTimeout(run, 250); return; }
		target.scrollIntoView({ block: 'center', behavior: 'auto' });
		target.classList.add('yat-focus-flash');
		window.setTimeout(function () { target.classList.remove('yat-focus-flash'); }, 3500);
		if (/^(input|select|textarea|button)$/i.test(el.tagName) && el.type !== 'hidden') { try { el.focus({ preventScroll: true }); } catch (e) { /* Not focusable. */ } }
	}
	if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', function () { window.setTimeout(run, 150); });
	else window.setTimeout(run, 150);
})();
