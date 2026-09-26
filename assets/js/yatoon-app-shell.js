/* Yatoon App Shell interactions (v3.5.0) */
(function ($) {
	'use strict';

	$(function () {
		var $sidebar = $('.yatoon-app-sidebar');
		var $toggle = $('.yatoon-app-menu-toggle');
		var $search = $('#yatoon-app-search-input');
		var $results = $('#yatoon-app-search-results');
		var navStorageKey = 'yatoon-app-collapsed-groups';
		var savedCollapsed = null;
		try {
			savedCollapsed = JSON.parse(window.localStorage.getItem(navStorageKey) || 'null');
		} catch (e) {
			savedCollapsed = null;
		}

		function setGroupCollapsed($group, collapsed) {
			$group.toggleClass('is-collapsed', collapsed);
			$group.children('.yatoon-app-nav-label').attr('aria-expanded', collapsed ? 'false' : 'true');
		}

		function persistGroups() {
			var collapsed = [];
			$('.yatoon-app-nav-group.is-collapsed').each(function () {
				collapsed.push($(this).children('.yatoon-app-nav-label').find('span').first().text().trim());
			});
			try {
				window.localStorage.setItem(navStorageKey, JSON.stringify(collapsed));
			} catch (e) {
				// Storage can be unavailable in privacy-restricted browsers.
			}
		}

		$('.yatoon-app-nav-group').each(function (index) {
			var $group = $(this);
			var label = $group.children('.yatoon-app-nav-label').find('span').first().text().trim();
			var collapsed = $group.hasClass('has-active') ? false : Array.isArray(savedCollapsed)
				? savedCollapsed.indexOf(label) !== -1
				: (!$group.hasClass('has-active') && index > 0);
			setGroupCollapsed($group, collapsed);
		});

		$('.yatoon-app-nav-label').on('click', function () {
			var $group = $(this).closest('.yatoon-app-nav-group');
			setGroupCollapsed($group, !$group.hasClass('is-collapsed'));
			persistGroups();
		});

		$toggle.on('click', function () {
			$sidebar.toggleClass('is-open');
			$toggle.attr('aria-expanded', $sidebar.hasClass('is-open') ? 'true' : 'false');
		});

		// Click outside closes mobile sidebar
		$(document).on('click', function (e) {
			if (!$sidebar.hasClass('is-open')) return;
			if ($(e.target).closest('.yatoon-app-sidebar, .yatoon-app-menu-toggle').length) return;
			$sidebar.removeClass('is-open');
			$toggle.attr('aria-expanded', 'false');
		});

		if (!$search.length || typeof yatoonAppShell === 'undefined') return;

		var serverItems = yatoonAppShell.searchIndex || [];
		var items = serverItems;
		// On Settings, index the actual section headings and field labels so a
		// merchant can search for a control even when its tab is currently hidden.
		// Elsewhere the server index supplies the main settings shortcuts.
		var $settingsPage = $('.yatoon-settings-page');
		function refreshSettingsItems() {
			if (!$settingsPage.length) return;
			var settingsItems = [];
			var targetIndex = 0;
			$settingsPage.find('[data-yatoon-subtab-panel]').each(function () {
				var panel = this;
				var section = panel.getAttribute('data-yatoon-subtab-panel');
				$(panel).find('h2, h3, summary, .form-table th, label[for]').each(function () {
					if (this.matches('label') && this.closest('th')) return;
					var label = (this.textContent || '').replace(/\s+/g, ' ').trim();
					if (!label || label.length > 120) return;
					var target = this.closest('tr') || this;
					if (!target.id) target.id = 'yatoon-setting-search-' + targetIndex;
					targetIndex++;
					var config = this.closest('[id^="platform-config-"]');
					if (config && config.style.display === 'none') return;
					target.style.scrollMarginTop = '96px';
					var href = new URL(window.location.href);
					href.search = '';
					href.searchParams.set('page', 'yatoon-booking-system');
					href.searchParams.set('tab', 'general');
					href.searchParams.set('section', section);
					href.hash = target.id;
					settingsItems.push({
						label: label,
						url: href.toString(),
						icon: 'dashicons-admin-generic',
						keywords: (label + ' ' + $(target).find('.description').map(function () {
							return this.textContent || '';
						}).get().join(' ')).replace(/\s+/g, ' ').slice(0, 1500).toLowerCase()
					});
				});
			});
			items = settingsItems.concat(serverItems);
		}
		refreshSettingsItems();
		$(document).on('yatoon:settings-search-refresh', refreshSettingsItems);

		var activeIndex = -1;
		function normalize(value) {
			value = (value || '').toString().toLowerCase();
			if (value.normalize) value = value.normalize('NFKC');
			return value.replace(/\s+/g, ' ').trim();
		}
		function setActiveResult(index) {
			var $links = $results.find('a[data-search-index]');
			activeIndex = $links.length ? Math.max(0, Math.min(index, $links.length - 1)) : -1;
			$links.removeClass('is-active').attr('aria-selected', 'false');
			if (activeIndex < 0) {
				$search.removeAttr('aria-activedescendant');
				return;
			}
			var $active = $links.eq(activeIndex);
			$active.addClass('is-active').attr('aria-selected', 'true');
			$search.attr('aria-activedescendant', $active.attr('id'));
			$active[0].scrollIntoView({block: 'nearest'});
		}
		function renderResults(query) {
			query = normalize(query);
			activeIndex = -1;
			if (!query) {
				$results.removeClass('is-open').empty();
				$search.removeAttr('aria-activedescendant').attr('aria-expanded', 'false');
				return;
			}
			var tokens = query.split(' ').filter(function (token) { return token.length > 0; });
			var seen = {};
			var matches = items.map(function (it, position) {
				var label = normalize(it.label);
				var keywords = normalize(it.keywords);
				var haystack = label + ' ' + keywords;
				var matchesAll = tokens.every(function (token) { return haystack.indexOf(token) !== -1; });
				var labelMatchesAll = tokens.every(function (token) { return label.indexOf(token) !== -1; });
				var score = !matchesAll ? 99 : label === query ? 0 : labelMatchesAll && label.indexOf(query) === 0 ? 1 : labelMatchesAll ? 2 : 3;
				return {item: it, score: score, position: position};
			}).filter(function (row) {
				if (row.score === 99) return false;
				var key = row.item.label + '|' + row.item.url;
				if (seen[key]) return false;
				seen[key] = true;
				return true;
			}).sort(function (a, b) {
				return a.score - b.score || a.position - b.position;
			}).slice(0, 12).map(function (row) { return row.item; });

			$results.empty();
			if (!matches.length) {
				$results.append('<div class="yatoon-app-search-empty">' + yatoonAppShell.noResultsText + '</div>');
			} else {
				matches.forEach(function (it, index) {
					var resultId = 'yatoon-search-result-' + index;
					var $a = $('<a></a>').attr({href: it.url, id: resultId, role: 'option', 'aria-selected': 'false', 'data-search-index': index});
					$('<span></span>').addClass('dashicons ' + (it.icon || 'dashicons-admin-generic')).appendTo($a);
					$a.append(document.createTextNode(' ' + (it.label || '')));
					$results.append($a);
				});
			}
			$results.addClass('is-open');
			$search.attr('aria-expanded', 'true');
		}

		$search.on('input', function () {
			renderResults($(this).val());
		});
		$search.on('focus', function () {
			if ($(this).val().trim()) renderResults($(this).val());
		});
		$search.on('keydown', function (e) {
			var $links = $results.find('a[data-search-index]');
			if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
				if (!$results.hasClass('is-open') || !$links.length) return;
				e.preventDefault();
				setActiveResult(activeIndex + (e.key === 'ArrowDown' ? 1 : -1));
			} else if (e.key === 'Enter' && activeIndex >= 0 && $links.eq(activeIndex).length) {
				e.preventDefault();
				$links.eq(activeIndex)[0].click();
			} else if (e.key === 'Escape') {
				$results.removeClass('is-open');
				$search.attr('aria-expanded', 'false').removeAttr('aria-activedescendant');
				activeIndex = -1;
			}
		});
		$(document).on('click', function (e) {
			if ($(e.target).closest('.yatoon-app-search').length) return;
			$results.removeClass('is-open');
			$search.attr('aria-expanded', 'false').removeAttr('aria-activedescendant');
			activeIndex = -1;
		});

		// Keyboard shortcut: "/" focuses search (when not already typing in a field)
		$(document).on('keydown', function (e) {
			var tag = (e.target.tagName || '').toLowerCase();
			if (tag === 'input' || tag === 'textarea' || e.target.isContentEditable) return;
			if (e.key === '/') {
				e.preventDefault();
				$search.trigger('focus');
			}
		});
	});
})(jQuery);
