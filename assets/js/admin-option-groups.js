(function ($) {
    'use strict';
    const esc = value => String(value == null ? '' : value).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    let state, $dialog, opener, dirty = false, saved = false, busy = false, openSet = new Set(), services = null, sources = null, view = 'library', lib = null, libDirty = false, libOpen = new Set(), libSources = null, libSel = {};
    const priceModes = { auto: 'Legacy / automatic', fixed: 'Fixed (0 = Included)', varies: 'Price varies by design' };
    const displayModes = { fixed: 'Always expanded', expanded: 'Collapsible — start open', collapsed: 'Collapsible — start closed' };
    const isAddon = o => o.group_name === 'Add-on';
    function init(data) {
        const options = data.options || [];
        state = {
            service: data.service, revision: data.revision, platform: data.platform || '', hidden: Number(data.hidden_imports || 0), used: data.used || {},
            groups: Object.entries(data.config.groups || {}).map(([id, group]) => ({ id, ...group })),
            options, rules: data.config.options || {}, edits: {}, deletes: [], new_options: [],
            order: options.filter(isAddon).map(o => Number(o.id)),
        };
    }
    function defaultOpen() { openSet = new Set(state.groups.length <= 2 ? state.groups.map(g => g.id).concat(['addons']) : []); }
    const optionById = id => state.options.find(o => Number(o.id) === Number(id));
    const groupOf = id => { const rule = state.rules[id] || {}; return rule.group_id && (rule.group_id === 'addons' || state.groups.some(g => g.id === rule.group_id)) ? rule.group_id : 'addons'; };
    const value = (o, field) => {
        const e = state.edits[o.id] || {};
        if (field in e) return e[field];
        return field === 'name' ? o.name : field === 'duration' ? Number(o.duration_minutes || 0) : Number(o.price_modifier || 0);
    };
    function groupSelect(current, withMain) {
        return '<select data-field="group_id" aria-label="Move to group"><option value="addons"' + (current === 'addons' ? ' selected' : '') + '>Ungrouped add-ons</option>' + state.groups.map(g => '<option value="' + esc(g.id) + '"' + (g.id === current ? ' selected' : '') + '>' + esc(g.name || 'Unnamed group') + '</option>').join('') + '</select>';
    }
    // Square's own price type decides "Legacy / automatic" once the catalog has been synced.
    function modeSelect(current, squarePricing) {
        const autoLabel = squarePricing === 'variable' ? 'Automatic (Square: variable price)' : squarePricing === 'fixed' ? 'Automatic (Square: fixed price)' : priceModes.auto;
        return '<select data-field="price_mode" aria-label="Price type">' + Object.entries(priceModes).map(([key, label]) => '<option value="' + key + '"' + (key === (current || 'auto') ? ' selected' : '') + '>' + (key === 'auto' ? autoLabel : label) + '</option>').join('') + '</select>';
    }
    function optionRow(o, first, last) {
        const rule = state.rules[o.id] || {};
        const used = Number(state.used[o.id] || 0);
        const del = used ? '<button type="button" class="button yog-delete" disabled title="Used by ' + used + ' booking(s); kept to preserve booking history">In use</button>' : '<button type="button" class="button yog-delete" aria-label="Delete option">Delete</button>';
        return '<div class="yog-row" data-option-id="' + o.id + '">'
            + '<label class="yog-f-name">Name<input data-field="name" value="' + esc(value(o, 'name')) + '" maxlength="190"></label>'
            + '<label class="yog-f-num">+ Minutes<input type="number" data-field="duration" min="0" max="1440" step="1" value="' + esc(value(o, 'duration')) + '"></label>'
            + '<label class="yog-f-num">+ Price<input type="number" data-field="price" min="0" max="999999" step="0.01" value="' + esc(value(o, 'price')) + '"></label>'
            + '<label>Price type' + modeSelect(rule.price_mode, o.square_pricing) + '</label>'
            + '<label>Group' + groupSelect(groupOf(o.id)) + '</label>'
            + '<span class="yog-actions"><button type="button" class="button yog-up" aria-label="Move up"' + (first ? ' disabled' : '') + '>↑</button><button type="button" class="button yog-down" aria-label="Move down"' + (last ? ' disabled' : '') + '>↓</button>' + del + '</span></div>';
    }
    function newRow(o, i) {
        return '<div class="yog-row is-new" data-new-index="' + i + '">'
            + '<label class="yog-f-src">Use existing<select data-field="source" aria-label="Use an existing service or option">' + sourceOptions(o) + '</select></label>'
            + '<label class="yog-f-name">New option<input data-field="name" placeholder="e.g. Round" value="' + esc(o.name) + '" maxlength="190"></label>'
            + '<label class="yog-f-num">+ Minutes<input type="number" data-field="duration" min="0" max="1440" step="1" value="' + esc(o.duration) + '"></label>'
            + '<label class="yog-f-num">+ Price<input type="number" data-field="price" min="0" max="999999" step="0.01" value="' + esc(o.price) + '"></label>'
            + '<label>Price type' + modeSelect(o.price_mode) + '</label>'
            + '<label>Group' + groupSelect(o.group_id || 'addons') + '</label>'
            + '<span class="yog-actions"><span class="yog-badge">New</span><button type="button" class="button yog-remove-new" aria-label="Remove new option">Remove</button></span>' + sourceNote(o) + '</div>';
    }
    const money = n => Number(n || 0).toFixed(2);
    function sourceOptions(o) {
        const cur = o.source_service_id ? 's:' + o.source_service_id : o.source_option_id ? 'o:' + o.source_option_id : '';
        if (!sources) return '<option value="">Loading…</option>';
        let html = '<option value=""' + (cur === '' ? ' selected' : '') + '>— Type a new name —</option>';
        if (sources.services.length) html += '<optgroup label="Services">' + sources.services.map(x => '<option value="s:' + x.id + '"' + (cur === 's:' + x.id ? ' selected' : '') + '>' + esc(x.name) + ' — ' + x.minutes + ' min, $' + money(x.price) + (x.square ? ' · Square' : '') + '</option>').join('') + '</optgroup>';
        if (sources.options.length) html += '<optgroup label="Add-ons from other services">' + sources.options.map(x => '<option value="o:' + x.id + '"' + (cur === 'o:' + x.id ? ' selected' : '') + '>' + esc(x.name) + ' (' + esc(x.service) + ') — ' + x.minutes + ' min, $' + money(x.price) + ' · Square</option>').join('') + '</optgroup>';
        return html;
    }
    function sourceNote(o) {
        if (o.source_service_id || o.source_option_id) return '<span class="yog-src-note is-linked">Linked to the existing service/option, so it can be booked through Square.</span>';
        return state.platform === 'square' ? '<span class="yog-src-note">Typed by hand: not linked to a Square service. For Square bookings choose an existing service or option above.</span>' : '';
    }
    function loadSources(done) {
        if (sources || !state) { if (done) done(); return; }
        $.post(ajaxurl, { action: 'yatoon_option_groups_sources', nonce: yatoonOptionGroups.nonce, service_id: state.service.id }).done(resp => {
            sources = resp.success ? { services: resp.data.services || [], options: resp.data.options || [] } : { services: [], options: [] };
        }).fail(() => { sources = { services: [], options: [] }; }).always(() => { if ($dialog && done) done(); });
    }
    function optionsFor(groupId) {
        const ids = state.order.filter(id => !state.deletes.includes(id) && groupOf(id) === groupId);
        const rows = ids.map((id, i) => optionRow(optionById(id), i === 0, i === ids.length - 1));
        state.new_options.forEach((o, i) => { if ((o.group_id || 'addons') === groupId) rows.push(newRow(o, i)); });
        return rows.length ? rows.join('') : '<p class="yog-empty">No options in this group yet.</p>';
    }
    function countIn(groupId) { return state.order.filter(id => !state.deletes.includes(id) && groupOf(id) === groupId).length + state.new_options.filter(o => (o.group_id || 'addons') === groupId).length; }
    function summaryRow(id, title, meta, actions) {
        const open = openSet.has(id);
        return '<div class="yog-group-summary"><button type="button" class="yog-toggle" aria-expanded="' + open + '"><span class="yog-caret" aria-hidden="true">' + (open ? '▾' : '▸') + '</span><strong>' + esc(title) + '</strong></button><span class="yog-meta">' + meta + '</span>' + (actions || '') + '</div>';
    }
    function groupCard(g, index) {
        const open = openSet.has(g.id), n = countIn(g.id);
        const meta = n + ' option' + (n === 1 ? '' : 's') + ' · ' + (g.mode === 'single' ? 'Single choice' : 'Multiple choices') + ' · ' + (g.required ? 'Required' : 'Optional');
        const moves = '<span class="yog-actions"><button type="button" class="button yog-group-up" aria-label="Move group up"' + (index === 0 ? ' disabled' : '') + '>↑</button><button type="button" class="button yog-group-down" aria-label="Move group down"' + (index === state.groups.length - 1 ? ' disabled' : '') + '>↓</button></span>';
        return '<div class="yog-group-card' + (open ? ' is-open' : '') + '" data-group-id="' + esc(g.id) + '">' + summaryRow(g.id, g.name || 'Unnamed group', meta, moves) + '<div class="yog-group-body"' + (open ? '' : ' hidden') + '><div class="yog-group-head">'
            + '<label>Group name<input data-field="name" value="' + esc(g.name) + '" maxlength="100"></label>'
            + '<label>Selection<select data-field="mode"><option value="single"' + (g.mode === 'single' ? ' selected' : '') + '>Single choice</option><option value="multiple"' + (g.mode === 'multiple' ? ' selected' : '') + '>Multiple choices</option></select></label>'
            + '<label class="yog-required"><input type="checkbox" data-field="required"' + (g.required ? ' checked' : '') + '> Required</label>'
            + '<label>Display<select data-field="display">' + Object.entries(displayModes).map(([v, label]) => '<option value="' + v + '"' + (v === (g.display || 'fixed') ? ' selected' : '') + '>' + label + '</option>').join('') + '</select></label>'
            + '<span class="yog-actions"><button type="button" class="button yog-remove-group">Remove group</button></span></div>'
            + '<div class="yog-rows">' + optionsFor(g.id) + '</div><p class="yog-add-row"><button type="button" class="button yog-add-option" data-target-group="' + esc(g.id) + '">+ Add option to this group</button></p></div></div>';
    }
    function ungroupedCard() {
        const open = openSet.has('addons'), n = countIn('addons');
        return '<div class="yog-group-card yog-ungrouped' + (open ? ' is-open' : '') + '" data-group-id="addons">' + summaryRow('addons', 'Ungrouped add-ons', n + ' option' + (n === 1 ? '' : 's') + ' · Optional, multiple choices allowed', '') + '<div class="yog-group-body"' + (open ? '' : ' hidden') + '><div class="yog-rows">' + optionsFor('addons') + '</div><p class="yog-add-row"><button type="button" class="button yog-add-option" data-target-group="addons">+ Add option</button></p></div></div>';
    }
    function render() {
        const scroll = $dialog.find('.yog-body').scrollTop();
        const groups = state.groups.map(groupCard).join('');
        const mains = state.options.filter(o => !isAddon(o));
        const mainRows = mains.map(o => '<div class="yog-row yog-main-row" data-option-id="' + o.id + '"><span class="yog-f-name"><strong>' + esc(o.name) + '</strong></span><label>Price type' + modeSelect((state.rules[o.id] || {}).price_mode, o.square_pricing) + '</label></div>').join('');
        const pending = state.deletes.length ? '<p class="yog-pending" role="status">' + state.deletes.length + ' option(s) will be deleted when you save. <button type="button" class="button-link yog-undo-delete">Undo</button></p>' : '';
        const hidden = state.hidden ? '<p class="yog-note">' + state.hidden + ' imported Square modifier add-ons are hidden here because “Offer Square modifiers as add-ons” is off.</p>' : '';
        const sync = '<details class="yog-sync"><summary>Apply groups to other services</summary><p>Copy the selected groups from this service. Missing same-name add-ons are created; existing target prices, minutes and extra options are kept.</p><div class="yog-sync-groups">' + state.groups.map(g => '<label><input type="checkbox" class="yog-sync-group" value="' + esc(g.id) + '" checked> ' + esc(g.name) + '</label>').join(' ') + '</div><p><button type="button" class="button yog-load-targets">Choose target services</button> <label><input type="checkbox" class="yog-sync-replace"> Update matching group rules/assignments</label></p><div class="yog-targets"></div><p><button type="button" class="button button-primary yog-sync-apply" disabled>Apply selected groups</button> <span class="yog-sync-status" role="status"></span></p></details>';
        $dialog.find('.yog-body').html(
            '<p class="yog-main-rule">Main service variations always require exactly one choice. Add-on group rules never replace that requirement.</p>'
            + hidden + pending
            + '<h3>Add-on groups</h3><p class="yog-help">Each group shows its options. Edit a name, minutes or price directly, move an option to another group, reorder with the arrows, or delete it. Nothing is saved until you press Save.</p>'
            + '<div class="yog-groups">' + groups + '</div>'
            + '<p class="yog-toolbar"><button type="button" class="button yog-add-group">+ Add group</button> <button type="button" class="button yog-art-preset">Group Nail Art tiers</button> <span class="yog-spacer"></span><button type="button" class="button-link yog-expand-all">Expand all</button> · <button type="button" class="button-link yog-collapse-all">Collapse all</button></p>'
            + '<p class="yog-help">Required: choose at least one from the group. Single choice: at most one, even when optional.</p>'
            + ungroupedCard()
            + (mains.length ? '<details class="yog-main"><summary>Main service variations (' + mains.length + ') — price type only</summary><p class="yog-help">Edit names, minutes and prices of main variations in the service editor.</p>' + mainRows + '</details>' : '')
            + sync);
        $dialog.find('.yog-body').scrollTop(scroll);
    }

    /* ---------- Group library: groups are created once and applied to services ---------- */
    const isDirty = () => dirty || libDirty;
    const libMode = current => '<select data-lfield="price_mode" aria-label="Price type">' + Object.entries(priceModes).map(([key, label]) => '<option value="' + key + '"' + (key === (current || 'auto') ? ' selected' : '') + '>' + label + '</option>').join('') + '</select>';
    function libSourceOptions(cur) {
        if (!libSources) return '<option value="">Loading…</option>';
        let html = '<option value="">— Type a new name —</option>';
        if (libSources.services.length) html += '<optgroup label="Services">' + libSources.services.map(x => '<option value="s:' + x.id + '"' + (cur === 's:' + x.id ? ' selected' : '') + '>' + esc(x.name) + ' — ' + x.minutes + ' min, $' + money(x.price) + (x.square ? ' · Square' : '') + '</option>').join('') + '</optgroup>';
        if (libSources.options.length) html += '<optgroup label="Add-ons from services">' + libSources.options.map(x => '<option value="o:' + x.id + '"' + (cur === 'o:' + x.id ? ' selected' : '') + '>' + esc(x.name) + ' (' + esc(x.service) + ') — ' + x.minutes + ' min, $' + money(x.price) + ' · Square</option>').join('') + '</optgroup>';
        return html;
    }
    function loadLibSources(done) {
        if (libSources) { done(); return; }
        $.post(ajaxurl, { action: 'yatoon_option_groups_sources', nonce: yatoonOptionGroups.nonce }).done(resp => {
            libSources = resp.success ? { services: resp.data.services || [], options: resp.data.options || [] } : { services: [], options: [] };
        }).fail(() => { libSources = { services: [], options: [] }; }).always(() => { if ($dialog) done(); });
    }
    function libLinkNote(o) {
        if (o.square_id) return '<span class="yog-src-note is-linked">Linked to Square.</span>';
        return lib.platform === 'square' ? '<span class="yog-src-note">Not linked to a Square service. For Square bookings choose an existing service or add-on.</span>' : '';
    }
    function libRow(o, ti, oi, count) {
        return '<div class="yog-row' + (o._fresh ? ' is-new' : '') + '" data-t="' + ti + '" data-o="' + oi + '">'
            + (o._fresh ? '<label class="yog-f-src">Use existing<select data-lfield="source" aria-label="Use an existing service or add-on">' + libSourceOptions(o._source) + '</select></label>' : '')
            + '<label class="yog-f-name">Name<input data-lfield="name" value="' + esc(o.name) + '" maxlength="190"></label>'
            + '<label class="yog-f-num">+ Minutes<input type="number" data-lfield="minutes" min="0" max="1440" step="1" value="' + esc(o.minutes) + '"></label>'
            + '<label class="yog-f-num">+ Price<input type="number" data-lfield="price" min="0" max="999999" step="0.01" value="' + esc(o.price) + '"></label>'
            + '<label>Price type' + libMode(o.price_mode) + '</label>'
            + '<span class="yog-actions"><button type="button" class="button yol-up" aria-label="Move up"' + (oi === 0 ? ' disabled' : '') + '>↑</button><button type="button" class="button yol-down" aria-label="Move down"' + (oi === count - 1 ? ' disabled' : '') + '>↓</button><button type="button" class="button yog-delete yol-del" aria-label="Remove option from group">Delete</button></span>'
            + libLinkNote(o) + '</div>';
    }
    function libApplyPanel(t) {
        const used = new Set((lib.applied[t.id] || []).map(Number)), sel = libSel[t.id] || (libSel[t.id] = new Set());
        const cats = {};
        lib.services.forEach(sv => { (cats[sv.category || 'Other'] = cats[sv.category || 'Other'] || []).push(sv); });
        const list = Object.entries(cats).map(([cat, items]) => '<div class="yol-cat"><strong>' + esc(cat) + '</strong>' + items.map(sv => '<label class="yog-target" data-name="' + esc((sv.name || '').toLowerCase()) + '"><input type="checkbox" class="yol-target" value="' + Number(sv.id) + '"' + (sel.has(Number(sv.id)) ? ' checked' : '') + '> ' + esc(sv.name) + (used.has(Number(sv.id)) ? ' <span class="yol-inuse">in use</span>' : '') + '</label>').join('') + '</div>').join('');
        return '<div class="yol-apply"><h4>Apply to services</h4><p class="yog-help">Applying adds this group and its options to each selected service. Existing add-ons with the same name (or Square link) are reused and keep their own prices. “Remove” takes the group off the service; its add-ons stay as ungrouped add-ons.</p>'
            + '<div class="yol-apply-tools"><input type="search" class="yol-filter" placeholder="Filter services" aria-label="Filter services"> <button type="button" class="button-link yol-pick-used">Select services using it</button> · <button type="button" class="button-link yol-pick-all">Select all</button> · <button type="button" class="button-link yol-pick-none">Clear</button></div>'
            + '<div class="yol-list">' + list + '</div>'
            + '<p><label><input type="checkbox" class="yol-overwrite"> Also overwrite names, minutes, prices and price types of matching add-ons</label></p>'
            + '<p><button type="button" class="button button-primary yol-apply-go">Apply to selected</button> <button type="button" class="button yol-remove-go">Remove from selected</button> <span class="yol-apply-status" role="status"></span></p></div>';
    }
    function libCard(t, ti) {
        const open = libOpen.has(t.id), n = t.options.length, uses = (lib.applied[t.id] || []).length;
        const meta = n + ' option' + (n === 1 ? '' : 's') + ' · ' + (t.mode === 'single' ? 'Single choice' : 'Multiple choices') + ' · ' + (t.required ? 'Required' : 'Optional') + ' · ' + (uses ? 'used on ' + uses + ' service' + (uses === 1 ? '' : 's') : 'not applied yet');
        const moves = '<span class="yog-actions"><button type="button" class="button yol-gup" aria-label="Move group up"' + (ti === 0 ? ' disabled' : '') + '>↑</button><button type="button" class="button yol-gdown" aria-label="Move group down"' + (ti === lib.templates.length - 1 ? ' disabled' : '') + '>↓</button></span>';
        return '<div class="yog-group-card' + (open ? ' is-open' : '') + '" data-t="' + ti + '" data-tid="' + esc(t.id) + '"><div class="yog-group-summary"><button type="button" class="yol-toggle yog-toggle" aria-expanded="' + open + '"><span class="yog-caret" aria-hidden="true">' + (open ? '▾' : '▸') + '</span><strong>' + esc(t.name || 'Unnamed group') + '</strong></button><span class="yog-meta">' + meta + '</span>' + moves + '</div>'
            + '<div class="yog-group-body"' + (open ? '' : ' hidden') + '><div class="yog-group-head">'
            + '<label>Group name<input data-tfield="name" value="' + esc(t.name) + '" maxlength="100"></label>'
            + '<label>Selection<select data-tfield="mode"><option value="single"' + (t.mode === 'single' ? ' selected' : '') + '>Single choice</option><option value="multiple"' + (t.mode === 'multiple' ? ' selected' : '') + '>Multiple choices</option></select></label>'
            + '<label class="yog-required"><input type="checkbox" data-tfield="required"' + (t.required ? ' checked' : '') + '> Required</label>'
            + '<label>Display<select data-tfield="display">' + Object.entries(displayModes).map(([v, label]) => '<option value="' + v + '"' + (v === (t.display || 'fixed') ? ' selected' : '') + '>' + label + '</option>').join('') + '</select></label>'
            + '<span class="yog-actions"><button type="button" class="button yol-remove-group">Remove group</button></span></div>'
            + '<div class="yog-rows">' + (t.options.length ? t.options.map((o, oi) => libRow(o, ti, oi, t.options.length)).join('') : '<p class="yog-empty">No options in this group yet.</p>') + '</div>'
            + '<p class="yog-add-row"><button type="button" class="button yol-add-option">+ Add option to this group</button></p>'
            + libApplyPanel(t) + '</div></div>';
    }
    function libRender() {
        const scroll = $dialog.find('.yog-body').scrollTop();
        $dialog.find('.yog-body').html(
            '<p class="yog-main-rule">Create a group once, then apply it to the services that use it. Options listed here are copied to each service you apply the group to; every service keeps its own prices afterwards unless you choose to overwrite them.</p>'
            + '<p class="yog-toolbar"><button type="button" class="button yol-add-group">+ Add group</button> <button type="button" class="button yol-import-open">Import groups from a service…</button> <span class="yog-spacer"></span><button type="button" class="button-link yol-expand-all">Expand all</button> · <button type="button" class="button-link yol-collapse-all">Collapse all</button></p>'
            + '<div class="yol-import" hidden></div>'
            + '<div class="yog-groups">' + (lib.templates.length ? lib.templates.map(libCard).join('') : '<p class="yog-empty">No groups yet. Add a group, or import the groups an existing service already has.</p>') + '</div>');
        $dialog.find('.yog-body').scrollTop(scroll);
    }
    function libMessage(text, error) { message(text, error); }
    function loadLibrary() {
        $dialog.find('.yog-body').text('Loading…');
        const thisDialog = $dialog;
        $.post(ajaxurl, { action: 'yatoon_option_library_get', nonce: yatoonOptionGroups.nonce }).done(resp => {
            if ($dialog !== thisDialog) return;
            if (!resp.success) { message(resp.data.message || 'Could not load the group library.', true); return; }
            setLib(resp.data); libDirty = false; libOpen = new Set(lib.templates.length <= 2 ? lib.templates.map(t => t.id) : []); libRender(); $dialog.find('.yol-save').prop('disabled', false);
        }).fail(() => { if ($dialog === thisDialog) message('Could not load the group library. Close and try again.', true); });
    }
    function setLib(data) {
        lib = { templates: (data.templates || []).map(t => ({ ...t, options: (t.options || []).map(o => ({ ...o })) })), services: data.services || [], applied: data.applied || {}, revision: data.revision, platform: data.platform || '' };
    }
    function libPayload() {
        return lib.templates.map(t => ({ id: t.id, name: t.name, mode: t.mode, required: !!t.required, display: t.display || 'fixed', options: t.options.map(o => ({ name: o.name, minutes: o.minutes, price: o.price, price_mode: o.price_mode || 'auto', square_id: o.square_id || '', square_version: o.square_version || null })) }));
    }
    function close() {
        if (busy || (isDirty() && !window.confirm('Discard unsaved option group changes?'))) return;
        $dialog.remove(); $dialog = null;
        $(document).off('keydown.yog');
        if (opener) opener.focus();
    }
    function message(text, error) { $dialog.find('.yog-status').text(text).toggleClass('is-error', !!error); }
    function swap(list, a, b) { const t = list[a]; list[a] = list[b]; list[b] = t; }
    $(document).on('click', '.yatoon-edit-option-groups', function (event) {
        event.preventDefault(); event.stopPropagation();
        if ($dialog) return;
        opener = this; dirty = false; saved = false; busy = false;
        let serviceId = $(this).data('service-id');
        if (!serviceId) { const $checked = $('.sbs-svc-chk:checked'); if ($checked.length === 1) serviceId = $checked.closest('tr.sbs-main-service-row').find('.yatoon-edit-option-groups').first().data('service-id'); }
        services = null; sources = null; openSet = new Set(); lib = null; libDirty = false; libSources = null; libSel = {}; state = null;
        $dialog = $('<div class="yog-overlay"><section class="yog-dialog" role="dialog" aria-modal="true" aria-labelledby="yog-title"><header><h2 id="yog-title">Option groups</h2><nav class="yog-tabs" role="tablist" aria-label="Option group views"><button type="button" class="yog-tab" role="tab" data-view="library">Group library</button><button type="button" class="yog-tab" role="tab" data-view="service">By service</button></nav><label class="yog-switch" hidden>Service <select class="yog-service-switch" aria-label="Choose service"><option value="">Choose a service…</option></select></label><button type="button" class="button yog-close" aria-label="Close option groups">Close</button></header><div class="yog-body">Loading…</div><footer><span class="yog-status" role="status" aria-live="polite"></span><button type="button" class="button yog-reload" hidden>Reload Services</button><button type="button" class="button button-primary yol-save" disabled>Save library</button><button type="button" class="button button-primary yog-save" disabled hidden>Save changes</button></footer></section></div>').appendTo('body');
        $dialog.find('.yog-close').trigger('focus');
        const thisDialog = $dialog;
        function loadService(id) {
            dirty = false; state = null; sources = null; $dialog.find('.yog-save').prop('disabled', true); $dialog.find('.yog-status').text('');
            if (!id) { $dialog.find('.yog-body').html('<p class="yog-main-rule">Choose a service above to manage its option groups.</p>'); $dialog.find('#yog-title').text('Option groups'); return; }
            $dialog.find('.yog-body').text('Loading…');
            $.post(ajaxurl, { action: 'yatoon_option_groups_get', nonce: yatoonOptionGroups.nonce, service_id: id }).done(resp => {
                if ($dialog !== thisDialog) return;
                if (!resp.success) { message(resp.data.message || 'Could not load options.', true); return; }
                init(resp.data); defaultOpen(); $dialog.find('#yog-title').text('Option groups'); $dialog.find('.yog-service-switch').val(String(state.service.id)); render(); $dialog.find('.yog-save').prop('disabled', false);
            }).fail(() => { if ($dialog === thisDialog) message('Could not load options. Close and try again.', true); });
        }
        $.post(ajaxurl, { action: 'yatoon_option_groups_services', nonce: yatoonOptionGroups.nonce }).done(resp => {
            if ($dialog !== thisDialog || !resp.success) return;
            services = resp.data.services || [];
            const cats = {};
            services.forEach(sv => { (cats[sv.category || 'Other'] = cats[sv.category || 'Other'] || []).push(sv); });
            $dialog.find('.yog-service-switch').append(Object.entries(cats).map(([cat, list]) => '<optgroup label="' + esc(cat) + '">' + list.map(sv => '<option value="' + Number(sv.id) + '">' + esc(sv.name) + '</option>').join('') + '</optgroup>').join('')).val(state ? String(state.service.id) : (serviceId ? String(serviceId) : ''));
        });
        $dialog.on('change', '.yog-service-switch', function () {
            const next = $(this).val();
            if (dirty && !window.confirm('Discard unsaved option group changes?')) { $(this).val(state ? String(state.service.id) : ''); return; }
            loadService(next);
        });
        function setView(next) {
            view = next;
            $dialog.find('.yog-tab').each(function () { const on = $(this).data('view') === view; $(this).toggleClass('is-active', on).attr('aria-selected', on); });
            $dialog.find('.yog-switch').prop('hidden', view !== 'service');
            $dialog.find('.yol-save').prop('hidden', view !== 'library'); $dialog.find('.yog-save').prop('hidden', view !== 'service');
            $dialog.find('.yog-status').text('');
            if (view === 'library') { if (lib) { libRender(); } else { loadLibrary(); } }
            else if (state) { render(); } else { loadService(Number($dialog.find('.yog-service-switch').val()) || serviceId || 0); }
        }
        $dialog.on('click', '.yog-tab', function () {
            const next = $(this).data('view');
            if (next === view) return;
            setView(next);
        });
        setView(serviceId ? 'service' : 'library');
        $(document).on('keydown.yog', function (e) {
            if (e.key === 'Escape') { e.preventDefault(); close(); }
            if (e.key !== 'Tab' || !$dialog) return;
            const $focusable = $dialog.find('button:visible:enabled,input:visible:enabled,select:visible:enabled');
            const first = $focusable[0], last = $focusable[$focusable.length - 1];
            if (e.shiftKey && document.activeElement === first) { e.preventDefault(); last.focus(); }
            else if (!e.shiftKey && document.activeElement === last) { e.preventDefault(); first.focus(); }
        });
        $dialog.on('click', '.yog-close', close).on('click', '.yog-reload', () => { if (!dirty || window.confirm('Discard unsaved changes and reload Services?')) window.location.reload(); });
        $dialog.on('input change', '[data-field]', function (e) {
            dirty = true;
            const $el = $(this), field = $el.data('field'), val = $el.is(':checkbox') ? $el.prop('checked') : $el.val();
            const $row = $el.closest('[data-option-id],[data-new-index]'), $group = $el.closest('.yog-group-head');
            if ($row.length && $row.is('[data-new-index]')) {
                const entry = state.new_options[$row.data('new-index')];
                if (field === 'source') {
                    delete entry.source_service_id; delete entry.source_option_id;
                    const kind = String(val).slice(0, 1), id = Number(String(val).slice(2));
                    const hit = kind === 's' ? sources.services.find(x => x.id === id) : kind === 'o' ? sources.options.find(x => x.id === id) : null;
                    if (hit) { entry[kind === 's' ? 'source_service_id' : 'source_option_id'] = id; entry.name = hit.name; entry.duration = hit.minutes; entry.price = hit.price; }
                    render(); return;
                }
                entry[field] = val;
                if (field === 'group_id' && e.type === 'change') { openSet.add(String(val)); render(); }
            } else if ($row.length) {
                const id = Number($row.data('option-id'));
                if (field === 'name' || field === 'duration' || field === 'price') { const o = optionById(id); state.edits[id] = { name: value(o, 'name'), duration: value(o, 'duration'), price: value(o, 'price'), [field]: val }; }
                else { state.rules[id] = { ...(state.rules[id] || {}), [field]: val }; if (field === 'group_id' && e.type === 'change') { openSet.add(String(val)); render(); } }
            } else if ($group.length) {
                state.groups.find(g => g.id === $el.closest('[data-group-id]').data('group-id'))[field] = val;
                if (field === 'name' && e.type === 'change') render();
            }
        });
        $dialog.on('click', '.yog-toggle', function () {
            const $card = $(this).closest('[data-group-id]'), id = String($card.data('group-id')), open = !openSet.has(id);
            if (open) openSet.add(id); else openSet.delete(id);
            $card.toggleClass('is-open', open).children('.yog-group-body').prop('hidden', !open);
            $(this).attr('aria-expanded', open).find('.yog-caret').text(open ? '▾' : '▸');
        });
        $dialog.on('click', '.yog-expand-all', () => { openSet = new Set(state.groups.map(g => g.id).concat(['addons'])); render(); });
        $dialog.on('click', '.yog-collapse-all', () => { openSet = new Set(); render(); });
        $dialog.on('click', '.yog-up, .yog-down', function () {
            const id = Number($(this).closest('[data-option-id]').data('option-id')), g = groupOf(id), up = $(this).hasClass('yog-up');
            const peers = state.order.filter(x => !state.deletes.includes(x) && groupOf(x) === g), at = peers.indexOf(id), other = peers[at + (up ? -1 : 1)];
            if (other == null) return;
            swap(state.order, state.order.indexOf(id), state.order.indexOf(other)); dirty = true; render();
            $dialog.find('[data-option-id="' + id + '"] .' + (up ? 'yog-up' : 'yog-down')).filter(':enabled').trigger('focus');
        });
        $dialog.on('click', '.yog-group-up, .yog-group-down', function () {
            const id = $(this).closest('[data-group-id]').data('group-id'), at = state.groups.findIndex(g => g.id === id), to = at + ($(this).hasClass('yog-group-up') ? -1 : 1);
            if (to < 0 || to >= state.groups.length) return;
            swap(state.groups, at, to); dirty = true; render();
        });
        $dialog.on('click', '.yog-delete', function () {
            const id = Number($(this).closest('[data-option-id]').data('option-id')), o = optionById(id);
            if (!window.confirm('Delete “' + value(o, 'name') + '”? It is removed when you save and cannot be undone.')) return;
            state.deletes.push(id); dirty = true; render();
        });
        $dialog.on('click', '.yog-undo-delete', function () { state.deletes = []; render(); });
        $dialog.on('click', '.yog-add-group', function () {
            dirty = true; const fresh = { id: 'group_' + Date.now().toString(36), name: '', mode: 'single', required: false, display: 'fixed' }; state.groups.push(fresh); openSet.add(fresh.id); render(); $dialog.find('.yog-group-card:not(.yog-ungrouped):last input[data-field=name]').trigger('focus');
        });
        $dialog.on('click', '.yog-remove-group', function () {
            const id = $(this).closest('[data-group-id]').data('group-id');
            if (!window.confirm('Remove this group? Its options will become optional, multi-select add-ons. No options will be deleted.')) return;
            dirty = true; state.groups = state.groups.filter(g => g.id !== id);
            Object.values(state.rules).concat(state.new_options).forEach(r => { if (r.group_id === id) r.group_id = 'addons'; }); render();
        });
        $dialog.on('click', '.yog-art-preset', function () {
            const tiers = state.options.filter(o => isAddon(o) && /^(simple|standard|advanced) nail art(?:\s*\([^)]*\))?\s*$/i.test(o.name.trim()));
            if (!tiers.length) { message('No Simple, Standard or Advanced Nail Art add-ons found. You can create a group and assign options manually.', true); return; }
            let group = state.groups.find(g => g.name.trim().toLowerCase() === 'nail art');
            if (!group) { group = { id: 'nail_art_' + Date.now().toString(36), name: 'Nail Art', mode: 'single', required: false, display: 'collapsed' }; state.groups.push(group); }
            group.mode = 'single'; group.required = false;
            tiers.forEach(o => { state.rules[o.id] = { ...(state.rules[o.id] || {}), group_id: group.id }; }); openSet.add(group.id); dirty = true; render(); message('Nail Art tiers assigned to optional single choice. Save to apply.');
        });
        $dialog.on('click', '.yog-add-option', function () {
            dirty = true; state.new_options.push({ name: '', price: 0, duration: 0, group_id: $(this).data('target-group') || 'addons', price_mode: 'fixed' }); openSet.add(String($(this).data('target-group') || 'addons'));
            const at = state.new_options.length - 1; render(); loadSources(() => { if (state) { render(); $dialog.find('[data-new-index="' + at + '"] select[data-field=source]').trigger('focus'); } });
        });
        $dialog.on('click', '.yog-remove-new', function () { dirty = true; state.new_options.splice($(this).closest('[data-new-index]').data('new-index'), 1); render(); });
        $dialog.on('click', '.yog-load-targets', function () {
            if (dirty) { message('Save these group changes before applying them to other services.', true); return; }
            const $status = $dialog.find('.yog-sync-status').text('Loading services…').removeClass('is-error');
            $.post(ajaxurl, { action:'yatoon_option_groups_targets', nonce:yatoonOptionGroups.nonce, service_id:state.service.id }).done(resp => {
                if (!resp.success) { $status.text(resp.data.message || 'Could not load services.').addClass('is-error'); return; }
                const rows = (resp.data.services || []).map(s => '<label class="yog-target"><input type="checkbox" value="' + Number(s.id) + '"> ' + esc(s.name) + (s.category ? ' <small>' + esc(s.category) + '</small>' : '') + '</label>').join('');
                $dialog.find('.yog-targets').html(rows || '<p>No other services found.</p>'); $status.text('');
            }).fail(() => $status.text('Could not load services.').addClass('is-error'));
        });
        $dialog.on('change', '.yog-targets input, .yog-sync-group', function () {
            const ready = $dialog.find('.yog-targets input:checked').length && $dialog.find('.yog-sync-group:checked').length;
            $dialog.find('.yog-sync-apply').prop('disabled', !ready || dirty);
        });
        $dialog.on('click', '.yog-sync-apply', function () {
            if (dirty) { message('Save these group changes before applying them to other services.', true); return; }
            const target_ids = $dialog.find('.yog-targets input:checked').map(function(){ return Number(this.value); }).get();
            const group_ids = $dialog.find('.yog-sync-group:checked').map(function(){ return String(this.value); }).get();
            const $button = $(this), $status = $dialog.find('.yog-sync-status').text('Applying…').removeClass('is-error');
            $button.prop('disabled', true);
            $.post(ajaxurl, { action:'yatoon_option_groups_sync', nonce:yatoonOptionGroups.nonce, service_id:state.service.id, target_ids, group_ids, replace:$dialog.find('.yog-sync-replace').is(':checked') ? 1 : 0 }).done(resp => {
                if (!resp.success) { $status.text(resp.data.message || 'Could not apply groups.').addClass('is-error'); return; }
                const results = (resp.data.targets || []).map(t => t.name + ': ' + t.created + ' added, ' + t.matched + ' matched').join(' · ');
                $status.text(results || 'No services were changed.');
            }).fail(() => $status.text('Could not apply groups.').addClass('is-error')).always(() => $button.prop('disabled', false));
        });
        /* library handlers */
        const tIdx = el => Number($(el).closest('[data-t]').data('t'));
        $dialog.on('input change', '[data-tfield]', function (e) {
            libDirty = true;
            const $el = $(this), field = $el.data('tfield'), val = $el.is(':checkbox') ? $el.prop('checked') : $el.val();
            const t = lib.templates[tIdx(this)]; t[field] = val;
            if (e.type === 'change' && (field === 'name' || field === 'mode' || field === 'required')) libRender();
        });
        $dialog.on('input change', '[data-lfield]', function (e) {
            libDirty = true;
            const $el = $(this), field = $el.data('lfield'), $row = $el.closest('[data-o]'), ti = tIdx(this), o = lib.templates[ti].options[Number($row.data('o'))];
            const val = $el.val();
            if (field === 'source') {
                const kind = String(val).slice(0, 1), id = Number(String(val).slice(2));
                const hit = kind === 's' ? libSources.services.find(x => x.id === id) : kind === 'o' ? libSources.options.find(x => x.id === id) : null;
                if (hit) { o.name = hit.name; o.minutes = hit.minutes; o.price = hit.price; o.square_id = hit.square_id || ''; o.square_version = hit.square_version || null; o._source = val; }
                else { o.square_id = ''; o.square_version = null; o._source = ''; }
                libRender(); return;
            }
            o[field] = val; if (field === 'name' || field === 'minutes' || field === 'price') { /* typing keeps the Square link */ }
        });
        $dialog.on('click', '.yol-toggle', function () {
            const $card = $(this).closest('[data-tid]'), id = String($card.data('tid')), open = !libOpen.has(id);
            if (open) libOpen.add(id); else libOpen.delete(id);
            $card.toggleClass('is-open', open).children('.yog-group-body').prop('hidden', !open);
            $(this).attr('aria-expanded', open).find('.yog-caret').text(open ? '▾' : '▸');
        });
        $dialog.on('click', '.yol-expand-all', () => { libOpen = new Set(lib.templates.map(t => t.id)); libRender(); });
        $dialog.on('click', '.yol-collapse-all', () => { libOpen = new Set(); libRender(); });
        $dialog.on('click', '.yol-add-group', function () {
            libDirty = true; const t = { id: 'grp_' + Date.now().toString(36), name: '', mode: 'single', required: false, display: 'fixed', options: [] }; lib.templates.push(t); libOpen.add(t.id); libRender();
            $dialog.find('.yog-group-card:last input[data-tfield=name]').trigger('focus');
        });
        $dialog.on('click', '.yol-remove-group', function () {
            const t = lib.templates[tIdx(this)];
            if (!window.confirm('Remove “' + (t.name || 'this group') + '” from the library? Services that already use it keep their own copy.')) return;
            libDirty = true; lib.templates.splice(tIdx(this), 1); libRender();
        });
        $dialog.on('click', '.yol-gup, .yol-gdown', function () {
            const at = tIdx(this), to = at + ($(this).hasClass('yol-gup') ? -1 : 1);
            if (to < 0 || to >= lib.templates.length) return;
            swap(lib.templates, at, to); libDirty = true; libRender();
        });
        $dialog.on('click', '.yol-up, .yol-down', function () {
            const ti = tIdx(this), oi = Number($(this).closest('[data-o]').data('o')), to = oi + ($(this).hasClass('yol-up') ? -1 : 1), list = lib.templates[ti].options;
            if (to < 0 || to >= list.length) return;
            swap(list, oi, to); libDirty = true; libRender();
        });
        $dialog.on('click', '.yol-del', function () {
            const ti = tIdx(this), oi = Number($(this).closest('[data-o]').data('o')), o = lib.templates[ti].options[oi];
            if (!window.confirm('Remove “' + o.name + '” from this group? Services that already have it keep it.')) return;
            lib.templates[ti].options.splice(oi, 1); libDirty = true; libRender();
        });
        $dialog.on('click', '.yol-add-option', function () {
            const ti = tIdx(this); libDirty = true; libOpen.add(lib.templates[ti].id);
            lib.templates[ti].options.push({ name: '', minutes: 0, price: 0, price_mode: 'fixed', square_id: '', square_version: null, _fresh: true });
            libRender(); const at = lib.templates[ti].options.length - 1;
            loadLibSources(() => { if (lib && $dialog) { libRender(); $dialog.find('[data-t="' + ti + '"] [data-o="' + at + '"] select[data-lfield=source]').trigger('focus'); } });
        });
        $dialog.on('input', '.yol-filter', function () {
            const q = String($(this).val()).trim().toLowerCase(), $list = $(this).closest('.yol-apply');
            $list.find('.yog-target').each(function () { $(this).prop('hidden', q !== '' && String($(this).data('name')).indexOf(q) === -1); });
        });
        $dialog.on('change', '.yol-target', function () {
            const tid = String($(this).closest('[data-tid]').data('tid')), set = libSel[tid] || (libSel[tid] = new Set()), id = Number(this.value);
            if (this.checked) set.add(id); else set.delete(id);
        });
        $dialog.on('click', '.yol-pick-used, .yol-pick-all, .yol-pick-none', function () {
            const t = lib.templates[tIdx(this)], used = new Set((lib.applied[t.id] || []).map(Number));
            const set = libSel[t.id] = new Set(); const mode = $(this).hasClass('yol-pick-used') ? 'used' : $(this).hasClass('yol-pick-all') ? 'all' : 'none';
            lib.services.forEach(sv => { if (mode === 'all' || (mode === 'used' && used.has(Number(sv.id)))) set.add(Number(sv.id)); });
            libRender();
        });
        $dialog.on('click', '.yol-apply-go, .yol-remove-go', function () {
            const remove = $(this).hasClass('yol-remove-go'), t = lib.templates[tIdx(this)], ids = Array.from(libSel[t.id] || []);
            const $status = $(this).closest('.yol-apply').find('.yol-apply-status').removeClass('is-error');
            if (libDirty) { $status.text('Save the library first, then apply.').addClass('is-error'); return; }
            if (!ids.length) { $status.text('Select at least one service.').addClass('is-error'); return; }
            if (remove && !window.confirm('Remove “' + t.name + '” from ' + ids.length + ' service(s)? Their add-ons stay as ungrouped add-ons.')) return;
            const overwrite = $(this).closest('.yol-apply').find('.yol-overwrite').is(':checked') ? 1 : 0;
            busy = true; $dialog.find('button,input,select').prop('disabled', true); $status.text(remove ? 'Removing…' : 'Applying…');
            $.post(ajaxurl, { action: 'yatoon_option_library_apply', nonce: yatoonOptionGroups.nonce, template_id: t.id, target_ids: ids, remove: remove ? 1 : 0, overwrite }).done(resp => {
                if (!resp.success) { message(resp.data.message || 'Could not apply the group.', true); return; }
                lib.applied = resp.data.applied || {}; lib.revision = resp.data.revision; libSel[t.id] = new Set();
                const rs = resp.data.results || [];
                const text = remove ? 'Removed from ' + rs.length + ' service(s).' : 'Applied to ' + rs.length + ' service(s): ' + rs.reduce((a, r) => a + r.created, 0) + ' add-on(s) created, ' + rs.reduce((a, r) => a + r.matched, 0) + ' reused.';
                $dialog.find('.yog-reload').prop('hidden', false); libRender(); message(text);
            }).fail(() => message('Could not confirm the change. Reload and check before retrying.', true)).always(() => { busy = false; $dialog.find('header button, header select, footer button').prop('disabled', false); if (lib && view === 'library') libRender(); });
        });
        $dialog.on('click', '.yol-import-open', function () {
            const $box = $dialog.find('.yol-import');
            if (libDirty) { message('Save the library first, then import.', true); return; }
            $box.prop('hidden', false).html('<p><label>Import from <select class="yol-import-service"><option value="">Choose a service…</option>' + lib.services.map(sv => '<option value="' + Number(sv.id) + '">' + esc(sv.name) + '</option>').join('') + '</select></label></p><div class="yol-import-groups"></div>');
        });
        $dialog.on('change', '.yol-import-service', function () {
            const id = Number($(this).val()), $out = $dialog.find('.yol-import-groups').text('');
            if (!id) return;
            $out.text('Loading…');
            $.post(ajaxurl, { action: 'yatoon_option_groups_get', nonce: yatoonOptionGroups.nonce, service_id: id }).done(resp => {
                if (!resp.success) { $out.text(resp.data.message || 'Could not load groups.'); return; }
                const groups = Object.entries(resp.data.config.groups || {}), have = new Set(lib.templates.map(t => t.id));
                const count = gid => (resp.data.options || []).filter(o => isAddon(o) && ((resp.data.config.options || {})[o.id] || {}).group_id === gid).length;
                const rows = groups.filter(([gid]) => !have.has(gid)).map(([gid, g]) => '<label class="yog-target"><input type="checkbox" class="yol-import-group" value="' + esc(gid) + '" checked> ' + esc(g.name || gid) + ' <small>' + count(gid) + ' option(s)</small></label>').join('');
                $out.html(rows ? '<div class="yog-sync-groups">' + rows + '</div><p><button type="button" class="button button-primary yol-import-go" data-service="' + id + '">Import selected groups</button></p>' : '<p class="yog-empty">This service has no groups that are not already in the library.</p>');
            }).fail(() => $out.text('Could not load groups.'));
        });
        $dialog.on('click', '.yol-import-go', function () {
            const service_id = Number($(this).data('service')), group_ids = $dialog.find('.yol-import-group:checked').map(function () { return String(this.value); }).get();
            if (!group_ids.length) return;
            busy = true; $dialog.find('button,input,select').prop('disabled', true); message('Importing…');
            $.post(ajaxurl, { action: 'yatoon_option_library_import', nonce: yatoonOptionGroups.nonce, service_id, group_ids }).done(resp => {
                if (!resp.success) { message(resp.data.message || 'Could not import.', true); return; }
                setLib(resp.data); lib.templates.forEach(t => libOpen.add(t.id)); libRender(); message('Imported ' + resp.data.added + ' group(s).');
            }).fail(() => message('Could not confirm the import. Reload and check before retrying.', true)).always(() => { busy = false; $dialog.find('header button, header select, footer button').prop('disabled', false); });
        });
        $dialog.on('click', '.yol-save', function () {
            const problems = lib.templates.filter(t => !String(t.name).trim() || t.options.some(o => !String(o.name).trim()));
            if (problems.length) { message('Every group and option needs a name.', true); return; }
            busy = true; $dialog.find('button,input,select').prop('disabled', true); message('Saving…');
            $.post(ajaxurl, { action: 'yatoon_option_library_save', nonce: yatoonOptionGroups.nonce, revision: lib.revision, templates: JSON.stringify(libPayload()) }).done(resp => {
                if (!resp.success) { message(resp.data.message || 'Could not save the group library.', true); return; }
                setLib(resp.data); libDirty = false; libRender(); message('Library saved. Apply a group to services to use it.');
            }).fail(() => message('Save could not be confirmed. Close and reopen to check before retrying.', true)).always(() => { busy = false; $dialog.find('header button, header select, footer button').prop('disabled', false); if (lib && view === 'library') libRender(); });
        });
        $dialog.on('click', '.yog-save', function () {
            if (state.deletes.length && !window.confirm('Delete ' + state.deletes.length + ' option(s) permanently?')) return;
            const options = {};
            state.options.forEach(o => {
                if (state.deletes.includes(Number(o.id))) return;
                options[o.id] = { group_id: isAddon(o) ? 'addons' : 'main', price_mode: 'auto', ...(state.rules[o.id] || {}) };
                if (isAddon(o) && !options[o.id].group_id) options[o.id].group_id = 'addons';
                if (isAddon(o)) options[o.id].group_id = groupOf(o.id);
            });
            const updates = {};
            Object.keys(state.edits).forEach(id => { if (!state.deletes.includes(Number(id))) updates[id] = state.edits[id]; });
            const order = state.order.filter(id => !state.deletes.includes(id));
            busy = true; $dialog.find('button,input,select').prop('disabled', true); message('Saving…');
            $.post(ajaxurl, { action: 'yatoon_option_groups_save', nonce: yatoonOptionGroups.nonce, service_id: state.service.id, revision: state.revision, config: JSON.stringify({ groups: state.groups, options, new_options: state.new_options, updates, deletes: state.deletes, order }) }).done(resp => {
                if (!resp.success) { message(resp.data.message || 'Could not save settings.', true); return; }
                init(resp.data); dirty = false; saved = true; render(); message('Saved. Reload Services to refresh the existing option editor.'); $dialog.find('.yog-reload').prop('hidden', false);
            }).fail(() => message('Save could not be confirmed. Close and reopen to check before retrying.', true)).always(() => { busy = false; $dialog.find('header button, footer button').prop('disabled', false); render(); });
        });
    });
})(jQuery);
