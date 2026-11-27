/* Yatoon booking form: start-up. Loaded last, after every feature file. */
(function () {
var __ = (function () {
    var d = 'yatoon-booking-system';
    if (typeof window !== 'undefined' && window.wp && window.wp.i18n && typeof window.wp.i18n.__ === 'function') {
        return function (s) { return window.wp.i18n.__(s, d); };
    }
    return function (s) { return s; };
})();
(function($) {
    'use strict';
    const { ysSiteNow, ysSiteOffsetMin, ysFormatMoney, ysPriceVaries, ysMoneyFrom, ysCalcDeposit, validateBookingPhone, validateUSPhone, showFieldError, showPhoneError, validateCustomerName, validateCustomerEmail, ysFocusTrap } = window.YatoonBookingHelpers;
    const SquareBookingForm = window.YatoonSquareBookingForm;

    $(document).ready(function() {
        if ($('.sbs-booking-container').length) {
            window._sbsFormInstance = new SquareBookingForm();
            // 4.8.5: fetch the step-2 files while the customer is still choosing
            // a service, so moving on does not wait for the network. The step-2
            // stylesheet is only prefetched (not applied) to keep step 1 unchanged.
            (function (inst) {
                const warm = function () {
                    if (window.YatoonLazyMethods && window.YatoonLazyMethods.pending('steps')) inst._loadFeatureChunk('steps').catch(function () {});
                    if (typeof inst.loadAvailabilityDensity !== 'function') inst._loadFeatureChunk('availability').catch(function () {});
                    const flowCss = window.yatoonData && yatoonData.featureStyles && yatoonData.featureStyles.bookingFlow;
                    if (flowCss && !document.querySelector('link[data-yatoon-prefetch="bookingFlow"]')) {
                        const hint = document.createElement('link');
                        hint.rel = 'prefetch'; hint.as = 'style'; hint.href = flowCss; hint.dataset.yatoonPrefetch = 'bookingFlow';
                        document.head.appendChild(hint);
                    }
                };
                const later = function () { if ('requestIdleCallback' in window) window.requestIdleCallback(warm, { timeout: 4000 }); else setTimeout(warm, 1500); };
                if (document.readyState === 'complete') later(); else window.addEventListener('load', later, { once: true });
            })(window._sbsFormInstance);
            // Initial empty guide state - hide if cart/service already loaded from session
            setTimeout(function() {
                const inst = window._sbsFormInstance;
                if (inst && (inst.bookingCart.length > 0 || inst.selectedService || inst.pendingServices.length > 0)) {
                    $('#sbs-sidebar-empty-guide').hide();
                    $('#sbs-booking-summary-panel').show();
                }
            }, 100);

            // -- Load "next available opening" for each service card ----------
            const $openingPlaceholders = $('.ybs-next-opening');
            if ($openingPlaceholders.length) {
                const svcIds = [];
                $openingPlaceholders.each(function() {
                    const id = parseInt($(this).data('svc-id'), 10);
                    if (id && svcIds.indexOf(id) === -1) svcIds.push(id);
                });
                if (svcIds.length) {
                    $.post(yatoonData.ajaxUrl || yatoonData.ajax_url, {
                        action: 'yatoon_get_next_openings',
                        nonce:  yatoonData.nonce,
                        service_ids: svcIds
                    }).done(function(resp) {
                        if (!resp || !resp.success || !resp.data || !resp.data.openings) {
                            $openingPlaceholders.hide();
                            return;
                        }
                        const openings = resp.data.openings;
                        $openingPlaceholders.each(function() {
                            const $el = $(this);
                            const id  = parseInt($el.data('svc-id'), 10);
                            const op  = openings[id];
                            if (!op || !op.label) {
                                $el.hide();
                                return;
                            }
                            $el.find('.ybs-next-opening-text').text(op.label);
                            if (op.urgent) $el.addClass('is-urgent');
                            $el.addClass('is-loaded');
                        });
                    }).fail(function() {
                        $openingPlaceholders.hide();
                    });
                }
            }

            $(document).on('click', '.sbs-popular-pick[data-scroll-service]', function(e) {
                e.preventDefault();
                const serviceId = parseInt($(this).data('scroll-service'), 10);
                if (!serviceId || serviceId < 0) return;
                const $target = $('.sbs-service-item[data-service-id="' + serviceId + '"]').first();
                if (!$target.length) return;
                if ($target.hasClass('sbs-search-hidden')) {
                    $('#sbs-service-search').val('').trigger('input');
                }
                const $cat = $target.prevAll('.sbs-category-title').first();
                if ($cat.length) {
                    const catId = ($cat.attr('id') || '').replace(/^cat-/, '');
                    if (catId) {
                        $('.sbs-cat-tab, .sbs-cat-dropdown-item').removeClass('active');
                        $('.sbs-cat-tab[data-cat="' + catId + '"], .sbs-cat-dropdown-item[data-cat="' + catId + '"]').addClass('active');
                    }
                }
                // Reuse validation, duplicate checks and option loading from the service card.
                $target.trigger('click');
            });

            $(document).on('click', '.sbs-date-shortcut', function() {
                const inst = window._sbsFormInstance;
                if (!inst) return;
                const offset = parseInt($(this).data('offset'), 10) || 0;
                const d = ysSiteNow();
                d.setDate(d.getDate() + offset);
                d.setHours(0, 0, 0, 0);
                const y = d.getFullYear();
                const m = String(d.getMonth() + 1).padStart(2, '0');
                const day = String(d.getDate()).padStart(2, '0');
                const dateStr = y + '-' + m + '-' + day;
                $('.sbs-view-toggle[data-view="week"]').trigger('click');
                if (inst._weekStart) {
                    const weekStart = new Date(d);
                    weekStart.setDate(d.getDate() - d.getDay());
                    inst._weekStart = weekStart;
                    if (inst._renderWeekView) inst._renderWeekView();
                }
                $('.sbs-day-button').removeClass('selected').attr('aria-pressed', 'false');
                const $day = $('.sbs-day-button[data-date="' + dateStr + '"]').first();
                if ($day.length && !$day.hasClass('disabled')) {
                    $day.addClass('selected').attr('aria-pressed', 'true');
                    inst.loadAvailableTimes(dateStr, true);
                } else {
                    inst.loadAvailableTimes(dateStr, true);
                }
                $('.sbs-date-shortcut').removeClass('active');
                $(this).addClass('active');
            });
        }

        // -- US Phone validation handlers (functions are defined at IIFE scope above) --

        // Validate on blur
        $(document).on('blur', '#sbs-customer-phone, #sbs-phone-display', function() {
            const val = $(this).val().trim();
            if (!val) { showPhoneError(''); return; }
            const phoneMode = (typeof yatoonData !== 'undefined' && yatoonData.phoneMode) ? yatoonData.phoneMode : 'us_only';
            showPhoneError(validateBookingPhone($('#sbs-customer-phone').val() || val));
        });

        // Clear error while typing
        $(document).on('input', '#sbs-customer-phone, #sbs-phone-display', function() {
            showPhoneError('');
            $(this).css('border-color', '');
        });

        // -- 4.6.2: live per-field validation for step 5 name + email ---------
        //
        // Until now the only checkout validation was form.checkValidity() /
        // reportValidity() at submit time, so a mistyped email was discovered
        // after the customer pressed Confirm -- a native bubble, on a form they
        // had already mentally finished. Validating on blur surfaces it while
        // they are still in that field.
        //
        // Deliberately mirrors the existing phone behaviour: an EMPTY field is
        // never flagged on blur. Flagging empties would fire "Please enter your
        // name" the instant the customer tabs past name toward email, which
        // reads as the form scolding them for something they were about to do.
        // Required-but-empty is still caught by the native check at submit.
        $(document).on('blur', '#sbs-customer-name', function() {
            const val = $(this).val().trim();
            if (!val) { showFieldError('sbs-customer-name', ''); return; }
            showFieldError('sbs-customer-name', validateCustomerName(val));
        });
        $(document).on('input', '#sbs-customer-name', function() {
            showFieldError('sbs-customer-name', '');
        });

        $(document).on('blur', '#sbs-customer-email', function() {
            const val = $(this).val().trim();
            if (!val) { showFieldError('sbs-customer-email', ''); return; }
            showFieldError('sbs-customer-email', validateCustomerEmail(val));
        });
        $(document).on('input', '#sbs-customer-email', function() {
            showFieldError('sbs-customer-email', '');
        });


        // Keep native validation and focus, with a persistent message beside
        // the field for touch and assistive-technology users.
        document.addEventListener('invalid', function(event) {
            const input = event.target;
            if (!input.id || !input.closest || !input.closest('#sbs-customer-form')) return;
            if (['checkbox','radio','hidden'].includes(input.type)) return;
            let message = __('Please complete this field.');
            if (input.id === 'sbs-customer-name') message = validateCustomerName(input.value) || message;
            else if (input.id === 'sbs-customer-email') message = validateCustomerEmail(input.value) || message;
            else if (input.id === 'sbs-customer-phone') message = validateBookingPhone(input.value) || message;
            showFieldError(input.id, message);
        }, true);
        $(document).on('input change', '#sbs-customer-form input, #sbs-customer-form select, #sbs-customer-form textarea', function() {
            if (this.id && this.getAttribute('aria-invalid') === 'true') showFieldError(this.id, '');
        });

        // -- Tip preset buttons -----------------------------------------------
        $(document).on('click', '.sbs-tip-btn', function() {
            $('.sbs-tip-btn').removeClass('active');
            $(this).addClass('active');
            const pct = $(this).data('pct');
            if (pct === 'custom') {
                $('#sbs-tip-custom-wrap').show();
                $('#sbs-tip-amount').val($('#sbs-tip-custom-amount').val() || 0);
                $('#sbs-tip-display').hide();
            } else if (pct === 0 || pct === '0') {
                $('#sbs-tip-custom-wrap').hide();
                $('#sbs-tip-amount').val(0);
                $('#sbs-tip-display').hide();
            } else {
                $('#sbs-tip-custom-wrap').hide();
                // Calculate tip from current cart total
                const inst = window._sbsFormInstance;
                let subtotal = 0;
                if (inst) {
                    (inst.bookingCart || []).forEach(function(item) { subtotal += inst.getItemPrice(item); });
                    if (!subtotal && inst.selectedService) subtotal = inst.selectedService.price || 0;
                }
                const tip = Math.round(subtotal * parseInt(pct) / 100 * 100) / 100;
                $('#sbs-tip-amount').val(tip);
                $('#sbs-tip-display').text(__('Tip:') + ' ' + ysFormatMoney(tip)).show();
            }
            const inst = window._sbsFormInstance;
            if (inst && inst.currentStep === 5) inst.updateSummaryForCheckout();
        });

        $(document).on('input', '#sbs-tip-custom-amount', function() {
            const val = parseFloat($(this).val()) || 0;
            $('#sbs-tip-amount').val(val);
            if (val > 0) {
                $('#sbs-tip-display').text(__('Tip:') + ' ' + ysFormatMoney(val)).show();
            } else {
                $('#sbs-tip-display').hide();
            }
            const inst = window._sbsFormInstance;
            if (inst && inst.currentStep === 5) inst.updateSummaryForCheckout();
        });
        
        // "Go to next available" button - auto-triggered or manual click
        $(document).on('click', '.sbs-try-next-date', function(e) {
            e.preventDefault();
            const self = window._sbsFormInstance;
            if (self) self._findAndGoNextAvailable($(this));
        });
        
        // Send customers to the inline staff selector in the appointment summary.
        $(document).on('click', '.sbs-try-other-staff, .sbs-availability-choose-staff', function(e) {
            e.preventDefault();
            const self = window._sbsFormInstance;
            if (!self) return;
            const $details = $('#sbs-pending-services-banner details').first();
            if ($details.length) $details.prop('open', true);
            const $staffSelects = $('#sbs-pending-services-banner .sbs-inline-staff-sel:visible');
            let $staffSelect = $staffSelects.filter(function() { return parseInt(this.value, 10) !== 0; }).first();
            if (!$staffSelect.length) $staffSelect = $staffSelects.first();
            if ($staffSelect.length) {
                const select = $staffSelect[0];
                select.scrollIntoView({ behavior: 'smooth', block: 'center' });
                $staffSelect.addClass('sbs-staff-select-highlight');
                window.setTimeout(function() {
                    select.focus({ preventScroll: true });
                    if (typeof select.showPicker === 'function') {
                        try { select.showPicker(); } catch (error) { /* Focus still highlights the selector. */ }
                    }
                }, 250);
                window.setTimeout(function() { $staffSelect.removeClass('sbs-staff-select-highlight'); }, 2200);
                return;
            }
            // Keep the original route for flows without an inline staff selector.
            self.selectedStaff = null;
            self.selectedDateTime = null;
            self.updateSummary();
            self.goToStep(3);
            self.loadAvailableStaff();
        });

        $(document).on('click', '.sbs-text-us-inline', function(e) {
            e.preventDefault();
            const $modal = $('#sbs-text-us-modal');
            if (!$modal.length) {
                // No message form on this page; the chat window (when on) handles it.
                if ($('#yatoon-concierge-launcher').length) {
                    $('#yatoon-concierge-launcher').trigger('click');
                } else {
                    $(this).remove();
                }
                return;
            }
            // The corner button is optional now; open the message form directly when it is absent
            // or when its click did not open it.
            if ($('#sbs-text-us-btn').length) {
                $('#sbs-text-us-btn').trigger('click');
            }
            if (!$modal.hasClass('open')) {
                $modal.prop('hidden', false).attr('aria-hidden', 'false').addClass('open');
                $('#sbs-text-us-form').show();
                $('#sbs-text-success').hide();
            }
        });
        // Waitlist button
        function closeWaitlistModal() {
            const instance = window._sbsFormInstance;
            $('#sbs-waitlist-modal').fadeOut(200, function() {
                if (instance && instance._waitlistModalRelease) {
                    const release = instance._waitlistModalRelease;
                    instance._waitlistModalRelease = null;
                    release();
                }
            });
        }
        function updateWaitlistStaffChoice(input) {
            const selected = $(input).is(':checked');
            $('#waitlist-staff-' + input.value).toggle(selected).find('select, input').prop('disabled', !selected);
        }
        $(document).on('click', '.sbs-join-waitlist', function() {
            $('#sbs-waitlist-form')[0].reset();
            $('.waitlist-service-label').removeClass('is-selected');
            $('.waitlist-time-label').removeClass('is-selected');
            $('.waitlist-time-label input:checked').closest('.waitlist-time-label').addClass('is-selected');
            const instance = window._sbsFormInstance;
            const staffByService = new Map();
            (instance && Array.isArray(instance.pendingServices) ? instance.pendingServices : []).forEach(item => {
                if (item && item.service && item.staff) staffByService.set(String(item.service.id), String(item.staff.id || 0));
            });
            if (instance && instance.selectedService && instance.selectedStaff) {
                staffByService.set(String(instance.selectedService.id), String(instance.selectedStaff.id || 0));
            }
            const selectedIds = new Set((instance && Array.isArray(instance.pendingServices) ? instance.pendingServices : [])
                .map(item => item && item.service ? String(item.service.id) : '')
                .filter(Boolean));
            if (instance && instance.selectedService && instance.selectedService.id) {
                selectedIds.add(String(instance.selectedService.id));
            }
            if (!selectedIds.size && $('#sbs-selected-service-id').val()) {
                selectedIds.add(String($('#sbs-selected-service-id').val()));
            }
            $('#waitlist-service-checkboxes input.waitlist-svc-chk').each(function() {
                if (selectedIds.has(String(this.value))) {
                    $(this).prop('checked', true).closest('.waitlist-service-label').addClass('is-selected');
                }
                const $staff = $('#waitlist-staff-select-' + this.value);
                const preference = staffByService.get(String(this.value));
                if ($staff.is('select') && preference !== undefined && $staff.find('option').toArray().some(option => option.value === preference)) {
                    $staff.val(preference);
                }
                updateWaitlistStaffChoice(this);
            });
            const currentDate = $('.sbs-day-button.selected').data('date') || '';
            if (currentDate) $('#waitlist-date').val(currentDate);
            $('#sbs-waitlist-form').show();
            $('#sbs-waitlist-success').hide();
            const $modal = $('#sbs-waitlist-modal').fadeIn(200);
            if (instance) {
                if (instance._waitlistModalRelease) instance._waitlistModalRelease();
                instance._waitlistModalRelease = ysFocusTrap($modal, closeWaitlistModal);
            }
        });
        
        $(document).on('change', '.waitlist-svc-chk', function() {
            const $label = $(this).closest('.waitlist-service-label');
            $label.toggleClass('is-selected', $(this).is(':checked'));
            updateWaitlistStaffChoice(this);
        });
        $(document).on('change', '.waitlist-time-label input[type="radio"]', function() {
            $('.waitlist-time-label').removeClass('is-selected');
            $(this).closest('.waitlist-time-label').addClass('is-selected');
        });
        $(document).on('click', '#sbs-waitlist-modal .sbs-text-modal-close, #sbs-waitlist-modal', function(e) {
            if (e.target === this) closeWaitlistModal();
        });
        $(document).on('submit', '#sbs-waitlist-form', function(e) {
            e.preventDefault();
            const checkedServices = $('.waitlist-svc-chk:checked');
            if (checkedServices.length === 0) {
                $('#waitlist-service-checkboxes').css('border','1.5px solid #ef4444');
                setTimeout(function(){ $('#waitlist-service-checkboxes').css('border',''); }, 2000);
                if (window._sbsFormInstance) window._sbsFormInstance._showToast(__('Please select at least one service.'), 'error');
                return;
            }
            const $btn = $(this).find('button[type="submit"]');
            const origText = $btn.text();
            $btn.prop('disabled', true).text(__('Submitting...'));
            const waitlistOptions = {};
            const instance = window._sbsFormInstance;
            if (instance) {
                const rows = instance.pendingServices.length ? instance.pendingServices : [{ service: instance.selectedService, options: instance.selectedOptions || [] }];
                rows.forEach(row => { if (row.service && row.options && row.options.length && checkedServices.toArray().some(input => String(input.value) === String(row.service.id))) waitlistOptions[row.service.id] = (row.options || []).map(option => option.id); });
            }
            $.ajax({
                url:  yatoonData.ajax_url,
                type: 'POST',
                data: $(this).serialize() + '&selected_options_json=' + encodeURIComponent(JSON.stringify(waitlistOptions)) + '&action=yatoon_join_waitlist&nonce=' + yatoonData.nonce,
                success: function(response) {
                    $btn.prop('disabled', false).text(origText);
                    if (response.success) {
                        $('#sbs-waitlist-form').hide();
                        $('#sbs-waitlist-success').fadeIn(200);
                        setTimeout(closeWaitlistModal, 3500);
                    } else {
                        if (window._sbsFormInstance) window._sbsFormInstance._showToast(response.data.message || __('Failed to join waitlist. Please try again.'), 'error');
                    }
                },
                error: function() {
                    $btn.prop('disabled', false).text(origText);
                    if (window._sbsFormInstance) window._sbsFormInstance._showToast(__('Network error. Please try again.'), 'error');
                }
            });
        });
    });


    /* -- 2.3.0 Appointment type selector --------------------------- */
    /* Hide Group card if max guests = 0 */
    $(document).ready(function () {
        // Use yatoonData.maxGuestsTogether (set via wp_localize_script) as the
        // authoritative value - avoids get_option cache issues on some hosts.
        var maxG = (typeof yatoonData !== 'undefined' && yatoonData.maxGuestsTogether)
            ? parseInt(yatoonData.maxGuestsTogether, 10)
            : parseInt($('#sbs-appt-type-wrap').data('max-guests') || 0, 10);

        if (maxG <= 0) {
            $('#sbs-appt-group').hide();
            $('#sbs-appt-type-wrap').hide();
        } else if (parseInt($('#sbs-appt-type-wrap').attr('data-max-guests') || 0, 10) !== maxG) {
            // 4.9.1: only rewrite when the server-rendered (translated)
            // subtitle was printed for a different limit.
            var guestWord = maxG === 1
                ? '1 guest'
                : 'up to ' + maxG + ' guests';
            $('#sbs-appt-group-sub').text('Add ' + guestWord + '; everyone starts together');
            // Also update the data attribute so the rest of the JS stays consistent
            $('#sbs-appt-type-wrap').data('max-guests', maxG);
        }
    });

    $(document).on('click', '.sbs-appt-type-card', function () {
        var type = $(this).data('type');
        $('.sbs-appt-type-card').removeClass('active');
        $('.sbs-appt-type-card').attr('aria-pressed', 'false');
        $(this).addClass('active');
        $(this).attr('aria-pressed', 'true');

        var $hint = $('#sbs-appt-group-hint');
        if (type === 'group') {
            $hint.slideDown(180);
            // Store intent so the first ADD triggers _addGuestTogether after adding own service
            window._sbsGroupIntent = true;
        } else {
            $hint.slideUp(180);
            window._sbsGroupIntent = false;
        }
        if (window._sbsFormInstance) window._sbsFormInstance._saveSession();
    });

    // A saved subscription belongs to the verified contact, not to another
    // address a customer may enter for this appointment. No public lookup.
    $(function () {
        function normalizeMarketingContact(channel, value) {
            const contact = String(value || '').trim();
            if (channel === 'email') return contact.toLowerCase();
            const digits = contact.replace(/\D/g, '');
            return digits.length === 11 && digits[0] === '1' ? digits.slice(1) : digits;
        }
        function syncMarketingSubscriptions() {
            $('.sbs-marketing-channel[data-subscribed-contact]').each(function () {
                const $channel = $(this);
                const type = $channel.attr('data-marketing-channel');
                const saved = normalizeMarketingContact(type, $channel.attr('data-subscribed-contact'));
                if (!saved) return;
                const current = normalizeMarketingContact(type, $(type === 'email' ? '#sbs-customer-email' : '#sbs-customer-phone').val());
                const subscribed = saved === current;
                $channel.find('.sbs-marketing-subscribed').prop('hidden', !subscribed);
                $channel.find('.sbs-marketing-optin-row').prop('hidden', subscribed);
                if (subscribed || $channel.data('last-contact') !== current) {
                    $channel.find('input[type="checkbox"]').prop('checked', false);
                }
                $channel.data('last-contact', current);
            });
        }
        syncMarketingSubscriptions();
        $(document).on('input change countrychange', '#sbs-customer-email, #sbs-customer-phone', syncMarketingSubscriptions);
    });

    /* Group intent is now handled inline inside the time-slot click handler (addToCart path).
       No separate listener needed here - the old .sbs-book-btn listener was firing too early
       (before the user had finished selecting staff/time for themselves), causing a reset. */


})(jQuery);
})();

(function () {
    'use strict';
    var queued = false;
    function mark() {
        queued = false;
        var step = document.querySelector('.sbs-booking-container .sbs-form-step.sbs-step-1');
        if (!step || !step.parentNode) { return; }
        var old = step.parentNode.querySelectorAll('.sbs-flow-prev');
        for (var i = 0; i < old.length; i++) { old[i].classList.remove('sbs-flow-prev'); }
        var prev = step.previousElementSibling;
        while (prev) {
            var cs = window.getComputedStyle(prev);
            if (cs.display !== 'none' && cs.position !== 'absolute' && cs.position !== 'fixed' && prev.offsetHeight > 0) { break; }
            prev = prev.previousElementSibling;
        }
        if (prev) { prev.classList.add('sbs-flow-prev'); }
    }
    function queue() {
        if (queued) { return; }
        queued = true;
        window.requestAnimationFrame(mark);
    }
    if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', queue); } else { queue(); }
    window.addEventListener('load', queue);
    window.addEventListener('resize', queue);
})();
