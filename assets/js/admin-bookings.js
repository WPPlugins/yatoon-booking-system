/*!
 * Yatoon admin — Bookings screen.
 *
 * 4.6.1 V2: extracted from admin/views/bookings.php. It ran as 499 lines of
 * inline <script>, which meant it could not be linted, minified or cached, and
 * it was invisible to any tool that only looks at .js files.
 *
 * PHP-interpolated values now arrive through wp_localize_script as `yatoonBookingsData`.
 *
 * Two smaller blocks stayed inline on purpose: the Square and diagnostics
 * panels are rendered behind PHP conditions, and their scripts run setup code
 * that assumes those panels exist. Moving them would trade a real bug risk for
 * sixty lines.
 */
jQuery(document).ready(function($) {

    // -- Checkbox helpers -------------------------------------------------------
    $('#sbs-select-all-bookings').on('change', function() {
        $('.sbs-booking-checkbox').prop('checked', $(this).prop('checked'));
        $('.sbs-group-checkbox').prop('checked', $(this).prop('checked'));
        updateDeleteButton();
    });
    $(document).on('change', '.sbs-booking-checkbox', function() {
        updateDeleteButton();
        $(this).closest('tr').toggleClass('is-selected', $(this).is(':checked'));
        // Chromium/Edge can fail to repaint this checkbox's own check-mark
        // when other DOM changes (like the row highlight above) happen in
        // the same handler, even though the underlying checked state is
        // correct. Reading offsetHeight does not fix this reliably; cloning
        // the element and swapping it in does force a correct repaint.
        const cb = this;
        const isChecked = cb.checked;
        const freshCb = cb.cloneNode(true);
        freshCb.checked = isChecked;
        cb.parentNode.replaceChild(freshCb, cb);
        const total   = $('.sbs-booking-checkbox').length;
        const checked = $('.sbs-booking-checkbox:checked').length;
        $('#sbs-select-all-bookings').prop('checked', total === checked);
    });
    // Group checkbox: toggle all hidden sub-checkboxes for the group
    $(document).on('change', '.sbs-group-checkbox', function() {
        const gid = $(this).data('gid');
        const checked = $(this).prop('checked');
        $(this).closest('tr').find('.sbs-booking-checkbox').prop('checked', checked);
        updateDeleteButton();
    });
    function updateDeleteButton() {
        const checked = $('.sbs-booking-checkbox:checked').length;
        $('#sbs-delete-selected-bookings')
            .prop('disabled', checked === 0)
            .text(checked > 0 ? 'Delete (' + checked + ')' : 'Delete Selected');
    }

    // Booking search and filters must run against the complete database, not
    // only the current page.  The form submits them to the server; select
    // changes are immediate while text search keeps the explicit Filter button.
    $('#sbs-booking-status-filter, #sbs-booking-design-filter, #sbs-booking-location-filter').on('change', function() {
        $('#sbs-booking-filters').trigger('submit');
    });
    $('#sbs-booking-clear-filters').on('click', function() {
        $('#sbs-booking-search').val('');
        $('#sbs-booking-status-filter').val('active');
        $('#sbs-booking-design-filter').val('');
        $('#sbs-booking-location-filter').val('0');
        $('#sbs-booking-filters').trigger('submit');
    });

    function openDesignGallery(images) {
        const unique = [];
        const seen = {};
        images.forEach(function(item) {
            if (!item.url || seen[item.url]) return;
            seen[item.url] = true;
            unique.push(item);
        });
        let html = '<div id="sbs-design-gallery-modal" style="position:fixed;inset:0;background:rgba(15,23,42,.72);z-index:99999;display:flex;align-items:center;justify-content:center;padding:20px;">';
        html += '<div style="background:#fff;border-radius:10px;max-width:860px;width:100%;max-height:86vh;display:flex;flex-direction:column;box-shadow:0 18px 50px rgba(0,0,0,.35);overflow:hidden;">';
        html += '<div style="padding:18px 22px;border-bottom:1px solid #e5e7eb;display:flex;align-items:center;justify-content:space-between;gap:12px;"><h3 style="margin:0;font-size:20px;">Design Images</h3><button type="button" id="sbs-design-gallery-close" class="button">Close</button></div>';
        html += '<div style="padding:18px 22px;overflow:auto;">';
        if (!unique.length) {
            html += '<p style="margin:0;color:#6b7280;">No design images found for the selected or visible bookings.</p>';
        } else {
            html += '<div class="yatoon-design-gallery-grid">';
            unique.forEach(function(item) {
                const safeUrl = $('<div>').text(item.url).html();
                const safeLabel = $('<div>').text(item.label || 'Design image').html();
                html += '<div class="yatoon-design-gallery-card"><a href="' + safeUrl + '" target="_blank" rel="noopener"><img src="' + safeUrl + '" alt=""><span>' + safeLabel + '</span></a></div>';
            });
            html += '</div>';
        }
        html += '</div></div></div>';
        const modal = $(html);
        $('body').append(modal);
        modal.on('click', function(ev) { if ($(ev.target).is(modal)) modal.remove(); });
        modal.find('#sbs-design-gallery-close').on('click', function() { modal.remove(); });
    }

    $('#sbs-view-design-gallery').on('click', function() {
        let images = $('.sbs-booking-checkbox:checked').map(function() {
            return { url: $(this).data('design-url') || '', label: $(this).data('design-label') || '' };
        }).get();
        if (!images.some(function(item) { return item.url; })) {
            images = $('#sbs-bookings-table tbody tr:visible').map(function() {
                return { url: $(this).data('design-url') || '', label: $(this).data('design-label') || '' };
            }).get();
        }
        openDesignGallery(images);
    });

    $(document).on('click', '.yatoon-booking-design-thumb', function(e) {
        e.preventDefault();
        openDesignGallery([{ url: $(this).attr('href'), label: $(this).closest('tr').data('design-label') || 'Design image' }]);
    });

    // -- Expand / Collapse group rows ------------------------------------------
    function groupElements(gid, selector) {
        return $(selector).filter(function() { return String($(this).attr('data-gid')) === String(gid); });
    }
    function setGroupOpen(gid, open) {
        const $rows = groupElements(gid, '.sbs-group-row');
        const $button = groupElements(gid, '.sbs-toggle-group');
        $rows.hide().filter('[data-folded-cancelled="0"]').toggle(open);
        $rows.find('[data-folded-neighbor="1"]').prop('disabled', true);
        $button.attr('aria-expanded', String(open)).text($button.attr(open ? 'data-collapse' : 'data-expand'));
        const $cancelled = groupElements(gid, '.sbs-toggle-cancelled');
        $cancelled.attr('aria-expanded', 'false').text($cancelled.attr('data-show'));
    }
    $(document).on('click', '.sbs-toggle-group, .sbs-group-header', function(e) {
        if ($(this).is('.sbs-group-header') && $(e.target).closest('button, a, input, select, summary').length) return;
        const gid = $(this).attr('data-gid');
        const open = groupElements(gid, '.sbs-toggle-group').attr('aria-expanded') === 'true';
        setGroupOpen(gid, !open);
    });
    $(document).on('click', '.sbs-toggle-cancelled', function() {
        const gid = $(this).attr('data-gid');
        const open = $(this).attr('aria-expanded') !== 'true';
        if (groupElements(gid, '.sbs-toggle-group').attr('aria-expanded') !== 'true') setGroupOpen(gid, true);
        const $rows = groupElements(gid, '.sbs-group-row');
        $rows.filter('[data-folded-cancelled="1"]').toggle(open);
        $rows.find('[data-folded-neighbor="1"]').prop('disabled', !open);
        $(this).attr('aria-expanded', String(open)).text($(this).attr(open ? 'data-hide' : 'data-show'));
    });

    // -- Move service UP (swap with previous in group) -------------------------
    $(document).on('click', '.sbs-move-service-up', function() {
        const gid     = $(this).data('gid');
        const id_b    = $(this).data('id'); // booking to move up
        const $rows   = $('.sbs-group-' + gid + '[data-booking-id]');
        const rowsArr = $rows.toArray();
        const idx     = rowsArr.findIndex(r => parseInt($(r).data('booking-id')) === parseInt(id_b));
        if (idx <= 0) return;
        const id_a = $(rowsArr[idx - 1]).data('booking-id');
        reorderGroup(gid, id_a, id_b);
    });

    // -- Move service DOWN (swap with next in group) ---------------------------
    $(document).on('click', '.sbs-move-service-down', function() {
        const gid   = $(this).data('gid');
        const id_a  = $(this).data('id'); // booking to move down
        const $rows = $('.sbs-group-' + gid + '[data-booking-id]');
        const rowsArr = $rows.toArray();
        const idx   = rowsArr.findIndex(r => parseInt($(r).data('booking-id')) === parseInt(id_a));
        if (idx < 0 || idx >= rowsArr.length - 1) return;
        const id_b  = $(rowsArr[idx + 1]).data('booking-id');
        reorderGroup(gid, id_a, id_b);
    });

    function reorderGroup(gid, id_a, id_b) {
        const btn = $('.sbs-move-service-up[data-gid="'+gid+'"], .sbs-move-service-down[data-gid="'+gid+'"]');
        btn.prop('disabled', true);

        $.post(ajaxurl, {
            action: 'yatoon_reorder_booking_group',
            nonce:         yatoonBookingsData.adminNonce,
            booking_id_a:  id_a,
            booking_id_b:  id_b
        }, function(resp) {
            if (resp.success) {
                // Reload the page to reflect new order + new times
                location.reload();
            } else {
                alert('Reorder failed: ' + (resp.data && resp.data.message ? resp.data.message : 'Unknown error'));
                btn.prop('disabled', false);
            }
        }).fail(function() {
            alert('Network error - could not reorder services.');
            btn.prop('disabled', false);
        });
    }

    $(document).on('change', '.sbs-booking-status-select', function(e) {
        e.stopPropagation();
        const $sel = $(this);
        const previous = $sel.data('previous') || $sel.find('option[selected]').val() || '';
        $sel.prop('disabled', true);
        $.post(ajaxurl, {
            action: 'yatoon_update_booking_status',
            nonce: yatoonBookingsData.adminNonce,
            booking_id: $sel.data('id'),
            status: $sel.val()
        }, function(resp) {
            if (resp.success) {
                location.reload();
            } else {
                alert('Failed: ' + (resp.data || 'Could not update status'));
                if (previous) $sel.val(previous);
                $sel.prop('disabled', false);
            }
        }).fail(function() {
            alert('Network error while updating booking status.');
            if (previous) $sel.val(previous);
            $sel.prop('disabled', false);
        });
    }).on('focus', '.sbs-booking-status-select', function() {
        $(this).data('previous', $(this).val());
    });

    $(document).on('change', '.sbs-payment-status-select', function(e) {
        e.stopPropagation();
        const $sel = $(this);
        const previous = $sel.data('previous') || $sel.find('option[selected]').val() || '';
        const nextStatus = $sel.val();
        const currentNote = $sel.data('note') || '';

        let html = '<div id="sbs-payment-note-modal" style="position:fixed;inset:0;background:rgba(0,0,0,.5);z-index:99999;display:flex;align-items:center;justify-content:center;padding:20px;">';
        html += '<div style="background:#fff;border-radius:10px;max-width:420px;width:100%;box-shadow:0 12px 30px rgba(0,0,0,.25);overflow:hidden;">';
        html += '<div style="padding:20px 22px;border-bottom:1px solid #e5e7eb;"><h3 style="margin:0;font-size:20px;">Update Payment Status</h3></div>';
        html += '<div style="padding:18px 22px;">';
        html += '<p style="margin:0 0 12px;color:#4b5563;font-size:14px;">Optional note for booking #' + $sel.data('id') + ':</p>';
        html += '<textarea id="sbs-payment-note-input" style="width:100%;min-height:100px;border:1px solid #d1d5db;border-radius:8px;padding:10px;font-size:14px;box-sizing:border-box;">' + currentNote + '</textarea>';
        html += '</div>';
        html += '<div style="padding:16px 22px;text-align:right;border-top:1px solid #e5e7eb;display:flex;gap:10px;justify-content:flex-end;">';
        html += '<button type="button" id="sbs-payment-note-cancel" class="button">Cancel</button>';
        html += '<button type="button" id="sbs-payment-note-save" class="button button-primary">Save</button>';
        html += '</div></div></div>';

        const modal = $(html);
        $('body').append(modal);

        const closeModal = function() {
            modal.remove();
        };

        modal.on('click', function(ev) {
            if ($(ev.target).is(modal)) {
                if (previous) $sel.val(previous);
                closeModal();
            }
        });

        modal.find('#sbs-payment-note-cancel').on('click', function() {
            if (previous) $sel.val(previous);
            closeModal();
        });

        modal.find('#sbs-payment-note-save').on('click', function() {
            const note = modal.find('#sbs-payment-note-input').val();
            closeModal();
            $sel.prop('disabled', true);
            $.post(ajaxurl, {
                action: 'yatoon_update_payment_status',
                nonce: yatoonBookingsData.adminNonce,
                booking_id: $sel.data('id'),
                payment_status: nextStatus,
                payment_note: note
            }, function(resp) {
                if (resp.success) {
                    location.reload();
                } else {
                    alert('Failed: ' + (resp.data || 'Could not update payment status'));
                    if (previous) $sel.val(previous);
                    $sel.prop('disabled', false);
                }
            }).fail(function() {
                alert('Network error while updating payment status.');
                if (previous) $sel.val(previous);
                $sel.prop('disabled', false);
            });
        });
    }).on('focus', '.sbs-payment-status-select', function() {
        $(this).data('previous', $(this).val());
    });

    // -- Bulk delete ----------------------------------------------------------
    $('#sbs-delete-selected-bookings').on('click', function() {
        const selected = [];
        $('.sbs-booking-checkbox:checked').each(function() { selected.push($(this).val()); });
        if (!selected.length) return;
        if (!confirm('Delete ' + selected.length + ' booking(s)? This cannot be undone.')) return;
        const btn = $(this).prop('disabled', true).text('Deleting...');
        $.post(ajaxurl, {
            action:      'yatoon_delete_bookings',
            nonce:       yatoonBookingsData.deleteNonce,
            booking_ids: selected
        }, function(resp) {
            if (resp.success) {
                selected.forEach(id => {
                    $('[data-booking-id="'+id+'"]').fadeOut(300, function(){ $(this).remove(); });
                });
                btn.text('Delete Selected').prop('disabled', true);
                $('#sbs-select-all-bookings').prop('checked', false);
                if (!$('.sbs-booking-checkbox').length) location.reload();
            } else {
                alert('Failed: ' + (resp.data || 'Unknown error'));
                btn.text('Delete Selected').prop('disabled', false);
            }
        });
    });

    // -- Export CSV ------------------------------------------------------------
    $('#sbs-export-bookings').on('click', function() {
        window.location.href = ajaxurl + '?action=yatoon_export_bookings&nonce=' + encodeURIComponent(yatoonBookingsData.exportNonce);
    });

    // -- Sync from Square ---------------------------------------------------------
    $('#sbs-sync-from-square').on('click', function(){
        if (!confirm('Sync bookings from Square?\n\nThis will update existing statuses, insert missing Square bookings, and mark removed bookings as cancelled.\n\nContinue?')) return;
        const btn = $(this).prop('disabled', true).text('Syncing...');
        $('#sbs-sync-status').text('');
        $.post(ajaxurl, {
            action: 'yatoon_sync_bookings_from_square',
            nonce: yatoonBookingsData.adminNonce
        }, function(resp) {
            btn.prop('disabled', false).text('Sync from Square');
            const $status = $('#sbs-sync-status');
            if (resp.success) {
                const d = resp.data;
                $('<span>').css('color', '#276749').text('OK ' + (d && d.message ? d.message : 'Sync complete')).appendTo($status.empty());
                setTimeout(function(){ location.reload(); }, 2000);
            } else {
                $('<span>').css('color', '#c53030').text('Error: ' + (resp.data && resp.data.message ? resp.data.message : 'Sync failed')).appendTo($status.empty());
            }
        }).fail(function(){
            btn.prop('disabled', false).text('Sync from Square');
            $('#sbs-sync-status').html('<span style="color:#c53030;">Error: Request failed</span>');
        });
    });

    // One responsive detail panel for Today and the booking list.
    const detailText = function(text) {
        return window.wp && wp.i18n ? wp.i18n.__(text, 'yatoon-booking-system') : text;
    };
    // Same function under the name the translation scanner recognises.
    const __ = detailText;
    $('#sbs-bookings-table tbody tr[data-booking-id]').each(function() {
        $(this).children('td').each(function() {
            if (this.colSpan > 1) return;
            const heading = $('#sbs-bookings-table thead tr').first().children().eq(this.cellIndex).text().trim();
            $(this).attr('data-label', heading);
        });
    });
    $(document).on('click', '#sbs-bookings-table tr[data-booking-id], #yatoon-dashboard-wrap tr[data-booking-id]', function(e) {
        if ($(e.target).closest('a,button,input,select,textarea,label,summary').length) return;
        $(this).find('.sbs-view-booking').first().trigger('click');
    });
    $(document).on('click', '.sbs-view-booking', function(e) {
        e.stopPropagation();
        const trigger = $(this);
        const returnFocus = trigger.closest('.yc-card').length ? trigger.closest('.yc-card') : trigger;
        if (document.getElementById('sbs-booking-view-modal')) return;
        const d = trigger.data();
        const status = String(d.status || '').toLowerCase();
        const active = ['pending','confirmed','arrived','in_progress','accepted'].includes(status);
        const settings = window.yatoonBookingsData || {};
        const canManage = !!settings.canManageBookings && !d.displayGroup;
        const dialog = $('<dialog id="sbs-booking-view-modal" class="yatoon-admin-detail" aria-labelledby="yd-detail-title">');
        const header = $('<header class="yd-detail-header">').appendTo(dialog);
        $('<div>').append($('<small>').text(__('Booking') + ' #' + d.id), $('<h2 id="yd-detail-title">').text(d.customer || __('Guest'))).appendTo(header);
        $('<button type="button" class="button yd-detail-close" autofocus>').text(__('Close')).appendTo(header).on('click', () => dialog[0].close());
        const content = $('<div class="yd-detail-content">').appendTo(dialog);
        const feedback = $('<p class="yd-detail-feedback" role="status" aria-live="polite">').appendTo(content);
        const list = $('<dl class="yd-detail-facts">').appendTo(content);
        const facts = [ [__('Service'),d.service], [__('Staff'),d.staff], [__('Date'),d.date], [__('Time'),d.time], [__('Status'),status.replace(/_/g,' ')], [__('Payment'),String(d.payment || '').replace(/_/g,' ')], [__('Total'),d.total], [__('Email'),d.email], [__('Phone'),d.phone], [__('Appointment notes'),d.notes], [__('Payment note'),d.note], [__('Booked on'),d.bookedAt] ];
        facts.forEach(function(row) {
            if (row[1] == null || row[1] === '') return;
            const pair = $('<div>').appendTo(list);
            $('<dt>').text(detailText(row[0])).appendTo(pair);
            $('<dd>').text(row[1]).appendTo(pair);
        });
        if (canManage) {
            const emailSection = $('<details class="yd-detail-section">').appendTo(content);
            $('<summary>').text(__('Correct email / resend review invitation')).appendTo(emailSection);
            $('<p class="description">').text(__('This changes the email for this appointment, including its split service rows.')).appendTo(emailSection);
            $('<label for="yd-booking-email">').text(__('Booking email')).appendTo(emailSection);
            const bookingEmail = $('<input type="email" id="yd-booking-email" autocomplete="email" required>').val(d.email || '').appendTo(emailSection);
            const emailActions = $('<div class="yd-detail-email-actions">').css({display:'flex',gap:'8px',flexWrap:'wrap',marginTop:'10px'}).appendTo(emailSection);
            const saveEmail = $('<button type="button" class="button">').text(__('Save email')).appendTo(emailActions);
            const saveAndSend = $('<button type="button" class="button button-primary">').text(__('Save & resend review invitation')).appendTo(emailActions);
            function saveBookingEmail(sendReview) {
                if (!bookingEmail[0].reportValidity()) return;
                request('yatoon_update_booking_email_and_resend_review', {
                    email: bookingEmail.val(),
                    send_review: sendReview ? 1 : 0
                }, emailActions.find('button'), function(response) {
                    emailActions.find('button').prop('disabled', false);
                    feedback.removeClass('is-error').text(response.data && response.data.message ? response.data.message : __('Saved'));
                    list.find('dd').filter(function() { return $(this).text() === d.email; }).first().text(bookingEmail.val());
                    d.email = bookingEmail.val();
                });
            }
            saveEmail.on('click',function() { saveBookingEmail(false); });
            saveAndSend.on('click',function() { saveBookingEmail(true); });
        }
        const safeUrl = function(raw) {
            try { const url = new URL(raw, window.location.href); return ['https:','http:'].includes(url.protocol) ? url.href : ''; } catch(error) { return ''; }
        };
        const clientUrl = safeUrl(d.clientUrl || '');
        if (d.clientUrl && clientUrl && settings.canViewClients) $('<a class="button">').attr('href',clientUrl).text(__('Open customer')).appendTo(content);
        const designUrl = safeUrl(d.designUrl || '');
        if (d.designUrl && designUrl) $('<a class="yd-detail-image" target="_blank" rel="noopener noreferrer">').attr('href',designUrl).append($('<img alt="">').attr('src',designUrl), $('<span>').text(__('Design reference'))).appendTo(content);
        const errors = response => response && typeof response.data === 'string' ? response.data : response && response.data && response.data.message ? response.data.message : __('Could not save. Please try again.');
        function request(action, data, controls, success) {
            controls.prop('disabled',true);
            feedback.removeClass('is-error').text(__('Saving…'));
            return $.post(ajaxurl, Object.assign({action, nonce:settings.adminNonce, booking_id:d.id},data)).done(function(response) {
                if (response.success) { feedback.text(__('Saved')); success(response); }
                else { controls.prop('disabled',false); feedback.addClass('is-error').text(errors(response)); }
            }).fail(function() { controls.prop('disabled',false); feedback.addClass('is-error').text(__('Network error. Please try again.')); });
        }
        const footer = $('<footer class="yd-detail-footer">').appendTo(dialog);
        const steps = {pending:['confirmed',__('Confirm appointment')],confirmed:['arrived',__('Check in')],arrived:['in_progress',__('Start service')],in_progress:['completed',__('Complete service')]};
        if (canManage && settings.platform === 'local' && steps[status]) {
            const next = steps[status];
            $('<button type="button" class="button button-primary yd-detail-primary">').text(detailText(next[1])).appendTo(footer).on('click',function() {
                request('yatoon_update_booking_status',{status:next[0],expected_status:status},dialog.find('button,select,input,textarea'),() => location.reload());
            });
        }
        if (settings.platform !== 'local' && active) $('<p class="description">').text(__('Change connected appointments in the source calendar, then sync.')).appendTo(content);
        if (canManage && active && settings.platform === 'local' && !d.group && d.staffId) {
            const reschedule = $('<details class="yd-detail-section">').appendTo(content);
            $('<summary>').text(__('Reschedule')).appendTo(reschedule);
            const dateId='yd-reschedule-date'; const timeId='yd-reschedule-time';
            $('<label>').attr('for',dateId).text(__('Date')).appendTo(reschedule);
            const date = $('<input type="date">').attr('id',dateId).val(d.dateIso).appendTo(reschedule);
            const load = $('<button type="button" class="button">').text(__('Find available times')).appendTo(reschedule);
            $('<label>').attr('for',timeId).text(__('Time')).appendTo(reschedule);
            const slots = $('<select disabled>').attr('id',timeId).appendTo(reschedule);
            const notify=$('<label>').appendTo(reschedule);
            const email=$('<input type="checkbox">').prop('checked',true).appendTo(notify);
            notify.append(document.createTextNode(__('Email the customer')));
            const move = $('<button type="button" class="button" disabled>').text(__('Save new time')).appendTo(reschedule);
            let slotRequest = null;
            function resetSlots() { if (slotRequest) slotRequest.abort(); slots.empty().prop('disabled',true); move.prop('disabled',true); load.prop('disabled',false); }
            date.on('change',resetSlots);
            load.on('click',function() {
                if (!date[0].reportValidity() || !date.val()) return;
                resetSlots(); load.prop('disabled',true); feedback.removeClass('is-error').text(__('Checking availability…'));
                const selectedDate=date.val();
                slotRequest=$.post(ajaxurl,{action:'yatoon_get_admin_reschedule_slots',nonce:settings.adminNonce,booking_id:d.id,staff_id:d.staffId,date:selectedDate}).done(function(response) {
                    if (date.val() !== selectedDate || !dialog[0].open) return;
                    if (!response.success) { feedback.addClass('is-error').text(errors(response)); return; }
                    (response.data.slots || []).forEach(slot => slots.append($('<option>').val(slot.datetime).text(slot.display)));
                    slots.prop('disabled', !slots.children().length); move.prop('disabled', !slots.children().length);
                    feedback.text(slots.children().length ? '' : __('No available times on this date. Choose another date.'));
                }).fail(function(xhr, reason) { if (reason !== 'abort') feedback.addClass('is-error').text(__('Could not load available times. Try again.')); }).always(function() { load.prop('disabled',false); });
            });
            move.on('click',function() { request('yatoon_admin_reschedule_booking',{staff_id:d.staffId,start_at:slots.val(),notify_method:email.prop('checked')?'email':'none'},reschedule.find('button,input,select'),() => location.reload()); });
            dialog.on('close',function() { if (slotRequest) slotRequest.abort(); });
        }
        if (settings.canManagePayments && !d.displayGroup) {
            const payments=$('<details class="yd-detail-section">').appendTo(content);
            $('<summary>').text(__('Payment & note')).appendTo(payments);
            $('<label for="yd-payment-status">').text(__('Payment status')).appendTo(payments);
            const select=$('<select id="yd-payment-status">').appendTo(payments);
            const labels={unpaid:__('Unpaid'),paid:__('Paid'),paid_square_pos:__('Paid in Square POS'),deposit_paid:__('Deposit paid'),partially_refunded:__('Partially refunded'),refunded:__('Refunded'),waived:__('Waived'),no_show_fee_charged:__('No-show fee charged'),no_show_fee_waived:__('No-show fee waived')};
            Object.entries(labels).forEach(([key,label]) => select.append($('<option>').val(key).text(detailText(label))));
            // Preserve provider-owned states (e.g. gift cards) until an explicit manual choice.
            if (!Object.prototype.hasOwnProperty.call(labels,d.payment)) select.append($('<option>').val(d.payment).text(String(d.payment || '').replace(/_/g,' ')));
            select.val(d.payment || 'unpaid');
            $('<label for="yd-payment-note">').text(__('Payment note')).appendTo(payments);
            const note=$('<textarea id="yd-payment-note" rows="3">').val(d.note || '').appendTo(payments);
            $('<button type="button" class="button">').text(__('Save payment')).appendTo(payments).on('click',function() {
                if (select.val() === 'paid_gift_card') { feedback.text(__('Gift card payment is managed by its transaction.')); return; }
                request('yatoon_update_payment_status',{payment_status:select.val(),payment_note:note.val()},payments.find('button,select,textarea'),() => location.reload());
            });
            if (active && ['unpaid','deposit_paid'].includes(d.payment)) $('<button type="button" class="button yatoon-send-payment-request">').attr('data-id',d.id).text(__('Send payment request')).appendTo(payments);
        }
        if (canManage) {
            const more=$('<details class="yd-detail-more">').appendTo(footer);
            $('<summary>').text(__('More actions')).appendTo(more);
            function forwardAction(css,label) {
                $('<button type="button" class="button">').text(detailText(label)).appendTo(more).on('click',function() {
                    dialog[0].close();
                    const proxy=$('<button type="button">').addClass(css).attr('data-id',d.id).hide().appendTo('body');
                    proxy.trigger('click'); proxy.remove();
                });
            }
            if (active) forwardAction('sbs-cancel-booking','Cancel appointment');
            forwardAction('sbs-delete-booking','Delete from local database');
        }
        // Calendar groups share one detail entry. Component actions are optional.
        const calendarSource = trigger.closest('.yc-card').find('.yc-detail-source .yc-controls').first();
        if (calendarSource.length) {
            const serviceActions = $('<details class="yd-detail-section">').appendTo(content);
            $('<summary>').text(detailText(d.displayGroup ? 'Manage services' : 'Appointment actions')).appendTo(serviceActions);
            const controls = calendarSource.clone().addClass('yc-detail-controls is-grouped').appendTo(serviceActions);
            controls.find('.yc-grouped-booking-note,.yc-reschedule-toggle,.yc-reschedule-panel').remove();
            if (!d.displayGroup) controls.find('.yc-payment-select').remove();
            controls.toggleClass('is-no-show', status === 'no_show');
            if (!settings.canManageBookings) controls.find('.yc-status-select').remove();
            if (!settings.canManagePayments) controls.find('.yc-payment-select,.yc-no-show-tools').remove();
            controls.find('.yc-component-actions').each(function() {
                const component = $(this);
                const statusSelect = component.find('.yc-status-select');
                const componentId = statusSelect.data('booking-id') || component.find('.yc-payment-select').data('booking-id');
                component.toggleClass('is-no-show', statusSelect.val() === 'no_show');
                if (!settings.canManageBookings || !componentId) return;
                const actions = $('<details class="yd-detail-more">').appendTo(component);
                $('<summary>').text(__('More actions')).appendTo(actions);
                const addAction = function(css, label) {
                    $('<button type="button" class="button">').text(detailText(label)).appendTo(actions).on('click', function() {
                        dialog[0].close();
                        const proxy = $('<button type="button">').addClass(css).attr('data-id', componentId).hide().appendTo('body');
                        proxy.trigger('click');
                        proxy.remove();
                    });
                };
                if (['pending','confirmed','arrived','in_progress','accepted'].includes(String(statusSelect.val() || '').toLowerCase())) addAction('sbs-cancel-booking', 'Cancel service');
                addAction('sbs-delete-booking', 'Delete service record');
            });
        }
        const previousOverflow=document.body.style.overflow;
        dialog.appendTo('body');
        document.body.style.overflow='hidden';
        dialog.on('close',function() { document.body.style.overflow=previousOverflow; dialog.remove(); returnFocus.trigger('focus'); });
        dialog.on('click',function(event) { if (event.target === dialog[0]) { const rect=dialog[0].getBoundingClientRect(); if(event.clientX < rect.left || event.clientX > rect.right || event.clientY < rect.top || event.clientY > rect.bottom) dialog[0].close(); } });
        dialog[0].showModal();
    });

    // -- Delete booking (permanent local DB removal) ------------------------------
    $(document).on('click', '.sbs-delete-booking', function(e) {
        e.stopPropagation();
        const id = $(this).data('id');
        if (!confirm('Permanently DELETE booking #' + id + ' from local database?\nThis does NOT cancel it in Square - use Cancel first if still active in Square.')) return;
        const btn = $(this).prop('disabled', true).text('...');
        $.post(ajaxurl, {
            action: 'yatoon_delete_single_booking',
            nonce:  yatoonBookingsData.deleteNonce,
            id:     id
        }, function(resp) {
            if (resp.success) {
                // Fade out the booking row(s) immediately, then reload for a clean state
                const $rows = $('[data-booking-id="' + id + '"], .sbs-group-row[data-gid]').filter(function() {
                    return $(this).find('[data-id="' + id + '"]').length > 0;
                });
                const $direct = $('tr[data-booking-id="' + id + '"]');
                const $target = $direct.length ? $direct : $('tr').filter(function(){ return $(this).find('.sbs-delete-booking[data-id="'+id+'"]').length; });
                if ($target.length) {
                    $target.fadeOut(250, function(){ location.reload(); });
                } else {
                    location.reload();
                }
            } else {
                alert('Failed: ' + (resp.data && resp.data.message ? resp.data.message : 'Error'));
                btn.prop('disabled', false).text('Delete');
            }
        });
    });

    // -- Cancel booking --------------------------------------------------------
    $(document).on('click', '.sbs-cancel-booking', function(e) {
        e.stopPropagation();
        const id  = $(this).data('id');
        const btn = $(this);
        const smsEnabled = !!(window.sbsAdmin && sbsAdmin.sms_enabled);
        const html = '<div id="yn-cm" style="position:fixed;inset:0;background:rgba(0,0,0,.5);z-index:99999;display:flex;align-items:center;justify-content:center;">' +
            '<div style="background:#fff;border-radius:8px;padding:28px 32px;max-width:360px;width:90%;box-shadow:0 8px 24px rgba(0,0,0,.25);">' +
            '<h3 style="margin:0 0 10px;">Cancel Booking #' + id + '</h3>' +
            '<p style="margin:0 0 14px;color:#555;font-size:14px;">This will cancel the appointment and update its status.</p>' +
            '<div style="margin-bottom:18px;">' +
            '<div style="font-size:13px;font-weight:600;color:#374151;margin-bottom:8px;">Notify the customer?</div>' +
            '<label style="display:flex;align-items:center;gap:8px;font-size:14px;margin-bottom:6px;cursor:pointer;">' +
            '<input type="radio" name="yn-notify-method" value="none" style="width:16px;height:16px;"> Don&rsquo;t notify' +
            '</label>' +
            '<label style="display:flex;align-items:center;gap:8px;font-size:14px;margin-bottom:6px;cursor:pointer;">' +
            '<input type="radio" name="yn-notify-method" value="email" checked style="width:16px;height:16px;"> Email' +
            '</label>' +
            (smsEnabled ? (
            '<label style="display:flex;align-items:center;gap:8px;font-size:14px;margin-bottom:6px;cursor:pointer;">' +
            '<input type="radio" name="yn-notify-method" value="sms" style="width:16px;height:16px;"> Text message' +
            '</label>' +
            '<label style="display:flex;align-items:center;gap:8px;font-size:14px;margin-bottom:6px;cursor:pointer;">' +
            '<input type="radio" name="yn-notify-method" value="both" style="width:16px;height:16px;"> Email &amp; Text' +
            '</label>'
            ) : '') +
            '</div>' +
            '<div style="display:flex;gap:10px;justify-content:flex-end;">' +
            '<button id="yn-cm-no" class="button" style="padding:6px 16px;">Keep</button>' +
            '<button id="yn-cm-yes" class="button button-primary" style="background:#e53e3e;border-color:#c53030;padding:6px 16px;">Yes, Cancel</button>' +
            '</div></div></div>';
        const modal = $(html);
        $('body').append(modal);
        modal.find('#yn-cm-no').on('click', function(){ modal.remove(); });
        modal.on('click', function(ev){ if($(ev.target).is(modal)) modal.remove(); });
        modal.find('#yn-cm-yes').on('click', function(){
            const notifyMethod = modal.find('input[name="yn-notify-method"]:checked').val() || 'none';
            modal.remove();
            btn.prop('disabled', true).text('...');
            $.post(ajaxurl, {
                action:          'yatoon_cancel_booking',
                nonce:           yatoonBookingsData.cancelNonce,
                id:              id,
                notify_method:   notifyMethod
            }, function(resp) {
                if (resp.success) {
                    const $target = $('tr').filter(function(){ return $(this).find('.sbs-cancel-booking[data-id="'+id+'"]').length; });
                    if ($target.length) {
                        $target.css('opacity', 0.4);
                    }
                    location.reload();
                } else {
                    alert('Failed: ' + (resp.data && resp.data.message ? resp.data.message : 'Error'));
                    btn.prop('disabled', false).text('Cancel');
                }
            });
        });
    });
});

