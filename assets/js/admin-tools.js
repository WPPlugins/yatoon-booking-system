(function () {
    'use strict';
    // Native disclosure menus remain keyboard accessible; Escape and outside
    // clicks close them without changing focus on unrelated controls.
    document.addEventListener('click', event => {
        document.querySelectorAll('.yat-context-more[open]').forEach(menu => {
            if (!menu.contains(event.target)) menu.open = false;
        });
    });
    document.addEventListener('keydown', event => {
        if (event.key !== 'Escape') return;
        document.querySelectorAll('.yat-context-more[open]').forEach(menu => {
            if (menu.contains(document.activeElement)) menu.querySelector('summary').focus();
            menu.open = false;
        });
    });
    const root = document.getElementById('yatoon-tools');
    if (!root) return;
    const search = root.querySelector('#yat-tools-search');
    const groups = [...root.querySelectorAll('[data-tools-group]')];
    const buttons = [...root.querySelectorAll('[data-tools-filter]')];
    let category = 'all';
    const hashCategory = document.getElementById(window.location.hash.slice(1));
    if (hashCategory && hashCategory.dataset.toolsGroup) category = hashCategory.dataset.toolsGroup;
    buttons.forEach(button => button.setAttribute('aria-pressed', String(button.dataset.toolsFilter === category)));
    function update() {
        const query = search.value.trim().toLocaleLowerCase();
        let count = 0;
        groups.forEach(group => {
            let matches = 0;
            const categoryMatches = category === 'all' || group.dataset.toolsGroup === category;
            group.querySelectorAll('.yat-tools-links a').forEach(link => {
                const keywords = group.dataset.toolsKeywords + ' ' + link.dataset.toolsKeywords;
                link.hidden = !categoryMatches || !keywords.toLocaleLowerCase().includes(query);
                if (!link.hidden) matches++;
            });
            group.hidden = matches === 0;
            count += matches;
        });
        root.querySelector('.yat-tools-empty').hidden = count > 0;
        root.querySelector('#yat-tools-status').textContent = String(count);
    }
    search.addEventListener('input', update);
    search.addEventListener('keydown', event => {
        if (event.key === 'Escape') { search.value = ''; update(); }
    });
    buttons.forEach(button => button.addEventListener('click', () => {
        category = button.dataset.toolsFilter;
        buttons.forEach(other => other.setAttribute('aria-pressed', String(other === button)));
        update();
    }));
    document.addEventListener('keydown', event => {
        const tag = (event.target.tagName || '').toLowerCase();
        if (event.key === '/' && !['input', 'textarea', 'select'].includes(tag) && !event.target.isContentEditable) {
            event.preventDefault(); search.focus();
        }
    });
    update();
})();
