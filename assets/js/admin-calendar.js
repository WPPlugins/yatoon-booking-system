/**
 * Daily Staff Time Grid (Yatoon > Calendar).
 *
 * Geometry comes from the server-rendered shared wall-clock axis. Dragging
 * only selects a candidate returned by the existing availability endpoint;
 * the existing reschedule endpoint validates it again before any write.
 */
/* global jQuery, ajaxurl, yatoonCalendarData */
jQuery(function($) {
    'use strict';

    const data = window.yatoonCalendarData || {};
    const nonce = data.nonce || '';
    const strings = data.strings || {};
    const $timeGrid = $('.yc-time-grid').first();
    const axisStart = Number($timeGrid.data('axis-start')) || 0;
    const axisEnd = Number($timeGrid.data('axis-end')) || 1440;
    const pixelsPerMinute = Number($timeGrid.data('pixels-per-minute')) || 1;
    const desktopQuery = window.matchMedia('(min-width: 783px)');
    const hoverQuery = window.matchMedia('(hover: hover) and (pointer: fine)');
    const hoverHideDelay = 180;
    let hoverHideTimer = null;
    let suppressCardClickUntil = 0;

    function escapeHTML(value) {
        return String(value == null ? '' : value).replace(/[&<>"']/g, function(character) {
            return ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[character];
        });
    }

    function safeHttpUrl(value) {
        try {
            const url = new URL(String(value || ''), window.location.href);
            return /^(https?:)$/.test(url.protocol) ? url.href : '';
        } catch (error) {
            return '';
        }
    }

    function responseMessage(response, fallback) {
        return response && response.data && response.data.message ? response.data.message : fallback;
    }

    function formatMovePrompt(template, staffName, time) {
        return String(template || '')
            .replace('%1$s', staffName)
            .replace('%2$s', time)
            .replace('%s', staffName);
    }

    function closeCardPopovers(exceptCard) {
        $('.yc-card.is-open').each(function() {
            if (exceptCard && this === exceptCard) return;
            $(this).removeClass('is-open is-popover-above is-popover-end').find('.yc-card-menu').attr('aria-expanded', 'false');
        });
    }

    function clearHoverHideTimer() {
        if (hoverHideTimer) {
            window.clearTimeout(hoverHideTimer);
            hoverHideTimer = null;
        }
    }

    function closeHoverPreviews() {
        clearHoverHideTimer();
        $('.yc-card.is-hover-preview').removeClass('is-hover-preview is-popover-above is-popover-end');
    }

    function positionCardPopover($card) {
        if (!desktopQuery.matches) {
            $card.find('.yc-card-popover').removeAttr('style');
            return;
        }
        const cardElement = $card.get(0);
        const popoverElement = $card.find('.yc-card-popover').get(0);
        if (!cardElement || !popoverElement) return;
        const cardRect = cardElement.getBoundingClientRect();
        const popoverRect = popoverElement.getBoundingClientRect();
        const gap = 8;
        const width = Math.min(popoverRect.width || 300, window.innerWidth - (gap * 2));
        const height = Math.min(popoverRect.height || 220, window.innerHeight - (gap * 2));
        const below = cardRect.bottom + gap;
        const above = cardRect.top - height - gap;
        const top = below + height <= window.innerHeight - gap
            ? below
            : Math.max(gap, above);
        const left = Math.max(gap, Math.min(cardRect.left, window.innerWidth - width - gap));
        // The time grid is its own scroll container. Keep the detail panel
        // viewport-fixed so its upper rows remain visible when a card is near
        // the top edge of that scroller.
        $(popoverElement).css({
            position: 'fixed',
            inset: 'auto',
            top: Math.min(top, window.innerHeight - height - gap),
            left: left,
            width: width,
            maxWidth: 'calc(100vw - 16px)',
            maxHeight: 'calc(100vh - 16px)',
            overflow: 'auto'
        });
    }

    /**
     * Re-run the flip decision for whichever popover is currently showing.
     *
     * positionCardPopover() reads getBoundingClientRect() once, at open time.
     * Scrolling the time grid moves the card without reopening it, so a popover
     * opened near the bottom keeps is-popover-above after the card has scrolled
     * back into open space (and vice versa), leaving it clipped or pointing the
     * wrong way. Recomputing on scroll and resize only toggles the same two
     * presentational classes the open path already sets - no state, no request.
     */
    function repositionOpenCardPopovers() {
        const $open = $('.yc-card.is-open, .yc-card.is-hover-preview');
        if (!$open.length) return;
        $open.each(function() { positionCardPopover($(this)); });
    }

    let repositionFrame = null;
    function scheduleCardPopoverReposition() {
        // Scroll fires far faster than layout needs; coalesce to one frame so a
        // long drag-scroll across a busy day does not thrash the grid.
        if (repositionFrame !== null) return;
        repositionFrame = window.requestAnimationFrame(function() {
            repositionFrame = null;
            repositionOpenCardPopovers();
        });
    }

    // Capture phase: scroll does not bubble, so a delegated handler would never
    // see the grid scroller move. Capturing on document catches it and the page
    // scroll alike. Both handlers no-op unless a popover is actually open.
    document.addEventListener('scroll', scheduleCardPopoverReposition, true);
    window.addEventListener('resize', scheduleCardPopoverReposition);

    function showHoverPreview($card) {
        if (!desktopQuery.matches || !hoverQuery.matches || $('.yc-card.is-dragging').length || $card.hasClass('is-dragging') || $card.hasClass('is-saving')) return;
        clearHoverHideTimer();
        $('.yc-card.is-hover-preview').not($card).removeClass('is-hover-preview is-popover-above is-popover-end');
        $card.addClass('is-hover-preview');
        positionCardPopover($card);
    }

    function scheduleHoverPreviewClose($card) {
        if (!hoverQuery.matches) return;
        clearHoverHideTimer();
        hoverHideTimer = window.setTimeout(function() {
            if (!$card.is(':hover') && !$card.find('.yc-card-popover:hover').length) {
                $card.removeClass('is-hover-preview is-popover-above is-popover-end');
            }
            hoverHideTimer = null;
        }, hoverHideDelay);
    }

    function toggleCard($card) {
        const shouldOpen = !$card.hasClass('is-open');
        closeCardPopovers(shouldOpen ? $card.get(0) : null);
        $card.toggleClass('is-open', shouldOpen);
        $card.find('.yc-card-menu').first().attr('aria-expanded', shouldOpen ? 'true' : 'false');
        if (shouldOpen) positionCardPopover($card);
    }

    $(document).on('mouseenter', '.yc-card', function() {
        showHoverPreview($(this));
    });

    $(document).on('mouseleave', '.yc-card', function() {
        scheduleHoverPreviewClose($(this));
    });

    $(document).on('mouseenter', '.yc-card-popover', function() {
        clearHoverHideTimer();
    });

    $(document).on('mouseleave', '.yc-card-popover', function() {
        scheduleHoverPreviewClose($(this).closest('.yc-card'));
    });

    $(document).on('click', '.yc-card-menu', function(event) {
        event.preventDefault();
        event.stopPropagation();
        closeHoverPreviews();
        toggleCard($(this).closest('.yc-card'));
    });

    $(document).on('click', '.yc-card', function(event) {
        if ($(event.target).closest('button,select,input,a,label,.yc-card-popover').length) return;
        if (Date.now() < suppressCardClickUntil) return;
        openBookingDetails($(this).data('booking-id'));
    });

    $(document).on('keydown', '.yc-card', function(event) {
        if (event.target !== this || (event.key !== 'Enter' && event.key !== ' ')) return;
        event.preventDefault();
        openBookingDetails($(this).data('booking-id'));
    });

    $(document).on('click', function(event) {
        if (!$(event.target).closest('.yc-card,.yc-break-panel,.yc-break-toggle').length) {
            closeCardPopovers();
            closeHoverPreviews();
            $('.yc-break-panel').removeClass('is-open');
            $('.yc-break-toggle').attr('aria-expanded', 'false');
        }
    });

    function showCardMessage($card, message, isError) {
        $card.find('.yc-reschedule-msg').first().text(message || '').toggleClass('is-error', !!isError);
    }

    function promptNotify(callback) {
        if (typeof window.yatoonPromptNotifyMethod === 'function') {
            window.yatoonPromptNotifyMethod({
                title: strings.notifyTitle || 'Notify the customer about this move?'
            }, callback);
            return;
        }
        callback('none');
    }

    function moveBooking($card, staffId, startAt, notifyMethod) {
        $card.addClass('is-saving is-open');
        showCardMessage($card, 'Saving move…', false);
        return $.post(ajaxurl, {
            action: 'yatoon_admin_reschedule_booking',
            nonce: nonce,
            booking_id: $card.data('booking-id'),
            staff_id: staffId,
            start_at: startAt,
            notify_method: notifyMethod || 'none'
        }).done(function(response) {
            if (!response.success) {
                showCardMessage($card, responseMessage(response, 'Could not reschedule booking.'), true);
                return;
            }
            window.location.href = data.dateBaseUrl + encodeURIComponent(response.data.date || data.date) + (data.locationQuery || '');
        }).fail(function() {
            showCardMessage($card, 'Network error while rescheduling.', true);
        }).always(function() {
            $card.removeClass('is-saving is-dragging');
            $('.yc-col').removeClass('is-drop-target');
        });
    }

    function requestSlots(bookingId, staffId, date) {
        return $.post(ajaxurl, {
            action: 'yatoon_get_admin_reschedule_slots',
            nonce: nonce,
            booking_id: bookingId,
            staff_id: staffId,
            date: date
        });
    }

    function loadRescheduleSlots($card) {
        const $panel = $card.find('.yc-reschedule-panel').first();
        const date = $panel.find('.yc-reschedule-date').val();
        const staffId = $panel.find('.yc-reschedule-staff').val() || $card.data('staff-id');
        const $slotList = $panel.find('.yc-slot-list');
        const $save = $panel.find('.yc-reschedule-save');
        const requestToken = Number($card.data('slot-request-token') || 0) + 1;
        $card.data('slot-request-token', requestToken);
        const requestedDate = String(date || '');
        const requestedStaff = String(staffId || '');
        const responseIsCurrent = function() {
            return Number($card.data('slot-request-token') || 0) === requestToken
                && String($panel.find('.yc-reschedule-date').val() || '') === requestedDate
                && String($panel.find('.yc-reschedule-staff').val() || $card.data('staff-id') || '') === requestedStaff;
        };

        $save.prop('disabled', true).removeData('start-at');
        $slotList.html('<span class="description">' + escapeHTML(strings.loadingTimes || 'Checking available times…') + '</span>');
        showCardMessage($card, '', false);
        requestSlots($card.data('booking-id'), staffId, date).done(function(response) {
            if (!responseIsCurrent()) return;
            if (!response.success) {
                $slotList.html('<span class="description">' + escapeHTML(responseMessage(response, 'Could not load times.')) + '</span>');
                return;
            }
            const slots = response.data && response.data.slots ? response.data.slots : [];
            if (!slots.length) {
                $slotList.html('<span class="description">' + escapeHTML(strings.noTimes || 'No available times.') + '</span>');
                return;
            }
            $slotList.html(slots.map(function(slot) {
                return '<button type="button" class="yc-slot-chip" data-start-at="' + escapeHTML(slot.datetime || '') + '">' + escapeHTML(slot.display || '') + '</button>';
            }).join(''));
        }).fail(function() {
            if (!responseIsCurrent()) return;
            $slotList.html('<span class="description">' + escapeHTML(strings.networkError || 'Network error. Please try again.') + '</span>');
        });
    }

    $(document).on('click', '.yc-reschedule-toggle', function(event) {
        event.preventDefault();
        event.stopPropagation();
        const $card = $(this).closest('.yc-card');
        const $panel = $card.find('.yc-reschedule-panel').first();
        const shouldOpen = !$panel.hasClass('is-open');
        $('.yc-reschedule-panel').not($panel).removeClass('is-open');
        $panel.toggleClass('is-open', shouldOpen);
        $(this).attr('aria-expanded', shouldOpen ? 'true' : 'false');
        if (shouldOpen) loadRescheduleSlots($card);
    });

    $(document).on('change', '.yc-reschedule-date,.yc-reschedule-staff', function() {
        loadRescheduleSlots($(this).closest('.yc-card'));
    });

    $(document).on('click', '.yc-slot-chip', function() {
        const $chip = $(this);
        const $panel = $chip.closest('.yc-reschedule-panel');
        $panel.find('.yc-slot-chip').removeClass('is-selected');
        $chip.addClass('is-selected');
        $panel.find('.yc-reschedule-save').prop('disabled', false).data('start-at', $chip.data('start-at'));
    });

    $(document).on('click', '.yc-reschedule-save', function() {
        const $button = $(this);
        const $card = $button.closest('.yc-card');
        const staffId = $card.find('.yc-reschedule-staff').val() || $card.data('staff-id');
        const startAt = $button.data('start-at');
        if (!startAt) return;
        promptNotify(function(method) {
            moveBooking($card, staffId, startAt, method);
        });
    });

    // Desktop drag/drop -----------------------------------------------------
    let draggedCard = null;
    let dragCandidate = null;
    const dragSlotCache = new Map();
    const $dropIndicator = $('.yc-drop-indicator').first();

    function parseWallMinutes(dateTime) {
        const match = String(dateTime || '').match(/(?:T|\s)(\d{2}):(\d{2})/);
        if (!match) return null;
        return (Number(match[1]) * 60) + Number(match[2]);
    }

    function syncDragCapability() {
        $('.yc-card').each(function() {
            const $card = $(this);
            if (!$card.data('drag-initialized')) {
                $card.data('drag-initialized', true).data('desktop-draggable', $card.attr('draggable') === 'true');
            }
            const enabled = !!data.canReschedule && desktopQuery.matches && !!$card.data('desktop-draggable');
            $card.attr('draggable', enabled ? 'true' : 'false');
        });
    }

    function dragCacheEntry($card, $column) {
        const bookingId = Number($card.data('booking-id'));
        const staffId = Number($column.data('staff-id'));
        const cacheKey = bookingId + ':' + staffId;
        if (dragSlotCache.has(cacheKey)) return dragSlotCache.get(cacheKey);

        const entry = { state: 'loading', slots: [] };
        dragSlotCache.set(cacheKey, entry);
        entry.request = requestSlots(bookingId, staffId, data.date).done(function(response) {
            const source = response && response.success && response.data && response.data.slots ? response.data.slots : [];
            entry.slots = source.map(function(slot) {
                const serverMinute = slot.grid_minute === null || slot.grid_minute === '' || typeof slot.grid_minute === 'undefined'
                    ? null
                    : Number(slot.grid_minute);
                return {
                    datetime: slot.datetime || '',
                    display: slot.display || '',
                    minute: Number.isFinite(serverMinute) ? serverMinute : parseWallMinutes(slot.datetime)
                };
            }).filter(function(slot) {
                return slot.minute !== null;
            });
            entry.state = 'ready';
        }).fail(function() {
            entry.state = 'error';
        });
        return entry;
    }

    function pointerMinute(event, columnElement) {
        const rect = columnElement.getBoundingClientRect();
        return Math.max(axisStart, Math.min(axisEnd, axisStart + ((event.clientY - rect.top) / pixelsPerMinute)));
    }

    function nearestCandidate(slots, minute) {
        let nearest = null;
        slots.forEach(function(slot) {
            const distance = Math.abs(slot.minute - minute);
            if (!nearest || distance < nearest.distance) nearest = { slot: slot, distance: distance };
        });
        return nearest && nearest.distance <= 45 ? nearest.slot : null;
    }

    function positionDropIndicator($column, minute, label, loading) {
        const staffGridRect = $('.yc-staff-grid').get(0).getBoundingClientRect();
        const columnRect = $column.get(0).getBoundingClientRect();
        $dropIndicator.css({
            top: ((minute - axisStart) * pixelsPerMinute) + 'px',
            left: (columnRect.left - staffGridRect.left) + 'px',
            width: columnRect.width + 'px'
        }).toggleClass('is-loading', !!loading).addClass('is-visible').find('span').text(label || '');
    }

    function clearDragVisuals() {
        $('.yc-col').removeClass('is-drop-target');
        $dropIndicator.removeClass('is-visible is-loading').removeAttr('style').find('span').text('');
        dragCandidate = null;
    }

    $(document).on('dragstart', '.yc-card[draggable="true"]', function(event) {
        if (!desktopQuery.matches || !data.canReschedule) {
            event.preventDefault();
            return;
        }
        closeHoverPreviews();
        draggedCard = this;
        dragCandidate = null;
        $(this).addClass('is-dragging').removeClass('is-open');
        event.originalEvent.dataTransfer.effectAllowed = 'move';
        event.originalEvent.dataTransfer.setData('text/plain', String($(this).data('booking-id')));
    });

    $(document).on('dragover', '.yc-col-body', function(event) {
        if (!draggedCard || !desktopQuery.matches) return;
        event.preventDefault();
        event.originalEvent.dataTransfer.dropEffect = 'move';
        const $column = $(this).closest('.yc-col');
        const minute = pointerMinute(event.originalEvent, this);
        const entry = dragCacheEntry($(draggedCard), $column);
        $('.yc-col').removeClass('is-drop-target');
        $column.addClass('is-drop-target');
        if (entry.state === 'loading') {
            dragCandidate = null;
            positionDropIndicator($column, minute, strings.loadingTimes || 'Checking…', true);
            return;
        }
        const slot = entry.state === 'ready' ? nearestCandidate(entry.slots, minute) : null;
        if (!slot) {
            dragCandidate = null;
            $dropIndicator.removeClass('is-visible is-loading');
            return;
        }
        dragCandidate = { column: $column.get(0), slot: slot };
        positionDropIndicator($column, slot.minute, slot.display, false);
    });

    $(document).on('drop', '.yc-col-body', function(event) {
        if (!draggedCard || !desktopQuery.matches) return;
        event.preventDefault();
        const $card = $(draggedCard);
        const $column = $(this).closest('.yc-col');
        if (!dragCandidate || dragCandidate.column !== $column.get(0)) {
            window.alert(strings.notAvailable || 'That point is not an available start time.');
            clearDragVisuals();
            return;
        }
        const staffId = Number($column.data('staff-id'));
        const startAt = dragCandidate.slot.datetime;
        const sameStaff = staffId === Number($card.data('staff-id'));
        const sameTime = String(startAt) === String($card.data('start-time'));
        const display = dragCandidate.slot.display;
        clearDragVisuals();
        if (!staffId || (sameStaff && sameTime)) return;
        const prompt = formatMovePrompt(strings.moveAtTime || 'Move this booking to %1$s at %2$s?', $column.data('staff-name') || 'this staff member', display);
        if (!window.confirm(prompt)) return;
        promptNotify(function(method) {
            moveBooking($card, staffId, startAt, method);
        });
    });

    $(document).on('dragend', '.yc-card', function() {
        $(this).removeClass('is-dragging');
        suppressCardClickUntil = Date.now() + 450;
        closeHoverPreviews();
        clearDragVisuals();
        draggedCard = null;
    });

    if (typeof desktopQuery.addEventListener === 'function') desktopQuery.addEventListener('change', syncDragCapability);
    else if (typeof desktopQuery.addListener === 'function') desktopQuery.addListener(syncDragCapability);
    if (typeof desktopQuery.addEventListener === 'function') desktopQuery.addEventListener('change', closeHoverPreviews);
    else if (typeof desktopQuery.addListener === 'function') desktopQuery.addListener(closeHoverPreviews);
    if (typeof hoverQuery.addEventListener === 'function') hoverQuery.addEventListener('change', closeHoverPreviews);
    else if (typeof hoverQuery.addListener === 'function') hoverQuery.addListener(closeHoverPreviews);
    syncDragCapability();

    // Staff selection, breaks, status and payments -------------------------
    $(document).on('change', '.yc-staff-toggle', function() {
        // Keep the rendered state reversible if the preference request fails.
        // The page reload on success is still the source of truth, but an
        // error must not leave a checkbox visually claiming it was saved.
        const $changedToggle = $(this);
        const previousChecked = !$changedToggle.is(':checked');
        const hiddenIds = [];
        $('.yc-staff-toggle').each(function() {
            if (!$(this).is(':checked')) hiddenIds.push($(this).data('staff-id'));
        });
        const $toggles = $('.yc-staff-toggle').prop('disabled', true);
        $.post(ajaxurl, {
            action: 'yatoon_save_calendar_staff_filter',
            nonce: nonce,
            hidden_staff: hiddenIds.join(',')
        }).done(function(response) {
            if (response && response.success) {
                window.location.reload();
                return;
            }
            window.alert(responseMessage(response, 'Could not save the staff filter.'));
            $changedToggle.prop('checked', previousChecked);
        }).fail(function() {
            window.alert(strings.networkError || 'Network error. Please try again.');
            $changedToggle.prop('checked', previousChecked);
        }).always(function() {
            $toggles.prop('disabled', false);
        });
    });

    $(document).on('click', '[data-calendar-staff-target]', function() {
        const staffId = String($(this).data('calendar-staff-target'));
        $('[data-calendar-staff-target]').removeClass('is-active');
        $(this).addClass('is-active');
        $('.yc-staff-head,.yc-col').removeClass('is-mobile-active').filter('[data-staff-id="' + staffId + '"]').addClass('is-mobile-active');
        $timeGrid.attr('data-mobile-staff', staffId);
        closeCardPopovers();
    });

    $(document).on('click', '.yc-break-toggle', function(event) {
        event.stopPropagation();
        const $button = $(this);
        const $panel = $button.closest('.yc-staff-head').find('.yc-break-panel').first();
        const shouldOpen = !$panel.hasClass('is-open');
        $('.yc-break-panel').not($panel).removeClass('is-open');
        $('.yc-break-toggle').not($button).attr('aria-expanded', 'false');
        $panel.toggleClass('is-open', shouldOpen);
        $button.attr('aria-expanded', shouldOpen ? 'true' : 'false');
        if (shouldOpen) $panel.find('.yc-break-start').trigger('focus');
    });

    $(document).on('click', '.yc-break-save', function() {
        const $button = $(this);
        const $header = $button.closest('.yc-staff-head');
        const $panel = $button.closest('.yc-break-panel');
        const $message = $panel.find('.yc-break-message');
        $button.prop('disabled', true);
        $message.removeClass('is-error').text(strings.savingBreak || 'Saving break…');
        $.post(ajaxurl, {
            action: 'yatoon_add_calendar_break',
            nonce: nonce,
            staff_id: $header.data('staff-id'),
            date: data.date,
            start_time: $panel.find('.yc-break-start').val(),
            end_time: $panel.find('.yc-break-end').val(),
            reason: $panel.find('.yc-break-reason').val()
        }).done(function(response) {
            if (!response.success) {
                $message.addClass('is-error').text(responseMessage(response, 'Could not save the break.'));
                return;
            }
            $message.text(strings.breakSaved || 'Temporary break added.');
            window.location.reload();
        }).fail(function() {
            $message.addClass('is-error').text(strings.networkError || 'Network error. Please try again.');
        }).always(function() {
            $button.prop('disabled', false);
        });
    });

    $(document).on('click', '.yc-break-delete', function() {
        if (!window.confirm(strings.removeBreak || 'Remove this temporary break?')) return;
        const $button = $(this);
        const staffId = $button.closest('.yc-staff-head').data('staff-id');
        $button.prop('disabled', true);
        $.post(ajaxurl, {
            action: 'yatoon_delete_calendar_break',
            nonce: nonce,
            staff_id: staffId,
            break_key: $button.data('break-key')
        }).done(function(response) {
            if (response.success) {
                window.location.reload();
                return;
            }
            window.alert(responseMessage(response, 'Could not remove the break.'));
            $button.prop('disabled', false);
        }).fail(function() {
            window.alert(strings.networkError || 'Network error. Please try again.');
            $button.prop('disabled', false);
        });
    });

    $(document).on('change', '.yc-status-select', function() {
        const $select = $(this);
        const previous = $select.data('previous') || $select.find('option[selected]').val() || '';
        const nextStatus = $select.val();
        $select.prop('disabled', true).attr('aria-busy', 'true');
        $.post(ajaxurl, {
            action: 'yatoon_update_booking_status',
            nonce: nonce,
            booking_id: $select.data('booking-id'),
            status: nextStatus
        }).done(function(response) {
            if (!response || !response.success) {
                window.alert(responseMessage(response, 'Could not update booking status.'));
                if (previous) $select.val(previous);
                return;
            }
            $select.data('previous', nextStatus);
            if ($select.closest('.yc-card, .yc-detail-controls').hasClass('is-grouped')) { window.location.reload(); return; }
            $select.closest('.yc-card, .yc-detail-controls').removeClass('yc-status-pending yc-status-confirmed yc-status-arrived yc-status-in_progress yc-status-completed yc-status-no_show yc-status-cancelled').addClass('yc-status-' + nextStatus);
        }).fail(function() {
            if (previous) $select.val(previous);
            window.alert(strings.networkError || 'Network error. Please try again.');
        }).always(function() {
            $select.prop('disabled', false).attr('aria-busy', 'false');
        });
    });

    $(document).on('focus', '.yc-status-select', function() {
        $(this).data('previous', $(this).val());
    });

    $(document).on('change', '.yc-payment-select', function() {
        const $select = $(this);
        const previous = $select.data('previous') || $select.find('option[selected]').val() || '';
        const nextStatus = $select.val();
        $select.prop('disabled', true).attr('aria-busy', 'true');
        $.post(ajaxurl, {
            action: 'yatoon_update_payment_status',
            nonce: nonce,
            booking_id: $select.data('booking-id'),
            payment_status: nextStatus,
            payment_note: nextStatus === 'paid_square_pos' ? 'Paid in Square POS' : ''
        }).done(function(response) {
            if (!response || !response.success) {
                if (previous) $select.val(previous);
                window.alert(responseMessage(response, 'Could not update payment status.'));
                return;
            }
            $select.data('previous', nextStatus);
            if ($select.closest('.yc-card, .yc-detail-controls').hasClass('is-grouped')) window.location.reload();
        }).fail(function() {
            if (previous) $select.val(previous);
            window.alert(strings.networkError || 'Network error. Please try again.');
        }).always(function() {
            $select.prop('disabled', false).attr('aria-busy', 'false');
        });
    });

    $(document).on('focus', '.yc-payment-select', function() {
        $(this).data('previous', $(this).val());
    });

    $(document).on('click', '.yc-no-show-fee', function() {
        const $button = $(this);
        const status = $button.data('status');
        const $select = $button.closest('.yc-card, .yc-detail-controls').find('.yc-payment-select').filter(function() {
            return String($(this).data('booking-id')) === String($button.data('booking-id'));
        }).first();
        const previous = $select.data('previous') || $select.val() || '';
        const note = status === 'no_show_fee_charged' ? 'No-show fee charged in Square' : 'No-show fee waived';
        $button.prop('disabled', true).attr('aria-busy', 'true');
        $.post(ajaxurl, {
            action: 'yatoon_update_payment_status',
            nonce: nonce,
            booking_id: $button.data('booking-id'),
            payment_status: status,
            payment_note: note
        }).done(function(response) {
            if (!response || !response.success) {
                if (previous) $select.val(previous);
                window.alert(responseMessage(response, 'Could not update no-show fee status.'));
                return;
            }
            $select.val(status).data('previous', status);
            if ($button.closest('.yc-card, .yc-detail-controls').hasClass('is-grouped')) window.location.reload();
        }).fail(function() {
            if (previous) $select.val(previous);
            window.alert(strings.networkError || 'Network error. Please try again.');
        }).always(function() {
            $button.prop('disabled', false).attr('aria-busy', 'false');
        });
    });

    // Current line uses the server-provided local-day epoch boundaries. This
    // keeps it aligned on ordinary, 23-hour and 25-hour calendar days without
    // depending on the manager's device timezone.
    const pageLoadedAt = Date.now();
    function updateCurrentTimeLine() {
        const $line = $('.yc-current-time-line').first();
        if (!$line.length) return;
        const nowEpoch = Number(data.serverNow) + ((Date.now() - pageLoadedAt) / 1000);
        const dayStartEpoch = Number(data.dayStartEpoch);
        const dayEndEpoch = Number(data.dayEndEpoch);
        const minute = (nowEpoch - dayStartEpoch) / 60;
        const visible = nowEpoch >= dayStartEpoch && nowEpoch < dayEndEpoch && minute >= axisStart && minute <= axisEnd;
        $line.toggleClass('is-visible', visible).css('top', visible ? ((minute - axisStart) * pixelsPerMinute) + 'px' : '');
    }
    updateCurrentTimeLine();
    window.setInterval(updateCurrentTimeLine, 60000);

    // Booking detail modal --------------------------------------------------
    function statusLabel(status) {
        const labels = {
            pending: strings.pending || 'Pending',
            confirmed: strings.confirmed || 'Confirmed',
            arrived: strings.arrived || 'Checked in',
            in_progress: strings.inProgress || 'In service',
            completed: strings.completed || 'Completed',
            no_show: strings.noShow || 'No-show',
            cancelled: strings.cancelled || 'Cancelled',
            unpaid: strings.unpaid || 'Unpaid',
            paid: strings.paid || 'Paid',
            paid_square_pos: strings.paidSquare || 'Paid in Square POS'
        };
        return labels[status] || status;
    }

    function openBookingDetails(bookingId) {
        closeHoverPreviews();
        closeCardPopovers();
        const sharedTrigger = $('.sbs-view-booking[data-id="' + Number(bookingId) + '"]');
        if (sharedTrigger.length && window.yatoonBookingsData) {
            sharedTrigger.first().trigger('click');
            return;
        }
        const booking = (data.bookings || {})[bookingId];
        if (!booking) return;
        let html = '<h2 id="yc-detail-heading">' + escapeHTML(booking.customer_name || strings.appointment || 'Appointment') + '</h2>';
        html += '<div class="yc-detail-row"><strong>' + escapeHTML(strings.service || 'Service') + '</strong><span>' + escapeHTML(booking.service_name) + ' - $' + escapeHTML(booking.total_price) + '</span></div>';
        html += '<div class="yc-detail-row"><strong>' + escapeHTML(strings.staff || 'Staff') + '</strong><span>' + escapeHTML(booking.staff_name) + '</span></div>';
        html += '<div class="yc-detail-row"><strong>' + escapeHTML(strings.time || 'Time') + '</strong><span>' + escapeHTML(booking.start_time) + ' - ' + escapeHTML(booking.end_time) + '</span></div>';
        html += '<div class="yc-detail-row"><strong>' + escapeHTML(strings.status || 'Status') + '</strong><span>' + escapeHTML(statusLabel(booking.status)) + '</span></div>';
        html += '<div class="yc-detail-row"><strong>' + escapeHTML(strings.payment || 'Payment') + '</strong><span>' + escapeHTML(statusLabel(booking.payment_status)) + (booking.payment_note ? ' (' + escapeHTML(booking.payment_note) + ')' : '') + '</span></div>';
        if (booking.customer_phone) html += '<div class="yc-detail-row"><strong>' + escapeHTML(strings.phone || 'Phone') + '</strong><span>' + escapeHTML(booking.customer_phone) + '</span></div>';
        if (booking.customer_email) html += '<div class="yc-detail-row"><strong>' + escapeHTML(strings.email || 'Email') + '</strong><span>' + escapeHTML(booking.customer_email) + '</span></div>';
        if (booking.consent_accepted) html += '<div class="yc-detail-row"><strong>' + escapeHTML(strings.consent || 'Consent') + '</strong><span>' + escapeHTML(strings.signed || 'Signed') + '</span></div>';
        if (booking.policy_acknowledged) html += '<div class="yc-detail-row"><strong>' + escapeHTML(strings.policy || 'Policy') + '</strong><span>' + escapeHTML(strings.acknowledged || 'Acknowledged') + '</span></div>';
        if (booking.notes) html += '<div class="yc-detail-note"><strong>' + escapeHTML(strings.note || 'Appointment note') + '</strong><p>' + escapeHTML(booking.notes) + '</p></div>';
        const designUrl = safeHttpUrl(booking.design_image_url);
        if (designUrl) html += '<div class="yc-detail-design"><strong>' + escapeHTML(strings.design || 'Design reference') + '</strong><br><a href="' + escapeHTML(designUrl) + '" target="_blank" rel="noopener"><img src="' + escapeHTML(designUrl) + '" alt=""></a></div>';
        $('#yc-detail-body').html(html);
        $('#yc-detail-overlay').addClass('is-open').attr('aria-hidden', 'false');
        $('#yc-detail-close').trigger('focus');
    }

    $(document).on('click', '.yc-view-details', function(event) {
        event.preventDefault();
        event.stopPropagation();
        openBookingDetails($(this).data('booking-id'));
    });

    function closeDetail() {
        $('#yc-detail-overlay').removeClass('is-open').attr('aria-hidden', 'true');
    }
    $('#yc-detail-close').on('click', closeDetail);
    $('#yc-detail-overlay').on('click', function(event) {
        if (event.target === this) closeDetail();
    });
    $(document).on('keydown', function(event) {
        if (event.key !== 'Escape') return;
        closeDetail();
        closeCardPopovers();
        $('.yc-break-panel').removeClass('is-open');
    });
});
