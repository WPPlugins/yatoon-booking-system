(function ($) {
    'use strict';
    const esc = value => String(value == null ? '' : value).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    let state, $dialog, opener, dirty = false, saved = false, busy = false;
    const priceModes = { auto: 'Legacy / automatic', fixed: 'Fixed (0 = Included)', varies: 'Price varies by design' };
    function init(data) {
        state = { service: data.service, revision: data.revision, groups: Object.entries(data.config.groups || {}).map(([id, group]) => ({ id, ...group })), options: data.options || [], rules: data.config.options || {}, new_options: [] };
    }
    function groupSelect(id, rule, addon) {
        if (!addon) return '<span>Main — required, single</span>';
        const group = rule.group_id || 'addons';
        return '<select data-field="group_id" aria-label="Option group"><option value="addons">Other add-ons (optional, multiple)</option>' + state.groups.map(g => '<option value="' + esc(g.id) + '"' + (g.id === group ? ' selected' : '') + '>' + esc(g.name || 'Unnamed group') + '</option>').join('') + '</select>';
    }
    function modeSelect(value) {
        return '<select data-field="price_mode" aria-label="Price type">' + Object.entries(priceModes).map(([key, label]) => '<option value="' + key + '"' + (key === (value || 'auto') ? ' selected' : '') + '>' + label + '</option>').join('') + '</select>';
    }
    function render() {
        const groups = state.groups.map(g => '<div class="yog-group" data-group-id="' + esc(g.id) + '"><label>Group name<input data-field="name" value="' + esc(g.name) + '" maxlength="100"></label><label>Selection<select data-field="mode"><option value="single"' + (g.mode === 'single' ? ' selected' : '') + '>Single choice</option><option value="multiple"' + (g.mode === 'multiple' ? ' selected' : '') + '>Multiple choices</option></select></label><label class="yog-required"><input type="checkbox" data-field="required"' + (g.required ? ' checked' : '') + '> Required</label><label>Display<select data-field="display">' + Object.entries({ fixed: 'Always expanded', expanded: 'Collapsible — start open', collapsed: 'Collapsible — start closed' }).map(([value, label]) => '<option value="' + value + '"' + (value === (g.display || 'fixed') ? ' selected' : '') + '>' + label + '</option>').join('') + '</select></label><button type="button" class="button yog-remove-group">Remove group</button></div>').join('');
        const options = state.options.map(o => {
            const rule = state.rules[o.id] || {};
            return '<tr data-option-id="' + o.id + '"><td>' + esc(o.name) + '<small>' + (o.group_name === 'Add-on' ? 'Add-on' : 'Main service variation') + '</small></td><td>' + groupSelect(o.id, rule, o.group_name === 'Add-on') + '</td><td>' + modeSelect(rule.price_mode) + '</td></tr>';
        }).join('');
        const newOptions = state.new_options.map((o, i) => '<tr data-new-index="' + i + '"><td><input data-field="name" aria-label="New option name" placeholder="e.g. Round" value="' + esc(o.name) + '"><div class="yog-new-price"><label>Extra price<input type="number" data-field="price" min="0" step="0.01" value="' + esc(o.price) + '"></label><label>Extra minutes<input type="number" data-field="duration" min="0" step="1" value="' + esc(o.duration) + '"></label></div><button type="button" class="button-link yog-remove-new">Remove new option</button></td><td>' + groupSelect(i, o, true) + '</td><td>' + modeSelect(o.price_mode) + '</td></tr>').join('');
        const sync = '<details class="yog-sync"><summary>Apply groups to other services</summary><p>Copy the selected groups from this service. Missing same-name add-ons are created; existing target prices, minutes and extra options are kept.</p><div class="yog-sync-groups">' + state.groups.map(g => '<label><input type="checkbox" class="yog-sync-group" value="' + esc(g.id) + '" checked> ' + esc(g.name) + '</label>').join(' ') + '</div><p><button type="button" class="button yog-load-targets">Choose target services</button> <label><input type="checkbox" class="yog-sync-replace"> Update matching group rules/assignments</label></p><div class="yog-targets"></div><p><button type="button" class="button button-primary yog-sync-apply" disabled>Apply selected groups</button> <span class="yog-sync-status" role="status"></span></p></details>';
        $dialog.find('.yog-body').html('<p class="yog-main-rule">Main service variations always require exactly one choice. Add-on group rules never replace that requirement.</p><h3>Add-on groups</h3><div class="yog-groups">' + groups + '</div><p><button type="button" class="button yog-add-group">Add group</button> <button type="button" class="button yog-art-preset">Group Nail Art tiers</button></p><p>Required applies to the group: choose at least one. Single choice means at most one, even when optional. Ungrouped add-ons remain optional and allow multiple choices.</p><h3>Assign options and price types</h3><p>Fixed with a zero price displays Included. Legacy / automatic preserves existing pricing labels. Edit existing amounts and minutes in the service option editor.</p><div class="yog-table-wrap"><table class="widefat"><thead><tr><th>Option</th><th>Group</th><th>Price type</th></tr></thead><tbody>' + options + newOptions + '</tbody></table></div><p><button type="button" class="button yog-add-option">Add new add-on / shape</button></p>' + sync);
    }
    function close() {
        if (busy || (dirty && !window.confirm('Discard unsaved option group changes?'))) return;
        $dialog.remove(); $dialog = null;
        $(document).off('keydown.yog');
        if (opener) opener.focus();
    }
    function message(text, error) { $dialog.find('.yog-status').text(text).toggleClass('is-error', !!error); }
    $(document).on('click', '.yatoon-edit-option-groups', function (event) {
        event.preventDefault(); event.stopPropagation();
        if ($dialog) return;
        opener = this; dirty = false; saved = false; busy = false;
        const serviceId = $(this).data('service-id');
        $dialog = $('<div class="yog-overlay"><section class="yog-dialog" role="dialog" aria-modal="true" aria-labelledby="yog-title"><header><h2 id="yog-title">Option groups</h2><button type="button" class="button yog-close" aria-label="Close option groups">Close</button></header><div class="yog-body">Loading…</div><footer><span class="yog-status" role="status" aria-live="polite"></span><button type="button" class="button yog-reload" hidden>Reload Services</button><button type="button" class="button button-primary yog-save" disabled>Save groups</button></footer></section></div>').appendTo('body');
        $dialog.find('.yog-close').trigger('focus');
        const loadingDialog = $dialog;
        $.post(ajaxurl, { action: 'yatoon_option_groups_get', nonce: yatoonOptionGroups.nonce, service_id: serviceId }).done(resp => {
            if ($dialog !== loadingDialog) return;
            if (!resp.success) { message(resp.data.message || 'Could not load options.', true); return; }
            init(resp.data); $dialog.find('#yog-title').text('Option groups — ' + state.service.name); render(); $dialog.find('.yog-save').prop('disabled', false);
        }).fail(() => { if ($dialog === loadingDialog) message('Could not load options. Close and try again.', true); });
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
            const $el = $(this), field = $el.data('field'), value = $el.is(':checkbox') ? $el.prop('checked') : $el.val();
            const $group = $el.closest('[data-group-id]'), $new = $el.closest('[data-new-index]'), $row = $el.closest('[data-option-id]');
            if ($group.length) { state.groups.find(g => g.id === $group.data('group-id'))[field] = value; }
            else if ($new.length) { state.new_options[$new.data('new-index')][field] = value; }
            else { const id = $row.data('option-id'); state.rules[id] = { ...(state.rules[id] || {}), [field]: value }; }
            if ($group.length && field === 'name' && e.type === 'change') render();
        });
        $dialog.on('click', '.yog-add-group', function () {
            dirty = true; state.groups.push({ id: 'group_' + Date.now().toString(36), name: '', mode: 'single', required: false, display: 'fixed' }); render(); $dialog.find('.yog-group:last input[data-field=name]').trigger('focus');
        });
        $dialog.on('click', '.yog-remove-group', function () {
            const id = $(this).closest('[data-group-id]').data('group-id');
            if (!window.confirm('Remove this group? Its options will become optional, multi-select add-ons. No options will be deleted.')) return;
            dirty = true; state.groups = state.groups.filter(g => g.id !== id);
            Object.values(state.rules).concat(state.new_options).forEach(r => { if (r.group_id === id) r.group_id = 'addons'; }); render();
        });
        $dialog.on('click', '.yog-art-preset', function () {
            const tiers = state.options.filter(o => o.group_name === 'Add-on' && /^(simple|standard|advanced) nail art(?:\s*\([^)]*\))?\s*$/i.test(o.name.trim()));
            if (!tiers.length) { message('No Simple, Standard or Advanced Nail Art add-ons found. You can create a group and assign options manually.', true); return; }
            let group = state.groups.find(g => g.name.trim().toLowerCase() === 'nail art');
            if (!group) { group = { id: 'nail_art_' + Date.now().toString(36), name: 'Nail Art', mode: 'single', required: false, display: 'collapsed' }; state.groups.push(group); }
            group.mode = 'single'; group.required = false;
            tiers.forEach(o => { state.rules[o.id] = { ...(state.rules[o.id] || {}), group_id: group.id }; }); dirty = true; render(); message('Nail Art tiers assigned to optional single choice. Save to apply.');
        });
        $dialog.on('click', '.yog-add-option', function () { dirty = true; state.new_options.push({ name: '', price: 0, duration: 0, group_id: state.groups.length ? state.groups[state.groups.length - 1].id : 'addons', price_mode: 'fixed' }); render(); $dialog.find('[data-new-index]:last input[data-field=name]').trigger('focus'); });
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
        $dialog.on('click', '.yog-save', function () {
            const options = {};
            state.options.forEach(o => { options[o.id] = { group_id: o.group_name === 'Add-on' ? 'addons' : 'main', price_mode: 'auto', ...(state.rules[o.id] || {}) }; });
            busy = true; $dialog.find('button,input,select').prop('disabled', true); message('Saving…');
            $.post(ajaxurl, { action: 'yatoon_option_groups_save', nonce: yatoonOptionGroups.nonce, service_id: state.service.id, revision: state.revision, config: JSON.stringify({ groups: state.groups, options, new_options: state.new_options }) }).done(resp => {
                if (!resp.success) { message(resp.data.message || 'Could not save settings.', true); return; }
                init(resp.data); dirty = false; saved = true; render(); message('Saved. Reload Services to refresh the existing option editor.'); $dialog.find('.yog-reload').prop('hidden', false);
            }).fail(() => message('Save could not be confirmed. Close and reopen to check before retrying.', true)).always(() => { busy = false; $dialog.find('button,input,select').prop('disabled', false); });
        });
    });
})(jQuery);
