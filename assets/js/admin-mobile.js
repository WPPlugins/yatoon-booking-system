/* Responsive admin navigation, labelled table cards, and keyboard access. */
(function ($) {
    'use strict';
    $(function () {
        if (!document.body.classList.contains('yatoon-app-shell-on')) return;
        var strings = window.yatoonMobileAdmin || {};
        var navMedia = window.matchMedia('(max-width: 782px)');
        var actionsMedia = window.matchMedia('(max-width: 1100px)');
        var sidebar = document.querySelector('.yatoon-app-sidebar');
        var navToggle = document.querySelector('.yatoon-app-menu-toggle');
        var actions = document.querySelector('.yatoon-app-actions');
        var actionsToggle = document.querySelector('.yatoon-app-actions-toggle');
        var main = document.getElementById('wpbody-content');
        var searchInput = document.getElementById('yatoon-app-search-input');
        var desktopPlaceholder = searchInput ? searchInput.getAttribute('placeholder') : '';

        function focusable(root) {
            return $(root).find('a[href],button,input,select,textarea,[tabindex="0"]')
                .filter(':visible').filter(function () { return !this.disabled && !this.closest('[inert]'); }).toArray();
        }
        function closeActions(restoreFocus) {
            if (!actions || !actionsToggle) return;
            actions.classList.remove('is-open');
            actionsToggle.setAttribute('aria-expanded', 'false');
            if (restoreFocus) actionsToggle.focus();
        }
        if (actions && actionsToggle) {
            actionsToggle.addEventListener('click', function () {
                var open = actions.classList.toggle('is-open');
                actionsToggle.setAttribute('aria-expanded', open ? 'true' : 'false');
                if (open && focusable(actions)[0]) focusable(actions)[0].focus();
            });
            actions.addEventListener('click', function (event) {
                if (event.target.closest('a')) closeActions(false);
            });
            document.addEventListener('click', function (event) {
                if (!event.target.closest('.yatoon-app-actions,.yatoon-app-actions-toggle')) closeActions(false);
            });
        }
        function syncNavigation() {
            if (searchInput) searchInput.setAttribute('placeholder',navMedia.matches ? (strings.mobileSearchPlaceholder || 'Search pages and settings…') : desktopPlaceholder);
            if (!sidebar) return;
            if (!navMedia.matches && sidebar.classList.contains('is-open')) {
                sidebar.classList.remove('is-open');
                $('.yatoon-app-backdrop').removeClass('is-visible');
                document.body.classList.remove('yatoon-nav-open');
                if (navToggle) navToggle.setAttribute('aria-expanded', 'false');
            }
            var open = navMedia.matches && sidebar.classList.contains('is-open');
            sidebar.inert = navMedia.matches && !open;
            if (main) main.inert = open;
            document.querySelectorAll('.yatoon-app-search,.yatoon-app-quick-create,.yatoon-app-actions,.yatoon-app-actions-toggle').forEach(function (element) {
                element.inert = open;
            });
            if (open) {
                closeActions(false);
                if (document.activeElement === navToggle && focusable(sidebar)[0]) focusable(sidebar)[0].focus();
            }
        }
        syncNavigation();
        if (sidebar) new MutationObserver(syncNavigation).observe(sidebar, { attributes:true, attributeFilter:['class'] });
        function observeMedia(media, handler) {
            if (media.addEventListener) media.addEventListener('change', handler);
            else media.addListener(handler);
        }
        observeMedia(navMedia, syncNavigation);
        observeMedia(actionsMedia, function () { closeActions(false); });

        var editorModal = null, editorReturnFocus = null;
        var editors = document.querySelectorAll('#sbs-service-modal,#sbs-staff-modal');
        function syncEditors() {
            var visible = Array.from(editors).find(function (modal) { return $(modal).is(':visible'); }) || null;
            if (visible === editorModal) return;
            if (!visible) {
                editorModal = null;
                if (editorReturnFocus && editorReturnFocus.isConnected) editorReturnFocus.focus();
                editorReturnFocus = null;
                return;
            }
            editorReturnFocus = document.activeElement;
            editorModal = visible;
            var input = focusable(visible).find(function (element) { return element.matches('input:not([type=hidden]),select,textarea'); });
            if (input) input.focus();
        }
        editors.forEach(function (modal) {
            modal.setAttribute('role','dialog');
            modal.setAttribute('aria-modal','true');
            var title = modal.querySelector('h2,h3');
            if (title) {
                if (!title.id) title.id = modal.id + '-title';
                modal.setAttribute('aria-labelledby',title.id);
            }
            modal.querySelectorAll('[tabindex]').forEach(function (element) {
                if (parseInt(element.getAttribute('tabindex'),10) > 0) element.removeAttribute('tabindex');
            });
            modal.querySelectorAll('input[id],select[id],textarea[id]').forEach(function (input) {
                if (input.type === 'hidden' || (input.labels && input.labels.length)) return;
                var label = input.parentElement.querySelector('label');
                if (label && !label.control) label.setAttribute('for',input.id);
            });
            new MutationObserver(syncEditors).observe(modal,{attributes:true,attributeFilter:['style','class']});
        });
        syncEditors();

        document.addEventListener('keydown', function (event) {
            if (editorModal) {
                if (event.key === 'Escape') {
                    event.preventDefault();
                    $(editorModal).hide();
                    return;
                }
                if (event.key === 'Tab') {
                    var editorTargets = focusable(editorModal);
                    var editorFirst = editorTargets[0], editorLast = editorTargets[editorTargets.length - 1];
                    if (event.shiftKey && document.activeElement === editorFirst) { event.preventDefault(); editorLast.focus(); }
                    else if (!event.shiftKey && document.activeElement === editorLast) { event.preventDefault(); editorFirst.focus(); }
                    return;
                }
            }
            if (event.key === 'Escape' && actions && actions.classList.contains('is-open')) closeActions(true);
            if (event.key !== 'Tab') return;
            if (navMedia.matches && sidebar && sidebar.classList.contains('is-open')) {
                var targets = focusable(sidebar);
                if (navToggle) targets.push(navToggle);
                if (!targets.length) return;
                var first = targets[0], last = targets[targets.length - 1];
                if (event.shiftKey && document.activeElement === first) { event.preventDefault(); last.focus(); }
                else if (!event.shiftKey && document.activeElement === last) { event.preventDefault(); first.focus(); }
            }
        });

        var cardSelector = '#sbs-staff-table,#sbs-settings-staff-table,#sbs-messages-table,' +
            '#ysm-admin-wrap table.wp-list-table,' +
            '#yatoon-notif-wrap table.widefat,#sbs-modal-options-table';
        if (new URLSearchParams(location.search).get('page') === 'sbs-sync-log') cardSelector += ',.wrap table.wp-list-table';
        function labelTable(table) {
            var headerRow = table.tHead && table.tHead.rows[0];
            if (!headerRow) return;
            table.tHead.setAttribute('role','rowgroup');
            headerRow.setAttribute('role','row');
            var labels = Array.from(headerRow.cells).map(function (header) {
                header.setAttribute('role','columnheader');
                var label = header.textContent.replace(/\s+/g, ' ').trim();
                var checkbox = header.querySelector('input[type="checkbox"]');
                if (checkbox && !label) label = checkbox.getAttribute('aria-label') || strings.selectAll || 'Select all';
                if (checkbox && !checkbox.getAttribute('aria-label')) checkbox.setAttribute('aria-label',label);
                if (header.getAttribute('data-yatoon-mobile-label') !== label) header.setAttribute('data-yatoon-mobile-label', label);
                return label;
            });
            if (!table.hasAttribute('role')) table.setAttribute('role','table');
            Array.from(table.tBodies).forEach(function (body) {
                if (!body.hasAttribute('role')) body.setAttribute('role','rowgroup');
                Array.from(body.rows).forEach(function (row) {
                    if (!row.hasAttribute('role')) row.setAttribute('role','row');
                    Array.from(row.cells).forEach(function (cell,index) {
                        if (!cell.hasAttribute('role')) cell.setAttribute('role','cell');
                        if (cell.colSpan !== 1 || !labels[index]) return;
                        if (cell.getAttribute('data-yatoon-mobile-label') !== labels[index]) cell.setAttribute('data-yatoon-mobile-label',labels[index]);
                        cell.querySelectorAll('input:not([type=hidden]),select,textarea').forEach(function (input) {
                            if (!input.getAttribute('aria-label') && !input.getAttribute('aria-labelledby') && (!input.labels || !input.labels.length)) {
                                input.setAttribute('aria-label',input.type === 'checkbox' && index === 0 ? (strings.selectItem || 'Select item') : labels[index]);
                            }
                        });
                    });
                });
            });
        }
        function enhanceTables() {
            document.querySelectorAll(cardSelector).forEach(function (table) {
                table.classList.add('yatoon-mobile-cards');
                if (table.tHead && table.tHead.querySelector('input[type="checkbox"]')) table.classList.add('yatoon-mobile-cards-has-selection');
                labelTable(table);
            });
            var services = document.getElementById('sbs-services-table');
            if (services) labelTable(services);
            var bookingsTable = document.getElementById('sbs-bookings-table');
            if (bookingsTable) labelTable(bookingsTable);
            document.querySelectorAll('.wrap table:not(.form-table)').forEach(function (table) {
                if (!table.tHead || table.id === 'sbs-services-table') return;
                var parent = table.parentElement;
                if (!parent.classList.contains('yatoon-mobile-scroll')) {
                    if (parent.classList.contains('sbs-admin-table-wrap') || parent.classList.contains('yatoon-admin-table-scroll')) parent.classList.add('yatoon-mobile-scroll');
                    else {
                        var wrapper = document.createElement('div');
                        wrapper.className = 'yatoon-mobile-scroll';
                        parent.insertBefore(wrapper,table); wrapper.appendChild(table); parent = wrapper;
                    }
                    parent.setAttribute('tabindex','0');
                    parent.setAttribute('role','region');
                    parent.setAttribute('aria-label',strings.tableRegion || 'Table');
                }
            });
        }
        enhanceTables();
        var queued = false;
        new MutationObserver(function () {
            if (queued) return;
            queued = true;
            window.requestAnimationFrame(function () { queued = false; enhanceTables(); });
        }).observe(document.getElementById('wpcontent') || document.body,{childList:true,subtree:true});
    });
})(jQuery);
