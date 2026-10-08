/* Checkout submission: loaded on first submit. */
(function(window,$) {
'use strict';
const __=window.wp?.i18n?.__ ? t=>window.wp.i18n.__(t,'yatoon-booking-system') : t=>t;
const {ysSiteNow,ysSiteOffsetMin,ysFormatMoney,ysPriceVaries,ysMoneyFrom,ysCalcDeposit,validateBookingPhone,validateUSPhone,showFieldError,showPhoneError,validateCustomerName,validateCustomerEmail,ysFocusTrap}=window.YatoonBookingHelpers;
class CheckoutMethods {
        submitBooking() {
            const self = this;
            if (this._handleBookingRecoveryAttempt()) return;
            if (this._paymentsConfigured() && typeof this._ensurePaymentSdk !== 'function') {
                if (this._submissionChunkPromise) return;
                const $submitButtons = $('.sbs-btn-submit').prop('disabled', true).text(__('Loading secure payment...'));
                this._submissionChunkPromise = this._loadFeatureChunk('payments')
                    .then(function() {
                        self._submissionChunkPromise = null;
                        $submitButtons.prop('disabled', false);
                        self._applyConfirmBtn();
                        self.submitBooking();
                    })
                    .catch(function(error) {
                        self._submissionChunkPromise = null;
                        $submitButtons.prop('disabled', false);
                        self._applyConfirmBtn();
                        self._showToast(error.message || __('The secure payment component could not be loaded.'), 'error');
                    });
                return;
            }
            if (this._isSubmitting) {
                return;
            }
            if (this.designUploadInProgress) {
                this._showToast(__('Please wait for the reference photo to finish uploading.'), 'info');
                return;
            }

            // -- Turnstile: run the invisible check right now, at the moment of
            // submission, so the token is always fresh and never blocked by a
            // hidden step container. Runs once per submit attempt.
            if (!this._paymentsConfigured() && (!this._turnstileTokenFetched || Date.now() > (this._turnstileTokenExpires || 0)) && typeof window.yatoonGetTurnstileToken === 'function') {
                this._turnstileTokenFetched = true;
                window.yatoonGetTurnstileToken().then(function(token) {
                    window.yatoonTurnstileToken = token;
                    self._turnstileTokenFetched = true;
                    self._turnstileTokenExpires = Date.now() + 90000;
                    self.submitBooking();
                }).catch(function () {
                    self._turnstileTokenFetched = false;
                    self._turnstileTokenExpires = 0;
                    self._showToast(__('Verification could not finish. Please try again.'), 'error');
                    self.restoreSubmitButtons();
                });
                return;
            }

            // -- OTP Verification Gate ----------------------------------------
            const otpSection   = document.getElementById('sbs-otp-section');
            const verifyEmail  = (typeof yatoonData !== 'undefined') && yatoonData.verifyEmailOtp === '1';
            const verifySms    = (typeof yatoonData !== 'undefined') && yatoonData.verifySmsOtp   === '1';
            if (otpSection && (verifyEmail || verifySms)) {
                const email  = (document.getElementById('sbs-customer-email') || {}).value || '';
                const phone  = (document.getElementById('sbs-customer-phone') || {}).value || '';
                const contactKey = email.trim() + '|' + phone.trim();
                // A code is tied to the contact details it was sent to. If the
                // customer edits email/phone while the OTP panel is open (or
                // after verification), invalidate the old state and require a
                // fresh code instead of submitting with a stale receipt.
                if (otpSection.dataset.sentContact && otpSection.dataset.sentContact !== contactKey) {
                    otpSection.dataset.sent = '';
                    otpSection.dataset.sentContact = '';
                }
                const alreadyVerified = otpSection.dataset.verified === '1'
                    && otpSection.dataset.verifiedContact === contactKey;
                if (otpSection.dataset.verified === '1' && !alreadyVerified) {
                    otpSection.dataset.verified = '';
                    otpSection.dataset.verifiedKey = '';
                }
                if (!alreadyVerified) {
                    const name   = (document.getElementById('sbs-customer-name')  || {}).value || '';
                    const channel = verifySms ? 'sms' : 'email';
                    otpSection.style.display = 'block';
                    document.getElementById('sbs-otp-prompt').textContent =
                        channel === 'sms'
                        ? __('We are sending a verification code to your phone. Please enter it below.')
                        : __('We are sending a verification code to') + ' ' + email + '. ' + __('Please enter it below.');
                    // Send OTP automatically if not yet sent
                    if (!otpSection.dataset.sent) {
                        otpSection.dataset.sent = '1';
                        otpSection.dataset.sentContact = contactKey;
                        const msg = document.getElementById('sbs-otp-msg');
                        const resend = document.getElementById('sbs-otp-resend-btn');
                        if (msg) {
                            msg.textContent = __('Sending verification code...');
                            msg.style.color = '';
                        }
                        if (resend) resend.disabled = true;
                        jQuery.post(yatoonData.ajaxUrl, {
                            action:'yatoon_send_otp', nonce: yatoonData.nonce,
                            channel, email, phone, name
                        }, function(resp) {
                            const sentOk = !!(resp && resp.success);
                            if(msg) msg.textContent = sentOk ? (resp.data && resp.data.message ? resp.data.message : __('Verification code sent.')) : (resp && resp.data && resp.data.message ? resp.data.message : __('Failed to send code.'));
                            if(resend) resend.style.display = '';
                            if(resend) resend.disabled = false;
                            if (!sentOk) {
                                otpSection.dataset.sent = '';
                                otpSection.dataset.sentContact = '';
                                if (msg) msg.style.color = '#dc2626';
                            }
                        }).fail(function() {
                            otpSection.dataset.sent = '';
                            otpSection.dataset.sentContact = '';
                            if (msg) {
                                msg.textContent = __('Could not send the verification code. Please try again.');
                                msg.style.color = '#dc2626';
                            }
                            if (resend) {
                                resend.style.display = '';
                                resend.disabled = false;
                            }
                        });
                    }
                    // Verify button handler (one-time bind via data flag)
                    const verifyBtn = document.getElementById('sbs-otp-verify-btn');
                    if(verifyBtn && !verifyBtn.dataset.bound) {
                        verifyBtn.dataset.bound = '1';
                        verifyBtn.addEventListener('click', function() {
                            const code = (document.getElementById('sbs-otp-input') || {}).value || '';
                            const msgEl = document.getElementById('sbs-otp-msg');
                            const currentEmail = (document.getElementById('sbs-customer-email') || {}).value || '';
                            const currentPhone = (document.getElementById('sbs-customer-phone') || {}).value || '';
                            const currentContactKey = currentEmail.trim() + '|' + currentPhone.trim();
                            if (!code.trim()) {
                                if (msgEl) {
                                    msgEl.textContent = __('Enter the verification code first.');
                                    msgEl.style.color = '#dc2626';
                                }
                                return;
                            }
                            verifyBtn.disabled = true;
                            verifyBtn.dataset.pending = '1';
                            if (msgEl) {
                                msgEl.textContent = __('Verifying...');
                                msgEl.style.color = '';
                            }
                            jQuery.post(yatoonData.ajaxUrl, {
                                action:'yatoon_verify_otp', nonce: yatoonData.nonce,
                                channel, email: currentEmail, phone: currentPhone, code
                            }, function(resp) {
                                if(resp.success) {
                                    otpSection.dataset.verified = '1';
                                    otpSection.dataset.verifiedKey = resp.data && resp.data.verified_key ? resp.data.verified_key : '';
                                    otpSection.dataset.verifiedContact = currentContactKey;
                                    otpSection.style.display = 'none';
                                    self.submitBooking(); // re-trigger now verified
                                } else {
                                    if(msgEl) msgEl.textContent = resp.data && resp.data.message ? resp.data.message : __('Incorrect code.');
                                    if(msgEl) msgEl.style.color = '#dc2626';
                                    verifyBtn.disabled = false;
                                    verifyBtn.dataset.pending = '';
                                }
                            }).fail(function() {
                                if (msgEl) {
                                    msgEl.textContent = __('Could not verify the code. Please try again.');
                                    msgEl.style.color = '#dc2626';
                                }
                                verifyBtn.disabled = false;
                                verifyBtn.dataset.pending = '';
                            });
                        });
                    }
                    // Resend handler
                    const resendBtn = document.getElementById('sbs-otp-resend-btn');
                    if(resendBtn && !resendBtn.dataset.bound) {
                        resendBtn.dataset.bound = '1';
                        resendBtn.addEventListener('click', function() {
                            if (resendBtn.disabled) return;
                            otpSection.dataset.sent = '';
                            otpSection.dataset.sentContact = '';
                            otpSection.dataset.verified = '';
                            otpSection.dataset.verifiedKey = '';
                            otpSection.dataset.verifiedContact = '';
                            const msgEl = document.getElementById('sbs-otp-msg');
                            if(msgEl) msgEl.textContent = '';
                            self.submitBooking();
                        });
                    }
                    return; // halt - wait for user to verify
                }
            }
            // -- End OTP Gate -------------------------------------------------

            this._isSubmitting = true;
            this._clearBookingRecovery();
            if (this.bookingCart.length === 0 && this.selectedDateTime && (this.pendingServices.length > 0 || this.selectedService)) {
                this.addToCart();
            }
            if (this.bookingCart.length === 0) {
                this._isSubmitting = false;
                this._showToast(__('Please add at least one service to your booking.'), 'error');
                return;
            }
            const submitBtn = $('.sbs-btn-submit');
            const cartNextBtn = $('#sbs-cart-next-btn');
            const sidebarNextBtn = $('#sbs-sidebar-next-btn');
            const origText  = submitBtn.text();
            const origCartText = cartNextBtn.text();
            const origSidebarText = sidebarNextBtn.text();
            const restoreSubmitButtons = () => {
                this._isSubmitting = false;
                this._turnstileTokenFetched = false;
                submitBtn.prop('disabled', false).text(origText);
                cartNextBtn.prop('disabled', false).removeClass('sbs-submitting').text(origCartText || __('Confirm Booking'));
                sidebarNextBtn.prop('disabled', false).removeClass('sbs-submitting').text(origSidebarText || __('Confirm Booking'));
                this._applyConfirmBtn();
                this._updateMobileCartBar();
            };
            submitBtn.prop('disabled', true).text(__('Confirming your booking...'));
            cartNextBtn.prop('disabled', true).addClass('sbs-submitting').text('CONFIRMING...');
            sidebarNextBtn.prop('disabled', true).addClass('sbs-submitting').text('CONFIRMING...');
            this._updateLegalBoxes();

            const customerInfo = {
                customer_name:  $('#sbs-customer-name').val(),
                customer_email: $('#sbs-customer-email').val(),
                  customer_phone: $('#sbs-customer-phone').val(),
                  client_timezone: Intl.DateTimeFormat().resolvedOptions().timeZone || '',
                  notes:          $('#sbs-customer-notes').val(),
                  coupon_code:    $('#sbs-coupon-code').length ? $('#sbs-coupon-code').val() : '',
                  consent_accepted: $('#sbs-consent-accepted').length ? ($('#sbs-consent-accepted').is(':checked') ? 1 : 0) : 0,
                consent_signature: $('#sbs-consent-signature').length ? $('#sbs-consent-signature').val() : '',
                policy_acknowledged: $('#sbs-policy-acknowledged').length ? ($('#sbs-policy-acknowledged').is(':checked') ? 1 : 0) : 0,
                tip_amount: parseFloat($('#sbs-tip-amount').val()) || 0,
                gift_card_code: $('#sbs-gift-card-code-confirmed').val() || '',
                custom_fields: (function() {
                    const cf = {};
                    $('[name^="cf["]').each(function() {
                        const key = $(this).attr('name').replace(/^cf\[|\]$/g,'');
                        if ($(this).is(':checkbox')) { if ($(this).is(':checked')) cf[key] = $(this).val(); }
                        else if ($(this).is(':radio')) { if ($(this).is(':checked')) cf[key] = $(this).val(); }
                        else cf[key] = $(this).val();
                    });
                    return JSON.stringify(cf);
                })()
            };
            const guestContacts = this._collectGuestContacts();
            // -- Phone validation on submit ---------------------------------
            const phoneMode = (typeof yatoonData !== 'undefined' && yatoonData.phoneMode) ? yatoonData.phoneMode : 'us_only';
            if (customerInfo.customer_phone) {
                const phoneErr = validateBookingPhone(customerInfo.customer_phone);
                if (phoneErr) {
                    restoreSubmitButtons();
                    showPhoneError(phoneErr);
                    document.getElementById('sbs-customer-phone') && document.getElementById('sbs-customer-phone').scrollIntoView({ behavior: 'smooth', block: 'center' });
                    return;
                }
            }

            if (this._needsPolicyAck() && !customerInfo.policy_acknowledged) {
                restoreSubmitButtons();
                this._showToast(__('Please review and acknowledge the cancellation / no-show policy before booking.'), 'error');
                this._focusBookingValidation($('#sbs-policy-acknowledged'), $('.sbs-policy-box:visible').first());
                return;
            }

            if (this._needsConsent() && (!customerInfo.consent_accepted || !customerInfo.consent_signature.trim())) {
                restoreSubmitButtons();
                this._showToast(__('Please read and sign the consent form before booking.'), 'error');
                const $consentField = customerInfo.consent_accepted ? $('#sbs-consent-signature') : $('#sbs-consent-accepted');
                this._focusBookingValidation($consentField, $('.sbs-consent-box:visible').first());
                return;
            }

            // Each cart item = one appointment (may contain multiple services).
            // CRITICAL: Submit appointments SEQUENTIALLY (not in parallel) so that the
            // server-side staff-overlap check sees previously committed bookings.
            // Parallel submission causes a race condition where two bookings for the
            // same staff at the same time both pass the DB conflict check simultaneously.
            const cartItems = this.bookingCart.slice(); // snapshot; each visible cart item is one appointment
            const responses = [];
            // Keep the same server idempotency key when the customer reviews
            // and resubmits an unchanged appointment after a lost response.
            // Rotate it only when the requested services, staff or time change.
            const bookingFingerprint = JSON.stringify(cartItems.map(item => ({
                start: item.dateTime && item.dateTime.start_at,
                guest: item.guestLabel || 'Me',
                services: (item.services || [{ service: item.service, options: item.options, staff: item.staff }]).map(s => ({
                    service: s.service && s.service.id,
                    options: (s.options || []).map(o => o.id),
                    staff: s.staff && s.staff.id || 0,
                    guest: s.guestLabel || item.guestLabel || 'Me'
                }))
            })));
            const bookingReference = this._newBookingReference(bookingFingerprint);
            const ajaxUrl = (typeof yatoonData !== 'undefined' && (yatoonData.ajax_url || yatoonData.ajaxUrl))
                ? (yatoonData.ajax_url || yatoonData.ajaxUrl)
                : '';
            if (!ajaxUrl) {
                restoreSubmitButtons();
                this._showToast(__('Booking could not start because the WordPress AJAX URL is missing. Please refresh and try again.'), 'error');
                return;
            }
            if (!cartItems.length) {
                restoreSubmitButtons();
                this._showToast(__('Please choose a service and time before confirming.'), 'error');
                return;
            }

            const hasGroupedCartItem = cartItems.some(item => item && item.services && item.services.length > 1);
            const submissionGroupId = (cartItems.length > 1 || hasGroupedCartItem)
                ? ('yatoon-' + bookingReference)
                : '';
            let uploadedDesignAttachmentId = this.designUploadAttachmentId || 0;
            let uploadedDesignToken = this.designUploadToken || '';

            const submitNext = (idx) => {
                if (idx >= cartItems.length) {
                    // All done
                    const allOk = responses.every(r => r && r.success);
                    if (allOk) {
                        const wooCheckout = responses.find(r => r && r.success && r.data && r.data.woocommerce_checkout_url);
                        if (wooCheckout && wooCheckout.data.woocommerce_checkout_url) {
                            this.bookingConfirmed = true;
                            this._clearSession();
                            window.location.assign(wooCheckout.data.woocommerce_checkout_url);
                            return;
                        }
                        this.bookingConfirmed = true;
                        $('.sbs-form-step').removeClass('active');
                        $('.sbs-step-success').show();
                        this._updateStepAccordion();
                        this._markBookingFlowComplete();
                        $('#sbs-success-count').text(cartItems.length);
                        const _isPlural = cartItems.length !== 1;
                        $('#sbs-success-booking-word').text(_isPlural ? __('Bookings') : __('Booking'));
                        $('#sbs-success-email-word').text(_isPlural ? 'emails' : 'email');
                        $('#sbs-success-have-word').text(_isPlural ? 'have' : 'has');
                        const confirmedItems = this._confirmedBookingItems(cartItems, responses);
                        this._renderSuccessBookingSummary(confirmedItems);
                        const manageResponses = responses.filter(r => r && r.success && r.data && r.data.manage_url && String(r.data.manage_url).length);
                        const firstManageUrl = manageResponses.length && manageResponses[0].data ? manageResponses[0].data.manage_url : '';
                        const firstCalendarResponse = responses.find(r => r && r.success && r.data && r.data.calendar_url && String(r.data.calendar_url).length);
                        const firstCalendarUrl = firstCalendarResponse && firstCalendarResponse.data ? firstCalendarResponse.data.calendar_url : '';
                        const portalUrl = yatoonData.portalUrl || '';
                        const portalLabel = yatoonData.portalLabel || __('My Appointments');
                        const $successActions = $('#sbs-success-actions').empty();

                        $('<div/>', {
                            class: 'sbs-success-action-note',
                            text: yatoonData.successNote || __('Your appointment is booked. Save this page or use the manage link below if you need to change services, reschedule, or cancel.')
                        }).appendTo($successActions);

                        if (firstManageUrl && manageResponses.length === 1) {
                            // Single booking: one clear action button
                            $('<a/>', {
                                class: 'sbs-success-action-link primary',
                                href: firstManageUrl,
                                target: '_blank',
                                rel: 'noopener',
                                text: (typeof yatoonData !== 'undefined' && yatoonData.isPro) ? __('Change services, reschedule, or cancel') : __('Reschedule or cancel')
                            }).appendTo($successActions);
                        }
                        if (manageResponses.length > 1) {
                            const $manageList = $('<div/>', { class: 'sbs-success-manage-list' }).appendTo($successActions);
                            const hasGuestLabels = cartItems.some(item => item.guestLabel && item.guestLabel !== 'Me');
                            manageResponses.forEach((r, i) => {
                                const matchingItem = cartItems[i];
                                const guestLabel = (matchingItem && matchingItem.guestLabel && matchingItem.guestLabel !== 'Me') ? matchingItem.guestLabel : null;
                                let btnText;
                                if (guestLabel) {
                                    // Guest group booking: label by guest name
                                    btnText = __('Change or cancel for') + ' ' + guestLabel;
                                } else if (hasGuestLabels) {
                                    // Mixed: some guests, this one is "Me"
                                    btnText = __('Change or cancel my appointment');
                                } else {
                                    // Multi-service same person: label by service name
                                    const svcName = (r.data && r.data.service_name) ? r.data.service_name : (__('Appointment') + ' ' + (i + 1));
                                    btnText = __('Change or cancel:') + ' ' + svcName;
                                }
                                $('<a/>', {
                                    class: 'sbs-success-action-link compact',
                                    href: r.data.manage_url,
                                    target: '_blank',
                                    rel: 'noopener',
                                    text: btnText
                                }).appendTo($manageList);
                            });
                        }
                        if (firstCalendarUrl && !$('#sbs-success-cal-row').length) {
                            $('<a/>', {
                                class: 'sbs-success-action-link',
                                href: firstCalendarUrl,
                                text: __('Add to calendar')
                            }).appendTo($successActions);
                        }
                        if (portalUrl) {
                            $('<a/>', {
                                class: 'sbs-success-action-link',
                                href: portalUrl,
                                text: portalLabel
                            }).appendTo($successActions);
                        }
                        $('<button/>', {
                            type: 'button',
                            class: 'sbs-success-action-link sbs-success-book-again' + (!firstManageUrl ? ' primary' : ''),
                            text: __('Book again')
                        }).appendTo($successActions);
                        $successActions.show();

                        // Google Calendar + ICS calendar buttons
                        if (firstCalendarUrl) {
                            $('#sbs-cal-ics').attr('href', firstCalendarUrl);
                            const firstBookingData = responses.find(r => r && r.success && r.data && (r.data.start_at || r.data.start_time));
                            const firstCartItem = confirmedItems[0] || null;
                            const fallbackStart = firstCartItem && firstCartItem.dateTime ? firstCartItem.dateTime.start_at : '';
                            const fallbackDuration = firstCartItem ? this._getItemVisitDuration(firstCartItem) : 0;
                            const fallbackStartDate = fallbackStart ? new Date(fallbackStart) : null;
                            const fallbackEnd = fallbackStartDate && !isNaN(fallbackStartDate.getTime()) && fallbackDuration
                                ? new Date(fallbackStartDate.getTime() + fallbackDuration * 60000).toISOString()
                                : '';
                            // The selected slot carries an RFC 3339 offset and
                            // is the authoritative instant. Prefer it to DB
                            // wall-clock strings returned by older endpoints.
                            // Convert BOTH boundaries to UTC; the previous fmt
                            // stripped the minus sign from -07:00 on start but
                            // used an ISO-Z fallback for end, producing an
                            // invalid mixed Google Calendar range.
                            const calendarStart = (firstBookingData && firstBookingData.data ? (firstBookingData.data.start_at || firstBookingData.data.start_time || '') : '') || fallbackStart;
                            const calendarEnd = (firstBookingData && firstBookingData.data ? (firstBookingData.data.end_at || firstBookingData.data.end_time || '') : '') || fallbackEnd;
                            if (calendarStart && calendarEnd) {
                                const googleUtcStamp = function(t) {
                                    const parsed = new Date(t);
                                    if (isNaN(parsed.getTime())) return '';
                                    return parsed.toISOString().replace(/[-:]/g, '').replace(/\.\d{3}Z$/, 'Z');
                                };
                                const firstServices = firstCartItem ? (firstCartItem.services || [{ service: firstCartItem.service }]) : [];
                                const serviceTitle = firstServices.map(entry => entry.service && entry.service.name).filter(Boolean).join(', ');
                                const gTitle = encodeURIComponent((yatoonData.businessName || __('Appointment')) + (serviceTitle ? ' - ' + serviceTitle : ''));
                                const gStart = encodeURIComponent(googleUtcStamp(calendarStart));
                                const gEnd   = encodeURIComponent(googleUtcStamp(calendarEnd));
                                const siteTz = encodeURIComponent((yatoonData && yatoonData.siteTimezone) ? yatoonData.siteTimezone : Intl.DateTimeFormat().resolvedOptions().timeZone);
                                if (gStart && gEnd) {
                                    $('#sbs-cal-google').attr('href', 'https://calendar.google.com/calendar/render?action=TEMPLATE&text=' + gTitle + '&dates=' + gStart + '/' + gEnd + '&ctz=' + siteTz);
                                } else {
                                    $('#sbs-cal-google').attr('href', firstCalendarUrl);
                                }
                            } else {
                                $('#sbs-cal-google').attr('href', firstCalendarUrl);
                            }
                            $('#sbs-success-cal-row').show();
                        }

                        // Rebooking nudge - fade in after a beat, hide if admin left text blank
                        if (yatoonData.rebookingNudgeText) {
                            $('#sbs-rebooking-nudge .sbs-rebooking-text').text(yatoonData.rebookingNudgeText);
                            $('#sbs-rebooking-nudge .sbs-rebooking-btn').text(yatoonData.rebookingNudgeBtn || __('Book next visit'));
                            setTimeout(function() { $('#sbs-rebooking-nudge').fadeIn(400); }, 1200);
                        }

                        // Recurring setup - show if Pro and first booking has token
                        const firstBookingData = responses.find(r => r && r.success && r.data && r.data.booking_id);
                        if (firstBookingData && firstBookingData.data.manage_token && $('#sbs-recurring-setup').length) {
                            const recurringBookingId = firstBookingData.data.booking_id;
                            const recurringToken     = firstBookingData.data.manage_token;
                            let selectedWeeks = 2;

                            setTimeout(function() { $('#sbs-recurring-setup').fadeIn(400); }, 2000);

                            // Frequency buttons
                            $(document).on('click', '.sbs-freq-btn', function() {
                                $('.sbs-freq-btn').removeClass('active');
                                $(this).addClass('active');
                                selectedWeeks = parseInt($(this).data('weeks'));
                            });

                            // Confirm button
                            $(document).on('click', '#sbs-recurring-confirm', function() {
                                const $btn = $(this).prop('disabled', true).text(__('Setting up...'));
                                const count = parseInt($('#sbs-recurring-count').val()) || 6;
                                $.post(ajaxurl, {
                                    action:          'yatoon_setup_recurring',
                                    nonce:           yatoonData.nonce,
                    yatoon_location_id: parseInt(yatoonData.locationId || 0,10),
                                    booking_id:      recurringBookingId,
                                    manage_token:    recurringToken,
                                    frequency_weeks: selectedWeeks,
                                    total_count:     count,
                                }, function(resp) {
                                    const $result = $('#sbs-recurring-result');
                                    if (resp.success) {
                                        $btn.text('Done');
                                        $result.removeClass('error').text(resp.data.message).show();
                                    } else {
                                        $btn.prop('disabled', false).text(__('Try again'));
                                        $result.addClass('error').text((resp.data && resp.data.message) || __('Could not set up recurring.')).show();
                                    }
                                }).fail(function() {
                                    $btn.prop('disabled', false).text(__('Try again'));
                                    $('#sbs-recurring-result').addClass('error').text(__('Network error. Please try again.')).show();
                                });
                            });
                        }
                        self.bookingCart     = [];
                        self.pendingServices = [];
                        self._clearSession();
                        self._clearBookingRecovery();
                        self._bookingAttemptReference = '';
                        self._bookingAttemptFingerprint = '';
                        self._giftCode = '';
                        self._giftSubmissionQuote = null;
                        $('#sbs-gift-card-code-confirmed').val('');
                        // Hide the mobile cart bar - booking is complete
                        self._hideMobileCartBar();
                        self._closeDrawer();
                        self._isSubmitting = false;
                        restoreSubmitButtons();
                        cartNextBtn.hide();
                        sidebarNextBtn.hide();
                    } else {
                        const failed  = responses.filter(r => !r || !r.success);
                        const errMsg  = failed.map(r => r && r.data && r.data.message ? r.data.message : '').filter(Boolean).join(' ');
                        const hint    = errMsg ? `\n\nDetails: ${errMsg}` : '';
                        const okCount = responses.length - failed.length;
                        self._showToast(`${okCount} booking(s) confirmed, but ${failed.length} failed. Please contact us.${hint}`, 'error');
                        const firstFailure = failed[0] && failed[0].data ? failed[0].data : {};
                        self._showBookingRecovery({
                            reference: firstFailure.reference || bookingReference,
                            failedIndex: okCount,
                            confirmedCount: okCount,
                            message: errMsg || __('One or more appointments were not confirmed.'),
                            safeToRetry: firstFailure.retry_safe === true
                        });
                        restoreSubmitButtons();
                    }
                    return;
                }

                const item     = cartItems[idx];
                const services = item.services || [{ service: item.service, options: item.options, staff: item.staff }];
                const staffMapRaw = item.dateTime && item.dateTime.staff_map ? item.dateTime.staff_map : null;
                const staffMap = (typeof staffMapRaw === 'string') ? (function() {
                    try { return JSON.parse(staffMapRaw); } catch(e) { return null; }
                })() : staffMapRaw;
                const remappedStaffMap = {};
                const remappedLocalStaffMap = {};
                services.forEach(function(s, newIdx) {
                    const originalIdx = (typeof s._originalIndex !== 'undefined') ? s._originalIndex : newIdx;
                    if (item.dateTime.local_staff_map && Number(item.dateTime.local_staff_map[originalIdx]) > 0) remappedLocalStaffMap[newIdx] = Number(item.dateTime.local_staff_map[originalIdx]);
                    if (staffMap && typeof staffMap[originalIdx] !== 'undefined') {
                        remappedStaffMap[newIdx] = staffMap[originalIdx];
                    }
                });
                const staffMapJson = Object.keys(remappedStaffMap).length
                    ? JSON.stringify(remappedStaffMap)
                    : (staffMapRaw ? (typeof staffMapRaw === 'string' ? staffMapRaw : JSON.stringify(staffMapRaw)) : '');
                const itemGuestLabel = item.guestLabel || (services[0] && services[0].guestLabel) || 'Me';
                const guestContact = guestContacts[itemGuestLabel] || {};
                let itemNotes = customerInfo.notes || '';
                if (itemGuestLabel !== 'Me') {
                    const guestBits = [`Guest: ${itemGuestLabel}`];
                    if (guestContact.name) guestBits.push(`Name: ${guestContact.name}`);
                    if (guestContact.phone) guestBits.push(`Phone: ${guestContact.phone}`);
                    itemNotes = `${itemNotes}${itemNotes ? '\n\n' : ''}${guestBits.join(' - ')}`;
                }

                // Each guest's services are sequential, while different guests
                // may run in parallel. Carry the actual segment start into the
                // server quote so time-window pricing matches the saved booking.
                const paymentGuestOffsets = {};
                const paymentStartMs = new Date(item.dateTime.start_at).getTime();
                const paymentServices = services.map(s => {
                    const guestLabel = s.guestLabel || item.guestLabel || 'Me';
                    const offset = paymentGuestOffsets[guestLabel] || 0;
                    const serviceStart = Number.isFinite(paymentStartMs)
                        ? new Date(paymentStartMs + offset * 60000).toISOString()
                        : item.dateTime.start_at;
                    paymentGuestOffsets[guestLabel] = offset + self._serviceDuration(s);
                    return {
                        service_id: s.service.id,
                        staff_id: s.staff ? s.staff.id : 0,
                        option_ids: s.options.map(o => o.id),
                        guest_label: guestLabel,
                        start_at: serviceStart,
                        design_attachment_id: parseInt(s.designAttachmentId || 0, 10) || 0,
                        design_upload_token: String(s.designUploadToken || '')
                    };
                });

                const payload = {
                    action:          'yatoon_create_booking',
                    nonce:           yatoonData.nonce,
                    client_reference: `${bookingReference}-${idx + 1}`,
                    start_at:        item.dateTime.start_at,
                    // staff_map: Square real-time staff assignment captured at Step 4.
                    // Key = service position index (0,1,2...), value = Square team_member_id.
                    // A preference only: PHP live-checks the complete assignment.
                    local_staff_map_json: JSON.stringify(remappedLocalStaffMap),
                    staff_map_json:  staffMapJson,
                    services_json:   JSON.stringify(paymentServices),
                    // Legacy single-service fields (fallback for PHP)
                    service_id:       services[0].service.id,
                    staff_id:         services[0].staff ? services[0].staff.id : 0,
                    selected_options: services[0].options.map(o => o.id),
                    notes:            itemNotes,
                    guest_label:      itemGuestLabel,
                    guest_name:       guestContact.name || '',
                    guest_phone:      guestContact.phone || '',
                    booking_group_id: submissionGroupId,
                    coupon_code:      customerInfo.coupon_code,
                    // Tip/gift/custom fields belong to the complete checkout,
                    // not to every cart request. Apply monetary adjustments
                    // once so grouped services and guest carts cannot double
                    // charge them.
                    tip_amount:       idx === 0 ? customerInfo.tip_amount : 0,
                    gift_card_code:   self._giftSubmissionQuote?.cart[idx]?.gift_card_amount > 0 ? (customerInfo.gift_card_code || self._giftCode) : '',
                    gift_card_amount: self._giftSubmissionQuote?.cart[idx]?.gift_card_amount || 0,
                    custom_fields:    customerInfo.custom_fields,
                    customer_name:    customerInfo.customer_name,
                    customer_email:   customerInfo.customer_email,
                    customer_phone:   customerInfo.customer_phone,
                    otp_channel:      ((typeof yatoonData !== 'undefined') && yatoonData.verifySmsOtp === '1') ? 'sms' : 'email',
                    otp_verified_key: (document.getElementById('sbs-otp-section') && document.getElementById('sbs-otp-section').dataset.verifiedKey) ? document.getElementById('sbs-otp-section').dataset.verifiedKey : '',
                    consent_accepted: customerInfo.consent_accepted,
                    consent_signature: customerInfo.consent_signature,
                    policy_acknowledged: customerInfo.policy_acknowledged,
                    client_timezone:  customerInfo.client_timezone,
                    design_attachment_id: uploadedDesignAttachmentId || '',
                    design_upload_token: uploadedDesignToken || '',
                    website:          $('#sbs-website').val() || '',
                    form_rendered_at: $('#sbs-form-rendered-at').val() || '',
                    cf_turnstile_response: (typeof window.yatoonTurnstileToken !== 'undefined') ? window.yatoonTurnstileToken : '',
                    yatoon_test_booking: $('.sbs-booking-container').hasClass('yatoon-test-mode') ? '1' : ''
                };
                const designInput = document.getElementById('sbs-design-reference');
                const designFile = designInput && designInput.files && designInput.files[0] ? designInput.files[0] : null;
                let ajaxData = payload;
                let ajaxProcessData = true;
                let ajaxContentType = 'application/x-www-form-urlencoded; charset=UTF-8';
                if (designFile && !uploadedDesignAttachmentId) {
                    ajaxData = new FormData();
                    Object.keys(payload).forEach(function(key) {
                        const val = payload[key];
                        if (Array.isArray(val)) {
                            val.forEach(function(itemVal) {
                                ajaxData.append(key + '[]', itemVal);
                            });
                        } else {
                            ajaxData.append(key, val);
                        }
                    });
                    ajaxData.append('design_reference', designFile);
                    ajaxProcessData = false;
                    ajaxContentType = false;
                }

                const sendBookingRequest = function() {
                $.ajax({
                    url:  ajaxUrl,
                    type: 'POST',
                    timeout: 90000,
                    data: ajaxData,
                    processData: ajaxProcessData,
                    contentType: ajaxContentType,
                    success: function(resp, textStatus, xhr) {
                        try {
                            if (typeof resp === 'string') {
                                const jsonStart = resp.indexOf('{');
                                const jsonEnd = resp.lastIndexOf('}');
                                const jsonText = (jsonStart >= 0 && jsonEnd > jsonStart) ? resp.slice(jsonStart, jsonEnd + 1) : resp;
                                resp = JSON.parse(jsonText);
                            }
                            responses.push(resp);
                            if (!resp || !resp.success) {
                                // Stop on first failure - don't submit remaining appointments
                                const errMsg = resp && resp.data && resp.data.message ? resp.data.message : '';
                                const hint   = errMsg ? `\n\nDetails: ${errMsg}` : '';
                                const okCount = responses.length - 1;
                                self._showToast(`${okCount} booking(s) confirmed, but appointment ${idx + 1} failed. Please contact us.${hint}`, 'error');
                                const failureData = resp && resp.data ? resp.data : {};
                                self._showBookingRecovery({
                                    reference: failureData.reference || `${bookingReference}-${idx + 1}`,
                                    failedIndex: idx,
                                    confirmedCount: okCount,
                                    message: errMsg || __('The appointment was not confirmed.'),
                                    safeToRetry: failureData.retry_safe === true,
                                    uncertain: failureData.outcome_uncertain === true
                                });
                                restoreSubmitButtons();
                                return;
                            }
                            if (resp.data && resp.data.design_attachment_id) {
                                uploadedDesignAttachmentId = parseInt(resp.data.design_attachment_id, 10) || uploadedDesignAttachmentId;
                                self.designUploadAttachmentId = uploadedDesignAttachmentId;
                            }
                            if (resp.data && resp.data.design_upload_token) {
                                uploadedDesignToken = String(resp.data.design_upload_token || '');
                                self.designUploadToken = uploadedDesignToken;
                            }
                            submitNext(idx + 1);
                        } catch (err) {
                            console.error(__('Yatoon booking submit failed after server response:'), err);
                            if (self.bookingConfirmed || $('.sbs-step-success:visible').length > 0) {
                                return;
                            }
                            const responseText = xhr && xhr.responseText ? String(xhr.responseText) : (typeof resp === 'string' ? resp : '');
                            if (responseText && responseText.indexOf('"success":true') !== -1) {
                                responses.push({ success: true, data: {} });
                                submitNext(idx + 1);
                                return;
                            }
                            self._showToast(__('We could not read the booking confirmation response. Please check the booking list before trying again.'), 'error');
                            self._showBookingRecovery({
                                reference: `${bookingReference}-${idx + 1}`,
                                failedIndex: idx,
                                confirmedCount: responses.filter(r => r && r.success).length,
                                message: __('We could not verify the server response.'),
                                uncertain: true
                            });
                            restoreSubmitButtons();
                        }
                    },
                    error: function(xhr, status) {
                        responses.push({ success: false });
                        const okCount = responses.length - 1;
                        const reason = status === 'timeout'
                            ? 'the request timed out'
                            : 'a network error';
                        self._showToast(`${okCount} booking(s) confirmed, but appointment ${idx + 1} failed due to ${reason}. Please contact us.`, 'error');
                        self._showBookingRecovery({
                            reference: `${bookingReference}-${idx + 1}`,
                            failedIndex: idx,
                            confirmedCount: okCount,
                            message: status === 'timeout' ? __('The request timed out.') : __('The network connection was interrupted.'),
                            uncertain: true
                        });
                        restoreSubmitButtons();
                    }
                });
                };

                const startPayment = function() {
                const rememberGiftPayment = (field, id) => {
                    if (self._rememberCheckoutPayment) self._rememberCheckoutPayment(payload.client_reference,field,id);
                    if (!self._giftSubmissionQuote) return;
                    self._giftSubmissionQuote.payments = self._giftSubmissionQuote.payments || {};
                    self._giftSubmissionQuote.payments[idx] = {field, id};
                    self._saveSession();
                };
                const savedGiftPayment = self._checkoutSavedPayment || self._giftSubmissionQuote?.payments?.[idx];
                self._checkoutSavedPayment=null;
                if (savedGiftPayment) {
                    if (ajaxData instanceof FormData) ajaxData.set(savedGiftPayment.field, savedGiftPayment.id);
                    else ajaxData[savedGiftPayment.field] = savedGiftPayment.id;
                    sendBookingRequest();
                } else if (payload.gift_card_code && self._giftSubmissionQuote?.cart[idx]?.amount_due === 0) {
                    // The server re-verifies the total and credit before saving.
                    sendBookingRequest();
                } else if (self._squarePreparedPaymentId && self._squarePreparedPaymentReference === payload.client_reference) {
                    rememberGiftPayment('square_payment_id', self._squarePreparedPaymentId);
                    if (ajaxData instanceof FormData) {
                        ajaxData.set('square_payment_id', self._squarePreparedPaymentId);
                    } else {
                        ajaxData.square_payment_id = self._squarePreparedPaymentId;
                    }
                    self._squarePreparedPaymentId = '';
                    self._squarePreparedPaymentReference = '';
                    sendBookingRequest();
                } else if (self._paymentProviderEnabled('square')) {
                    self._ensurePaymentSdk('square')
                        .then(function() { return self._createSquarePaymentForPayload(payload); })
                        .then(function(paymentId) {
                            rememberGiftPayment('square_payment_id', paymentId);
                            if (ajaxData instanceof FormData) {
                                ajaxData.set('square_payment_id', paymentId);
                            } else {
                                ajaxData.square_payment_id = paymentId;
                            }
                            sendBookingRequest();
                        })
                        .catch(function(error) {
                            self._showBookingRecovery({reference:payload.client_reference,failedIndex:idx,message:error.message,uncertain:true});
                            self._showToast(error && error.message ? error.message : __('Square payment could not be started.'), 'error');
                            restoreSubmitButtons();
                        });
                } else if (self._paymentProviderEnabled('paypal')) {
                    self._ensurePaymentSdk('paypal')
                        .then(function() { return self._createPayPalPaymentForPayload(payload); })
                        .then(function(orderId) {
                            rememberGiftPayment('paypal_order_id', orderId);
                            if (ajaxData instanceof FormData) {
                                ajaxData.set('paypal_order_id', orderId);
                            } else {
                                ajaxData.paypal_order_id = orderId;
                            }
                            sendBookingRequest();
                        })
                        .catch(function(error) {
                            self._showBookingRecovery({reference:payload.client_reference,failedIndex:idx,message:error.message,uncertain:true});
                            self._showToast(error && error.message ? error.message : __('PayPal Checkout could not be started.'), 'error');
                            restoreSubmitButtons();
                        });
                } else if (self._paymentProviderEnabled('stripe')) {
                    self._ensurePaymentSdk('stripe')
                        .then(function() { return self._createStripePaymentForPayload(payload); })
                        .then(function(intentId) {
                            rememberGiftPayment('deposit_intent_id', intentId);
                            if (ajaxData instanceof FormData) {
                                ajaxData.set('deposit_intent_id', intentId);
                            } else {
                                ajaxData.deposit_intent_id = intentId;
                            }
                            sendBookingRequest();
                        })
                        .catch(function(error) {
                            self._showBookingRecovery({reference:payload.client_reference,failedIndex:idx,message:error.message,uncertain:true});
                            self._showToast(error && error.message ? error.message : __('Stripe payment could not be started.'), 'error');
                            restoreSubmitButtons();
                        });
                } else {
                    sendBookingRequest();
                }
                };
                if (self._paymentsConfigured()) {
                    self._loadFeatureChunk('recovery').then(()=>self._prepareCheckout(payload)).then(saved=>{
                        if (ajaxData instanceof FormData) ajaxData.set('checkout_token',payload.checkout_token);
                        else ajaxData.checkout_token=payload.checkout_token;
                        self._checkoutSavedPayment=saved.payment || null;
                        startPayment();
                    }).catch(error=>{
                        self._showBookingRecovery({reference:payload.client_reference,failedIndex:idx,message:error.message,uncertain:true});
                        restoreSubmitButtons();
                    });
                } else startPayment();
            };

            try {
                if (customerInfo.gift_card_code || self._giftCode) {
                    const ready = self._giftSubmissionQuote
                        ? Promise.resolve(self._giftSubmissionQuote)
                        : self._fetchGiftQuote(parseFloat(customerInfo.tip_amount) || 0);
                    ready.then(quote => {
                        self._giftSubmissionQuote = quote;
                        self._saveSession();
                        self._renderGiftQuote(quote);
                        submitNext(0);
                    }).catch(error => {
                        self._showToast(error.message, 'error');
                        self._isSubmitting = false;
                        restoreSubmitButtons();
                    });
                } else { submitNext(0); }
            } catch (err) {
                console.error(__('Yatoon booking submit error:'), err);
                this._showToast(__('Something went wrong before the booking could be sent. Please refresh and try again.'), 'error');
                restoreSubmitButtons();
            }
        }
        
}
Object.getOwnPropertyNames(CheckoutMethods.prototype).filter(n=>n!=='constructor').forEach(n=>window.YatoonSquareBookingForm.prototype[n]=CheckoutMethods.prototype[n]);
})(window,window.jQuery);
