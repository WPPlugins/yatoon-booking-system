(function () {
    'use strict';
    // Native disclosure menus remain keyboard accessible; Escape and outside
    // clicks close them without changing focus on unrelated controls.
    document.addEventListener('click', event => {
        document.querySelectorAll('.yat-context-more[open],.yat-booking-extra[open]').forEach(menu => {
            if (!menu.contains(event.target)) menu.open = false;
        });
    });
    document.addEventListener('keydown', event => {
        if (event.key !== 'Escape') return;
        document.querySelectorAll('.yat-context-more[open],.yat-booking-extra[open]').forEach(menu => {
            if (menu.contains(document.activeElement)) menu.querySelector('summary').focus();
            menu.open = false;
        });
    });
    const root = document.getElementById('yatoon-tools');
    if (!root) return;
    const search = root.querySelector('#yat-tools-search');
    const matcher = window.YatoonNavigationSearch;
    const index = window.yatoonAppShell ? window.yatoonAppShell.searchIndex || [] : [];
    const candidates = new Map();
    const groups = [...root.querySelectorAll('[data-tools-group]')];
    const buttons = [...root.querySelectorAll('[data-tools-filter]')];
    let category = 'all';
    function readCategory() {
        let hash = '';
        try { hash = decodeURIComponent(window.location.hash.slice(1)); } catch (_) { /* Ignore malformed fragments. */ }
        const group = groups.find(item => item.id === hash);
        category = group ? group.dataset.toolsGroup : 'all';
        buttons.forEach(button => button.setAttribute('aria-pressed', String(button.dataset.toolsFilter === category)));
    }
    function saveCategory() {
        const group = groups.find(item => item.dataset.toolsGroup === category);
        const url = new URL(window.location.href);
        url.hash = group ? group.id : '';
        try { window.history.replaceState(null, '', url); } catch (_) { /* Filtering also works without History. */ }
    }
    readCategory();
    buttons.forEach(button => {
        const group = groups.find(item => item.dataset.toolsGroup === button.dataset.toolsFilter);
        const count = group ? group.querySelectorAll('.yat-tools-links a').length : candidates.size;
        if (group) {
            const badge = document.createElement('span');
            badge.className = 'yat-filter-count';
            badge.textContent = String(count);
            badge.setAttribute('aria-hidden', 'true');
            button.appendChild(badge);
        }
    });
    buttons.forEach(button => button.setAttribute('aria-pressed', String(button.dataset.toolsFilter === category)));
    groups.forEach(group => group.querySelectorAll('.yat-tools-links a').forEach(link => {
        const url = new URL(link.href);
        const aliases = index.filter(item => {
            const target = new URL(item.url, window.location.href);
            return target.href === url.href || (url.searchParams.get('page') !== 'yatoon-booking-system' && target.searchParams.get('page') === url.searchParams.get('page'));
        }).map(item => item.label + ' ' + item.keywords).join(' ');
        candidates.set(link, { label: link.querySelector('span').firstChild.textContent, keywords: (link.dataset.toolsKeywords || '') + ' ' + (group.dataset.toolsKeywords || '') + ' ' + aliases, path: group.querySelector('h2').textContent });
    }));
    function update() {
        const query = search.value.trim();
        let count = 0;
        groups.forEach(group => {
            let matches = 0;
            const categoryMatches = category === 'all' || group.dataset.toolsGroup === category;
            group.querySelectorAll('.yat-tools-links a').forEach(link => {
                link.hidden = !categoryMatches || !(matcher ? Number.isFinite(matcher.score(candidates.get(link), query)) : (candidates.get(link).label + ' ' + candidates.get(link).keywords).toLocaleLowerCase().includes(query.toLocaleLowerCase()));
                if (!link.hidden) matches++;
            });
            group.hidden = matches === 0;
            count += matches;
        });
        root.querySelector('.yat-tools-empty').hidden = count > 0;
        const template = window.yatoonToolsStrings ? window.yatoonToolsStrings.results : '%d tools found';
        root.querySelector('#yat-tools-status').textContent = template.replace('%d', String(count));
    }
    search.addEventListener('input', update);
    search.addEventListener('keydown', event => {
        if (event.key === 'Escape' && !event.isComposing) { search.value = ''; update(); }
    });
    buttons.forEach(button => button.addEventListener('click', () => {
        category = button.dataset.toolsFilter;
        buttons.forEach(other => other.setAttribute('aria-pressed', String(other === button)));
        saveCategory();
        update();
    }));
    window.addEventListener('hashchange', () => { readCategory(); update(); });
    root.querySelectorAll('[data-tools-reset]').forEach(button => button.addEventListener('click', () => {
        category = 'all';
        search.value = '';
        buttons.forEach(button => button.setAttribute('aria-pressed', String(button.dataset.toolsFilter === category)));
        saveCategory();
        update();
        search.focus();
    }));
    document.addEventListener('keydown', event => {
        const tag = (event.target.tagName || '').toLowerCase();
        if (event.defaultPrevented || document.querySelector('dialog[open]')) return;
        if (event.key === '/' && !event.ctrlKey && !event.metaKey && !event.altKey && !['input', 'textarea', 'select'].includes(tag) && !event.target.isContentEditable) {
            event.preventDefault(); search.focus();
        }
    });
    update();
})();

// Keep theme choices and saved custom versions together without changing their handlers.
jQuery(function ($) {
    const picker = $('#yatoon-theme-manager-picker');
    if (!picker.length) return;
    window.requestAnimationFrame(function () { $('#yatoon-custom-theme-library').insertAfter(picker); });
    const live = $('#yatoon-live-theme-name');
    if (live.data('template') !== 'custom') {
        const name = $('#yatoon_booking_template option:selected').text();
        if (name) live.text(name);
    }
    $(document).ajaxSuccess(function (_event, _xhr, settings, response) {
        if (!response || !response.success || typeof settings.data !== 'string') return;
        const params = new URLSearchParams(settings.data);
        if (params.get('action') !== 'yatoon_save_general_settings' || !params.has('yatoon_booking_template')) return;
        live.text($('#yatoon-preview-theme option:selected').text()).attr('data-template', params.get('yatoon_booking_template'));
        $('#yatoon-custom-theme-library .yat-pro-badge').hide();
    });
});