jQuery(function($){
    const yatoonOpsNonce = yatoonBookingsData.adminNonce;
    $(document).on('click', '.yatoon-send-payment-request', function(e){
        e.stopPropagation();
        const $btn = $(this).prop('disabled', true).text('Sending...');
        $.post(ajaxurl, {
            action: 'yatoon_send_payment_request',
            nonce: yatoonOpsNonce,
            booking_id: $btn.data('id')
        }, function(resp){
            $btn.text(resp.success ? 'Request Sent' : 'Failed');
            if (!resp.success) {
                alert(resp.data && resp.data.message ? resp.data.message : 'Could not send payment request.');
                $btn.prop('disabled', false).text('Payment Request');
            }
        }).fail(function(){
            alert('Network error.');
            $btn.prop('disabled', false).text('Payment Request');
        });
    });
    // -- Square add-ons: record what the client chose on Square's booking page --
    $(document).on('change', '.yat-sq-confirm input[data-single-list]', function () {
        if (!this.checked) { return; }
        const list = $(this).data('single-list');
        $(this).closest('.yat-sq-confirm').find('input[data-single-list]').not(this).filter(function () { return $(this).data('single-list') === list; }).prop('checked', false);
    });
    $(document).on('click', '.yat-sq-confirm-save', function (e) {
        e.preventDefault();
        const $box = $(this).closest('.yat-sq-confirm'), $btn = $(this), $status = $box.find('.yat-sq-confirm-status');
        const ids = $box.find('input[type=checkbox]:checked').map(function () { return this.value; }).get();
        $btn.prop('disabled', true); $status.text('Saving…');
        $.post(ajaxurl, { action: 'yatoon_confirm_square_addons', nonce: $box.data('nonce'), booking_id: $box.data('booking'), modifier_ids: ids }).done(function (resp) {
            if (resp && resp.success) { $status.text(resp.data.message || 'Saved.'); setTimeout(function () { window.location.reload(); }, 700); }
            else { $status.text(resp && resp.data && resp.data.message ? resp.data.message : 'Could not save.'); $btn.prop('disabled', false); }
        }).fail(function () { $status.text('Network error.'); $btn.prop('disabled', false); });
    });
});

/* Bookings: correct the price of a Square appointment (Square sends no sale amount). */
jQuery(function ($) {
    $(document).on('click', '.yatoon-edit-price', function (e) {
        e.preventDefault(); e.stopPropagation();
        var $btn = $(this);
        var value = window.prompt($btn.data('prompt'), $btn.data('price'));
        if (value === null) return;
        $btn.prop('disabled', true);
        $.post(ajaxurl, { action: 'yatoon_admin_set_booking_price', nonce: yatoonBookingsData.adminNonce, booking_id: $btn.data('id'), price: String(value).trim() }, function (resp) {
            if (resp && resp.success) { window.location.reload(); return; }
            window.alert(resp && resp.data ? (resp.data.message || resp.data) : 'Could not save.');
            $btn.prop('disabled', false);
        }).fail(function () { window.alert('Network error.'); $btn.prop('disabled', false); });
    });
});
