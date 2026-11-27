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
    var $manageMSG       = $('#yatoon-manage-msg');
    var $slotsMSG        = $('#yatoon-slots-msg');
    var $slotsWrap       = $('#yatoon-slots-wrap');
    var $slotsList       = $('#yatoon-slots-list');
    var $confirmRow      = $('#yatoon-reschedule-confirm-row');

    var selectedSlot = null;
    var overlayInjected = false;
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
        if (cfg.customerLanguage) data.yatoon_booking_language = cfg.customerLanguage;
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

})(jQuery);

})();
