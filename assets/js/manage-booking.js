/* Yatoon: scoped i18n wrapper -- keeps __() out of the global namespace. */
(function () {
/**
 * Yatoon i18n bridge.
 *
 * Every user-facing literal in this file is wrapped in __(). This resolves it
 * against the WordPress JS translation catalog registered for this handle via
 * wp_set_script_translations(), so a locale's .json file translates the
 * interactive booking flow -- not just the PHP-rendered chrome around it.
 *
 * The fallback matters: if wp-i18n is unavailable for any reason (an
 * aggressive JS optimizer, a very old core, a hand-rolled enqueue) __() must
 * still return the original English rather than throwing and taking the whole
 * booking form down with it. A missing translation is a cosmetic problem; a
 * dead booking form is a lost sale.
 */
var __ = (function () {
    var d = 'yatoon-booking-system';
    if (typeof window !== 'undefined' && window.wp && window.wp.i18n && typeof window.wp.i18n.__ === 'function') {
        return function (s) { return window.wp.i18n.__(s, d); };
    }
    return function (s) { return s; };
})();

/**
 * Yatoon Manage Booking - Customer self-service JS
 * Handles cancel and reschedule interactions on the [yatoon_manage_booking] page.
 */
(function ($) {
    'use strict';

    var cfg     = window.yatoonManage || {};
    var ajaxurl = cfg.ajaxurl || '';
    var nonce   = cfg.nonce   || '';
    var token   = cfg.token   || '';
    var i18n    = cfg.i18n    || {};

    var $actions         = $('#yatoon-manage-actions');
    var $reschedulePanel = $('#yatoon-reschedule-panel');
    var $changePanel     = $('#yatoon-change-services-panel');
    var $changeList      = $('#yatoon-change-services-list');
    var $changeStatus    = $('#yatoon-change-services-status');
    var $retryStaff      = $('#yatoon-retry-service-staff-btn');
    var $reloadChange    = $('#yatoon-reload-appointment-btn');
    var $manageMSG       = $('#yatoon-manage-msg');
    var $slotsMSG        = $('#yatoon-slots-msg');
    var $slotsWrap       = $('#yatoon-slots-wrap');
    var $slotsList       = $('#yatoon-slots-list');
    var $confirmRow      = $('#yatoon-reschedule-confirm-row');

    var selectedSlot = null;
    var overlayInjected = false;
    var manageServices = [];
    var currentManageItems = [];
    var savedManageItems = [];
    var manageStaffRequestId = 0;
    var lastFocusedElement = null;

    function ensureOverlay() {
        if (overlayInjected) return;

        $('body').append(
            '<div id="yatoon-manage-overlay" role="dialog" aria-modal="true" aria-labelledby="yatoon-manage-overlay-title" style="display:none;position:fixed;inset:0;background:rgba(17,24,39,.55);z-index:99999;padding:20px;box-sizing:border-box;align-items:center;justify-content:center;">' +
                '<div tabindex="-1" class="yatoon-manage-dialog" style="width:100%;max-width:420px;background:#fff;border-radius:18px;box-shadow:0 25px 80px rgba(0,0,0,.25);overflow:hidden;">' +
                    '<div style="padding:22px 22px 18px;">' +
                        '<h3 id="yatoon-manage-overlay-title" style="margin:0 0 10px;font-size:20px;line-height:1.2;color:#111827;"></h3>' +
                        '<div id="yatoon-manage-overlay-body" style="font-size:15px;line-height:1.6;color:#4b5563;"></div>' +
                    '</div>' +
                    '<div id="yatoon-manage-overlay-actions" style="display:flex;gap:10px;justify-content:flex-end;padding:0 22px 22px;"></div>' +
                '</div>' +
            '</div>'
        );

        $(document).on('click', '#yatoon-manage-overlay', function (e) {
            if (e.target === this) {
                hideOverlay();
            }
        });

        $(document).on('keydown', '#yatoon-manage-overlay', function (e) {
            if (e.key === 'Escape') {
                e.preventDefault();
                hideOverlay();
                return;
            }
            if (e.key !== 'Tab') return;
            var $focusable = $(this).find('button:not(:disabled),a[href],input:not(:disabled),select:not(:disabled),textarea:not(:disabled),[tabindex]:not([tabindex="-1"])').filter(':visible');
            if (!$focusable.length) return;
            var first = $focusable[0];
            var last = $focusable[$focusable.length - 1];
            if (e.shiftKey && document.activeElement === first) { e.preventDefault(); last.focus(); }
            else if (!e.shiftKey && document.activeElement === last) { e.preventDefault(); first.focus(); }
        });

        overlayInjected = true;
    }

    function hideOverlay() {
        $('#yatoon-manage-overlay').hide();
        $('#yatoon-manage-overlay-actions').empty();
        if (lastFocusedElement && document.contains(lastFocusedElement)) lastFocusedElement.focus();
    }

    function showDialog(opts) {
        ensureOverlay();

        var options = opts || {};
        var $overlay = $('#yatoon-manage-overlay');
        var $title = $('#yatoon-manage-overlay-title');
        var $body = $('#yatoon-manage-overlay-body');
        var $actions = $('#yatoon-manage-overlay-actions');
        var buttons = options.buttons || [];

        $title.text(options.title || '');
        lastFocusedElement = document.activeElement;
        $body.text(options.body || '');
        $actions.empty();

        $.each(buttons, function (_, button) {
            var $btn = $('<button type="button">')
                .text(button.label || 'OK')
                .attr('style', button.style || 'padding:11px 16px;border-radius:10px;border:none;background:#ec4899;color:#fff;font-weight:600;cursor:pointer;')
                .on('click', function () {
                    hideOverlay();
                    if (typeof button.onClick === 'function') {
                        button.onClick();
                    }
                });
            $actions.append($btn);
        });

        $overlay.css('display', 'flex');
        window.setTimeout(function () { $actions.find('button').first().trigger('focus'); }, 0);
    }

    function showInfo(title, body) {
        showDialog({
            title: title,
            body: body,
            buttons: [
                {
                    label: i18n.ok || 'OK'
                }
            ]
        });
    }

    function showAfterCancelActions() {
        $('#yatoon-after-cancel-actions').remove();
        var bookUrl = cfg.bookUrl || '/';
        var $wrap = $('<div id="yatoon-after-cancel-actions" class="yatoon-after-cancel-actions">');
        $('<a class="yatoon-btn yatoon-btn-primary">')
            .attr('href', bookUrl)
            .text(__('Book another appointment'))
            .appendTo($wrap);
        $('<button type="button" class="yatoon-btn yatoon-btn-ghost">')
            .text(__('View updated status'))
            .on('click', function () {
                reloadFresh();
            })
            .appendTo($wrap);
        $manageMSG.after($wrap);
    }

    function confirmAction(title, body, onConfirm) {
        showDialog({
            title: title,
            body: body,
            buttons: [
                {
                    label: i18n.cancel || __('Keep Appointment'),
                    style: 'padding:11px 16px;border-radius:10px;border:1px solid #d1d5db;background:#fff;color:#374151;font-weight:600;cursor:pointer;'
                },
                {
                    label: i18n.confirm || __('Confirm'),
                    style: 'padding:11px 16px;border-radius:10px;border:none;background:#ec4899;color:#fff;font-weight:600;cursor:pointer;',
                    onClick: onConfirm
                }
            ]
        });
    }

    // Every management lookup/mutation gets strict JSON and bounded waiting.
    function request(data, callback) {
        return $.ajax({ url: ajaxurl, type: 'POST', dataType: 'json', timeout: 30000, data: data })
            .done(function (resp) {
                if (!resp || typeof resp.success !== 'boolean' || !resp.data || typeof resp.data !== 'object') {
                    resp = { success: false, data: { message: __('Could not confirm the result. Refresh the appointment before trying again.') } };
                }
                callback(resp);
            });
    }

    // ── Cancel ────────────────────────────────────────────────────────────────
    $('#yatoon-cancel-btn').on('click', function () {
        var $btn = $(this);
        var originalText = $btn.text();
        var $choices = $('.yatoon-cancel-item');
        var selectedIds = [];

        $choices.filter(':checked').each(function () {
            selectedIds.push($(this).val());
        });

        if ($choices.length && !selectedIds.length) {
            showInfo(
                i18n.cancel_title || __('Cancel appointment?'),
                __('Please select at least one service to cancel.')
            );
            return;
        }

        var totalChoices = $choices.length;
        var isPartialCancel = totalChoices && selectedIds.length < totalChoices;
        var confirmBody = i18n.cancel_confirm || __('Are you sure you want to cancel this appointment? This cannot be undone.');

        if (totalChoices) {
            confirmBody = isPartialCancel
                ? 'Cancel the selected ' + selectedIds.length + ' item(s)? The remaining item(s) will stay booked.'
                : __('Cancel all selected appointment items? This cannot be undone.');
        }

        confirmAction(
            i18n.cancel_title || __('Cancel appointment?'),
            confirmBody,
            function () {
                if ($btn.prop('disabled')) return;
                $btn.prop('disabled', true).attr('aria-busy', 'true').text(__('Cancelling...'));
                $('#yatoon-cancel-status-check').remove();

                function checkStatus(message) {
                    showMsg($manageMSG, message, 'error');
                    $('<button type="button" id="yatoon-cancel-status-check" class="yatoon-btn yatoon-btn-ghost">')
                        .text(__('Check appointment status'))
                        .on('click', reloadFresh).insertAfter($manageMSG);
                }

                $.ajax({
                    url: ajaxurl,
                    type: 'POST',
                    dataType: 'json',
                    timeout: 30000,
                    data: {
                        action: 'yatoon_customer_cancel',
                        nonce: nonce,
                        token: token,
                        booking_ids: totalChoices ? JSON.stringify(selectedIds) : ''
                    }
                }).done(function (resp) {
                    var data = resp && resp.data && typeof resp.data === 'object' ? resp.data : {};
                    if (!resp || resp.success !== true || !Number.isInteger(data.remaining_count) || data.remaining_count < 0) {
                        checkStatus(data.message || __('Could not confirm the cancellation. Check the appointment status before trying again.'));
                        return;
                    }
                    var partial = typeof data.remaining_count === 'number' ? data.remaining_count > 0 : isPartialCancel;
                    showMsg($manageMSG, data.message || __('Your appointment has been cancelled.'), 'success');
                    $reschedulePanel.hide();
                    $changePanel.hide();
                    if (!partial) {
                        $('#yatoon-manage-status').attr('class', 'ymr-value yatoon-status-cancelled').text(__('Cancelled'));
                        $actions.hide();
                        $('.yatoon-cancel-item').prop('disabled', true);
                        showAfterCancelActions();
                    }
                    // Refresh both full and partial cancellations; preserve token and other query parameters.
                    window.setTimeout(reloadFresh, 700);
                }).fail(function (xhr, status) {
                    var message = xhr.responseJSON && xhr.responseJSON.data && xhr.responseJSON.data.message;
                    checkStatus(message || (status === 'timeout'
                        ? __('This is taking longer than expected. The cancellation may still complete. Check the appointment status before trying again.')
                        : __('We could not confirm the result. Check the appointment status before trying again.')));
                }).always(function () {
                    $btn.prop('disabled', false).removeAttr('aria-busy').text(originalText);
                });
            }
        );
    });

    // -- Open reschedule panel ─────────────────────────────────────────────────
    $('#yatoon-reschedule-btn').on('click', function () {
        $reschedulePanel.slideDown(200);
        $(this).hide();
    });

    $('#yatoon-cancel-reschedule-btn').on('click', function () {
        $reschedulePanel.slideUp(200);
        $('#yatoon-reschedule-btn').show();
        resetSlots();
    });

    // ── Load available slots ──────────────────────────────────────────────────
    $('#yatoon-load-slots-btn').on('click', function () {
        var date = $('#yatoon-reschedule-date').val();
        if (!date) {
            showInfo(
                i18n.date_required_title || __('Select a date'),
                i18n.date_required || __('Please choose a date before loading available times.')
            );
            return;
        }

        var $btn = $(this).prop('disabled', true).text(i18n.loading || __('Loading...'));
        resetSlots();

        request({
            action: 'yatoon_get_reschedule_slots',
            nonce:  nonce,
            token:  token,
            date:   date,
        }, function (resp) {
            $btn.prop('disabled', false).text(__('Show Available Times'));
            if (resp.success && Array.isArray(resp.data.slots) && resp.data.slots.length) {
                renderSlots(resp.data.slots);
            } else {
                var msg = (resp.data && resp.data.message) ? resp.data.message : __('No times available on this date.');
                showMsg($slotsMSG, msg, 'info');
                $slotsMSG.show();
            }
        }).fail(function () {
            $btn.prop('disabled', false).text(__('Show Available Times'));
            showMsg($slotsMSG, __('Request failed. Please try again.'), 'error');
            $slotsMSG.show();
        });
    });

    function renderSlots(slots) {
        $slotsList.empty();
        selectedSlot = null;
        $confirmRow.hide();

        $.each(slots, function (i, slot) {
            var $chip = $('<button type="button" class="yatoon-slot-chip">')
                .text(slot.display || slot.time)
                .attr('data-time', slot.datetime)
                .on('click', function () {
                    $('.yatoon-slot-chip').removeClass('selected');
                    $(this).addClass('selected');
                    selectedSlot = slot.datetime;
                    $confirmRow.show();
                });
            $slotsList.append($chip);
        });

        $slotsWrap.show();
    }

    function resetSlots() {
        $slotsList.empty();
        $slotsWrap.hide();
        $confirmRow.hide();
        $slotsMSG.hide();
        selectedSlot = null;
    }

    // ── Confirm reschedule ────────────────────────────────────────────────────
    $('#yatoon-confirm-reschedule-btn').on('click', function () {
        if (!selectedSlot) {
            showInfo(
                i18n.slot_required_title || __('Select a time'),
                i18n.select_slot || __('Please select a new time slot.')
            );
            return;
        }

        var $btn = $(this);

        confirmAction(
            i18n.reschedule_title || __('Confirm reschedule?'),
            i18n.reschedule_confirm || __('Confirm reschedule to the selected time?'),
            function () {
                $btn.prop('disabled', true).text(i18n.loading || __('Processing...'));

                request({
                    action:   'yatoon_customer_reschedule',
                    nonce:    nonce,
                    token:    token,
                    new_time: selectedSlot,
                }, function (resp) {
                    if (resp.success) {
                        $actions.hide();
                        $reschedulePanel.hide();
                        showMsg($manageMSG, resp.data.message, 'success');
                        window.setTimeout(function () {
                            reloadFresh();
                        }, 600);
                    } else {
                        showMsg($manageMSG, resp.data.message, 'error');
                        $btn.prop('disabled', false).text(__('Confirm Reschedule'));
                        resetSlots();
                    }
                }).fail(function () {
                    showMsg($manageMSG, __('Request failed. Please try again.'), 'error');
                    $btn.prop('disabled', false).text(__('Confirm Reschedule'));
                });
            }
        );
    });

    // ── Helpers ───────────────────────────────────────────────────────────────
    function showMsg($el, msg, type) {
        $el.removeClass('yatoon-notice-success yatoon-notice-error yatoon-notice-info yatoon-notice-warning')
           .addClass('yatoon-notice-' + type)
           .text(msg)
           .show();
    }

    function reloadFresh() {
        var url = new URL(window.location.href);
        url.searchParams.set('yatoon_status_ts', String(Date.now()));
        window.location.href = url.toString();
    }

    $(document).on('click', '#yatoon-change-services-btn', function () {
        $reschedulePanel.slideUp(200);
        $changePanel.slideDown(200);
        $(this).hide();
        $(this).attr('aria-expanded', 'true');
        loadManageServices();
    });

    $(document).on('click', '#yatoon-cancel-services-btn', function () {
        // The service picker is a draft until Save Services succeeds.
        currentManageItems = $.extend(true, [], savedManageItems);
        ++manageStaffRequestId;
        $changeStatus.hide().empty();
        $retryStaff.hide();
        $reloadChange.hide();
        $changePanel.slideUp(200);
        $('#yatoon-change-services-btn').show().attr('aria-expanded', 'false').trigger('focus');
    });

    $(document).on('click', '#yatoon-add-service-row-btn', function () {
        if (!manageServices.length) return;
        currentManageItems.push({
            booking_id: 0,
            service_id: manageServices[0].service_id,
            option_id: manageServices[0].option_id || 0,
            service_name: manageServices[0].name,
            staff_id: 0,
            staff_name: ''
        });
        renderChangeServices();
    });

    $retryStaff.on('click', function () {
        if (manageServices.length) refreshManageStaff();
        else loadManageServices();
    });

    $reloadChange.on('click', reloadFresh);

    $(document).on('click', '#yatoon-save-services-btn', function () {
        var $btn = $(this);
        var originalText = $btn.text();
        var items = [];
        var selectedSummary = [];
        var hasUnavailableSelection = false;

        $changeList.find('.yatoon-service-change-row').each(function () {
            var bookingId = parseInt($(this).attr('data-booking-id'), 10) || 0;
            var $selected = $(this).find('.yatoon-service-change-select option:selected');
            var serviceId = parseInt($selected.attr('data-service-id'), 10) || 0;
            var optionId = parseInt($selected.attr('data-option-id'), 10) || 0;
            var $staffSelect = $(this).find('.yatoon-service-change-staff');
            var staffId = parseInt($staffSelect.val(), 10) || 0;
            if (!serviceId || !optionId) {
                hasUnavailableSelection = true;
            } else {
                items.push({
                    booking_id: bookingId,
                    service_id: serviceId,
                    option_id: optionId,
                    staff_id: staffId
                });
                selectedSummary.push($selected.text() + ' — ' + $staffSelect.find('option:selected').text());
            }
        });

        if (hasUnavailableSelection) {
            showInfo(__('Choose a service'), __('One current service is no longer available. Please choose a real service option before saving.'));
            return;
        }

        if (!items.length) {
            showInfo(__('Choose services'), __('Please choose at least one service.'));
            return;
        }

        confirmAction(
            __('Change services?'),
            selectedSummary.join('; ') + '. ' + __('Changes take effect only after this save succeeds. If Square cannot safely make this change, your original appointment will stay as-is.'),
            function () {
                $btn.prop('disabled', true).text(i18n.loading || __('Processing...'));
                $('#yatoon-add-service-row-btn, #yatoon-cancel-services-btn').prop('disabled', true);
                showChangeStatus(__('Saving your appointment changes...'), 'info');
                request({
                    action: 'yatoon_customer_change_services',
                    nonce: nonce,
                    token: token,
                    items: JSON.stringify(items)
                }, function (resp) {
                    if (resp && resp.success) {
                        var data = resp.data || {};
                        var detail = data.message || __('Services updated.');
                        if (data.status === 'updated') {
                            if (Array.isArray(data.summary) && data.summary.length) detail += ' ' + data.summary.join('; ');
                            if (data.email_status === 'sent') detail += ' ' + __('The confirmation email was accepted for delivery.');
                            else if (data.email_status === 'failed') detail += ' ' + __('The update was saved, but the confirmation email could not be sent. Please keep this page as your confirmation.');
                        }
                        showMsg($manageMSG, detail, 'success');
                        showDialog({
                            title: data.status === 'updated' ? __('Services updated') : data.status === 'request_sent' ? __('Change request sent') : __('No changes needed'),
                            body: detail,
                            buttons: [{ label: __('View updated appointment'), onClick: reloadFresh }]
                        });
                        if (data.status === 'updated' || data.status === 'unchanged') {
                            // Read the saved service, time and status without another click.
                            window.setTimeout(reloadFresh, 1200);
                        }
                    } else {
                        var msg = resp && resp.data && resp.data.message ? resp.data.message : __('Could not update services.');
                        showMsg($manageMSG, msg, 'error');
                        showChangeStatus(msg + ' ' + __('Your appointment has not changed.'), 'error');
                        $btn.prop('disabled', false).text(originalText);
                        $('#yatoon-add-service-row-btn, #yatoon-cancel-services-btn').prop('disabled', false);
                    }
                }).fail(function () {
                    showMsg($manageMSG, __('Request failed. Please try again.'), 'error');
                    showChangeStatus(__('Could not confirm whether the update was saved. Refresh your appointment before trying again.'), 'error');
                    $reloadChange.show();
                    $btn.prop('disabled', true).text(originalText);
                    $('#yatoon-cancel-services-btn').prop('disabled', false);
                });
            }
        );
    });

    function loadManageServices() {
        if (manageServices.length) {
            renderChangeServices();
            return;
        }

        $('#yatoon-add-service-row-btn').prop('disabled', true);
        $changeList.html('<p class="yatoon-change-services-help">Loading services...</p>');
        request({
            action: 'yatoon_get_manage_services',
            nonce: nonce,
            token: token
        }, function (resp) {
            if (resp && resp.success && resp.data) {
                manageServices = Array.isArray(resp.data.services) ? resp.data.services : [];
                currentManageItems = Array.isArray(resp.data.current) ? resp.data.current : [];
                savedManageItems = $.extend(true, [], currentManageItems);
                renderChangeServices();
            } else {
                var msg = resp && resp.data && resp.data.message ? resp.data.message : __('Could not load services.');
                $changeList.html('<p class="yatoon-manage-error">' + escapeHtml(msg) + '</p>');
                showChangeStatus(msg, 'error');
                $retryStaff.show();
            }
        }).fail(function () {
            $changeList.html('<p class="yatoon-manage-error">' + escapeHtml(__('Request failed. Please try again.')) + '</p>');
            showChangeStatus(__('Could not load services. Check your connection and try again.'), 'error');
            $retryStaff.show();
        });
    }

    function renderChangeServices() {
        $changeList.empty();
        $changeStatus.hide().empty();
        $retryStaff.hide();
        $reloadChange.hide();
        $('#yatoon-add-service-row-btn').prop('disabled', !manageServices.length);
        if (!manageServices.length) {
            $changeList.html('<p class="yatoon-manage-error">No services are available right now.</p>');
            return;
        }
        $.each(currentManageItems, function (idx, item) {
            var $row = $('<div class="yatoon-service-change-row">')
                .attr('data-booking-id', item.booking_id || 0);
            var selectId = 'yatoon-service-change-' + idx;
            $('<label>')
                .attr('for', selectId)
                .text(item.booking_id ? ('Service ' + (idx + 1)) : __('New service'))
                .appendTo($row);
            var $select = $('<select class="yatoon-service-change-select">').attr('id', selectId);
            var groups = Object.create(null);
            var hasSelectedOption = false;
            $.each(manageServices, function (_, service) {
                var groupName = service.group || service.name;
                if (!groups[groupName]) {
                    groups[groupName] = $('<optgroup>').attr('label', groupName).appendTo($select);
                }
                // Native mobile selectors do not always keep the optgroup
                // visible beside the selected value. Include the parent service
                // so options with the same name remain distinguishable.
                var label = service.group && service.group !== service.name
                    ? service.group + ' · ' + service.name : service.name;
                if (service.duration) label += ' - ' + service.duration + ' min';
                var isSelected = parseInt(service.service_id, 10) === parseInt(item.service_id, 10)
                    && parseInt(service.option_id || 0, 10) === parseInt(item.option_id || 0, 10);
                if (isSelected) hasSelectedOption = true;
                $('<option>')
                    .val(service.value || (service.service_id + ':' + (service.option_id || 0)))
                    .attr('data-service-id', service.service_id)
                    .attr('data-option-id', service.option_id || 0)
                    .text(label)
                    .prop('selected', isSelected)
                    .appendTo(groups[groupName]);
            });
            if (item.booking_id && !hasSelectedOption) {
                $('<option>')
                    .val('')
                    .text(__('Current service unavailable - choose a service'))
                    .prop('disabled', true)
                    .prop('selected', true)
                    .prependTo($select);
            }
            $select.appendTo($row);
            $('<label>').attr('for', selectId + '-staff').text(__('Available staff')).appendTo($row);
            $('<select class="yatoon-service-change-staff" disabled>')
                .attr('id', selectId + '-staff')
                .append($('<option>').val('').text(__('Checking live availability...')))
                .appendTo($row);
            $('<span class="yatoon-service-change-staff-note" role="status">').appendTo($row);
            if (!item.booking_id) {
                $('<button type="button" class="yatoon-service-remove-row">Remove</button>')
                    .on('click', function () {
                        currentManageItems.splice(idx, 1);
                        renderChangeServices();
                    })
                    .appendTo($row);
            }
            $changeList.append($row);
        });
        refreshManageStaff();
    }

    $(document).on('change', '.yatoon-service-change-select', function () {
        var index = $changeList.find('.yatoon-service-change-select').index(this);
        var $option = $(this).find('option:selected');
        if (currentManageItems[index]) {
            currentManageItems[index].service_id = parseInt($option.attr('data-service-id'), 10) || 0;
            currentManageItems[index].option_id = parseInt($option.attr('data-option-id'), 10) || 0;
            currentManageItems[index].staff_id = 0;
        }
        refreshManageStaff();
    });

    $(document).on('change', '.yatoon-service-change-staff', function () {
        var index = $changeList.find('.yatoon-service-change-staff').index(this);
        if (currentManageItems[index]) currentManageItems[index].staff_id = parseInt($(this).val(), 10) || 0;
    });

    function refreshManageStaff() {
        var requestId = ++manageStaffRequestId;
        var draft = [];
        $changeList.find('.yatoon-service-change-row').each(function () {
            var $service = $(this).find('.yatoon-service-change-select option:selected');
            draft.push({
                booking_id: parseInt($(this).attr('data-booking-id'), 10) || 0,
                service_id: parseInt($service.attr('data-service-id'), 10) || 0,
                option_id: parseInt($service.attr('data-option-id'), 10) || 0
            });
        });
        $('#yatoon-save-services-btn').prop('disabled', true);
        showChangeStatus(__('Checking which staff are available for these services...'), 'info');
        $retryStaff.hide();
        $reloadChange.hide();
        if (!draft.length) return;
        if (draft.some(function (item) { return !item.service_id || !item.option_id; })) {
            showChangeStatus(__('Choose a valid service option before saving.'), 'warning');
            return;
        }
        $('.yatoon-service-change-staff').prop('disabled', true).empty().append($('<option>').text(__('Checking live availability...')));
        request({
            action: 'yatoon_get_manage_service_staff', nonce: nonce, token: token, items: JSON.stringify(draft)
        }, function (resp) {
            if (requestId !== manageStaffRequestId) return;
            if (!resp || !resp.success) {
                var error = resp && resp.data && resp.data.message ? resp.data.message : __('Could not check staff availability.');
                $('.yatoon-service-change-staff').empty().append($('<option>').text(__('Availability unavailable')));
                $('.yatoon-service-change-staff-note').text(error);
                showChangeStatus(error + ' ' + __('Your appointment has not changed.'), 'error');
                $retryStaff.show();
                return;
            }
            var rows = Array.isArray(resp.data.rows) ? resp.data.rows : [];
            var allAvailable = rows.length === draft.length && rows.length > 0;
            var incompleteResponse = rows.length !== draft.length;
            var seen = Object.create(null);
            $.each(rows, function (_, row) {
                if (!row || !Number.isInteger(row.index) || row.index < 0 || row.index >= draft.length || seen[row.index] || !Array.isArray(row.staff) || row.staff.some(function (staff) { return !staff || !Number.isFinite(Number(staff.id)) || typeof staff.name !== 'string'; })) {
                    allAvailable = false;
                    incompleteResponse = true;
                    return;
                }
                seen[row.index] = true;
                var $select = $changeList.find('.yatoon-service-change-staff').eq(row.index);
                var $note = $changeList.find('.yatoon-service-change-staff-note').eq(row.index);
                var preferred = currentManageItems[row.index] ? parseInt(currentManageItems[row.index].staff_id, 10) || 0 : 0;
                $select.empty().append($('<option>').val('0').text(row.staff.length ? __('Any staff') : __('No staff available')));
                $.each(row.staff || [], function (_, staff) {
                    $select.append($('<option>').val(staff.id).text(staff.name));
                });
                if (preferred && $select.find('option[value="' + preferred + '"]').length) $select.val(String(preferred));
                else $select.val('0');
                $select.prop('disabled', !(row.staff || []).length);
                if (!row.staff.length) allAvailable = false;
                $note.text(row.message || ((row.staff || []).length + ' available'));
            });
            if (!allAvailable) {
                $changeList.find('.yatoon-service-change-row').each(function (index) {
                    if (!seen[index]) {
                        $(this).find('.yatoon-service-change-staff').empty().append($('<option>').text(__('Availability unavailable')));
                        $(this).find('.yatoon-service-change-staff-note').text(__('Availability could not be checked. Please try again.'));
                    }
                });
                showChangeStatus(incompleteResponse
                    ? __('Availability could not be checked for every service. Check availability again before saving. Your appointment has not changed.')
                    : __('No professional is available for every selected service at this time. Choose another service or reschedule first. Your appointment has not changed.'), 'warning');
                $retryStaff.show();
            }
            $('#yatoon-save-services-btn').prop('disabled', !allAvailable);
            if (allAvailable) showChangeStatus(__('Availability confirmed. Review your choices, then save services.'), 'info');
        }).fail(function () {
            if (requestId === manageStaffRequestId) {
                $('.yatoon-service-change-staff').empty().append($('<option>').text(__('Availability unavailable')));
                $('.yatoon-service-change-staff-note').text(__('Could not check staff availability. Please try again.'));
                showChangeStatus(__('Could not check availability. Your appointment has not changed.'), 'error');
                $retryStaff.show();
            }
        });
    }

    function showChangeStatus(message, type) {
        $changeStatus.removeClass('yatoon-notice-error yatoon-notice-warning yatoon-notice-info')
            .addClass(type === 'error' ? 'yatoon-notice-error' : type === 'info' ? 'yatoon-notice-info' : 'yatoon-notice-warning')
            .text(message).show();
    }

    function escapeHtml(value) {
        return String(value || '').replace(/[&<>"']/g, function (ch) {
            return {
                '&': '&amp;',
                '<': '&lt;',
                '>': '&gt;',
                '"': '&quot;',
                "'": '&#039;'
            }[ch];
        });
    }

})(jQuery);

})();
