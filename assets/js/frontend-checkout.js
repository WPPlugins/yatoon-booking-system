/* Checkout submission: loaded on first submit. */
(function(window,$) {
'use strict';
const __=window.wp?.i18n?.__ ? t=>window.wp.i18n.__(t,'yatoon-booking-system') : t=>t;
const {ysSiteNow,ysSiteOffsetMin,ysFormatMoney,ysPriceVaries,ysMoneyFrom,ysCalcDeposit,validateBookingPhone,validateUSPhone,showFieldError,showPhoneError,validateCustomerName,validateCustomerEmail,ysFocusTrap}=window.YatoonBookingHelpers;
const _n=window.wp?.i18n?._n ? (one,many,n)=>window.wp.i18n._n(one,many,n,'yatoon-booking-system') : (one,many,n)=>Number(n)===1 ? one : many;
const sprintf=window.wp?.i18n?.sprintf || ((format,...args)=>{let i=0;return format.replace(/%[ds]/g,()=>String(args[i++]));});
class CheckoutMethods {
        _bookingFailureSummary(confirmed, failed) {
            return sprintf(_n('%d booking confirmed.', '%d bookings confirmed.', confirmed), confirmed)
                + ' ' + sprintf(_n('%d appointment could not be confirmed. Please review the details below.', '%d appointments could not be confirmed. Please review the details below.', failed), failed);
        }

        // 4.10.2: paid-but-unconfirmed checkouts in this tab. The recovery chunk
        // stores one entry per attempt reference; an entry with a payment and no
        // confirmed appointment means money was taken for that attempt.
        _paidCheckoutKey(reference) {
            return 'yatoon-checkout:' + location.pathname + ':' + reference;
        }

        _forgetPaidCheckout(reference) {
            if (!reference) return;
            try { sessionStorage.removeItem(this._paidCheckoutKey(reference)); } catch (e) {}
        }

        _unresolvedPaidCheckout(currentReference) {
            const prefix = this._paidCheckoutKey('');
            try {
                for (let i = 0; i < sessionStorage.length; i++) {
                    const key = sessionStorage.key(i);
                    if (!key || key.indexOf(prefix) !== 0) continue;
                    const reference = key.slice(prefix.length);
                    if (!reference || reference === currentReference) continue;
                    const saved = JSON.parse(sessionStorage.getItem(key) || 'null');
                    if (!saved || saved.resolved || saved.refundState === 'resolved') continue;
                    if (saved.payment?.id || saved.refundState === 'refund_pending' || saved.refundState === 'refund_failed') return reference;
                }
            } catch (e) {}
            return '';
        }

        _showPaidRecoveryNotice(reference, allowOverride) {
            const self = this;
            const $panel = $('#sbs-booking-recovery');
            if (!$panel.length) return;
            $panel.addClass('sbs-booking-recovery-paid');
            $panel.find('h3').first().text(__('Payment received, appointment not confirmed yet'));
            $panel.find('.sbs-booking-recovery-guidance').text(__('Your payment went through, but this appointment could not be confirmed. Please do not pay again. Use "Check payment and appointment status" to finish it, or contact the salon with the reference below so they can confirm another time or refund you.'));
            if (allowOverride && !$panel.find('.sbs-paid-recovery-resolved').length) {
                $('<button/>', {
                    type: 'button',
                    class: 'sbs-paid-recovery-resolved',
                    text: __('The salon has resolved this payment')
                }).appendTo($panel.find('.sbs-booking-recovery-actions')).on('click', function() {
                    try {
                        const key = self._paidCheckoutKey(reference);
                        const saved = JSON.parse(sessionStorage.getItem(key) || 'null');
                        if (saved) { saved.resolved = true; sessionStorage.setItem(key, JSON.stringify(saved)); }
                    } catch (e) {}
                    self._clearBookingRecovery();
                    self._saveSession();
                });
            }
        }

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
                // A signed-in customer whose account has already proved this exact
                // phone (or email) is not asked again. The server checks its own
                // session for the same thing, so this only saves the extra step.
                const phoneDigits = function (value) {
                    const digits = String(value || '').replace(/\D/g, '');
                    return digits.length === 11 && digits.charAt(0) === '1' ? digits.slice(1) : digits;
                };
                const accountVerified = verifySms
                    ? (phoneDigits(otpSection.dataset.verifiedPhone) !== '' && phoneDigits(phone) === phoneDigits(otpSection.dataset.verifiedPhone))
                    : (!!otpSection.dataset.verifiedEmail && email.trim().toLowerCase() === otpSection.dataset.verifiedEmail.toLowerCase());
                const deviceVerified = otpSection.dataset.deviceVerified === contactKey;
                if (!alreadyVerified && !accountVerified && !deviceVerified) {
                    // Check the format first so no code goes to an address or number that cannot be real.
                    const emailFormatErr = validateCustomerEmail(email);
                    if (emailFormatErr) {
                        showFieldError('sbs-customer-email', emailFormatErr);
                        const emailField = document.getElementById('sbs-customer-email');
                        if (emailField) emailField.scrollIntoView({ behavior: 'smooth', block: 'center' });
                        return;
                    }
                    if (verifySms) {
                        const phoneFormatErr = validateBookingPhone(phone);
                        if (phoneFormatErr) {
                            showPhoneError(phoneFormatErr);
                            const phoneField = document.getElementById('sbs-phone-display') || document.getElementById('sbs-customer-phone');
                            if (phoneField) phoneField.scrollIntoView({ behavior: 'smooth', block: 'center' });
                            return;
                        }
                    }
                    // Has this browser already passed a code check for this contact? Ask the server once per contact.
                    if (otpSection.dataset.deviceChecked !== contactKey) {
                        jQuery.post(yatoonData.ajaxUrl, {
                            action: 'yatoon_otp_device_check', nonce: yatoonData.nonce, email, phone
                        }, function(resp) {
                            otpSection.dataset.deviceChecked = contactKey;
                            if (resp && resp.success && resp.data && resp.data.verified) { otpSection.dataset.deviceVerified = contactKey; }
                            self.submitBooking();
                        }).fail(function() {
                            otpSection.dataset.deviceChecked = contactKey;
                            self.submitBooking();
                        });
                        return;
                    }
                    const name   = (document.getElementById('sbs-customer-name')  || {}).value || '';
                    const channel = verifySms ? 'sms' : 'email';
                    otpSection.style.display = 'block';
                    // "Remember this browser" in Automatic mode: a visitor whose device timezone is in Europe
                    // (EU/EEA, UK, Switzerland, Iceland) starts unticked, whatever the page cache served. Never re-ticks.
                    const rememberBox = document.getElementById('sbs-otp-remember');
                    if (rememberBox && rememberBox.dataset.regionAuto === '1' && !rememberBox.dataset.regionChecked) {
                        rememberBox.dataset.regionChecked = '1';
                        let deviceZone = '';
                        try { deviceZone = Intl.DateTimeFormat().resolvedOptions().timeZone || ''; } catch (e) { deviceZone = ''; }
                        const notOptIn = /^Europe\/(Moscow|Minsk|Kaliningrad|Samara|Volgograd|Kirov|Astrakhan|Saratov|Ulyanovsk|Simferopol|Istanbul|Kiev|Kyiv|Uzhgorod|Zaporozhye|Chisinau|Tirane|Skopje|Sarajevo|Belgrade|Podgorica)$/;
                        if ((/^Europe\//.test(deviceZone) && !notOptIn.test(deviceZone)) || /^Atlantic\/(Reykjavik|Madeira|Azores|Canary)$/.test(deviceZone)) {
                            rememberBox.checked = false;
                        }
                    }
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
                                channel, email: currentEmail, phone: currentPhone, code,
                                remember: (document.getElementById('sbs-otp-remember') && document.getElementById('sbs-otp-remember').checked) ? 1 : 0
                            }, function(resp) {
                                if(resp.success) {
                                    otpSection.dataset.verified = '1';
                                    otpSection.dataset.verifiedKey = resp.data && resp.data.verified_key ? resp.data.verified_key : '';
                                    self._dynamicQuoteKey = '';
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
            // 4.11.0: with online payment on, this step only checks the time and
            // prepares the payment; the booking is confirmed after the customer pays.
            const paymentFlow = !!(window.yatoonData && (yatoonData.stripeSdkUrl || yatoonData.paypalPaymentsEnabled || yatoonData.squarePaymentsEnabled));
            const busyLabel = paymentFlow ? __('Checking your time...') : __('Confirming...');
            submitBtn.prop('disabled', true).text(paymentFlow ? busyLabel : __('Confirming your booking...'));
            cartNextBtn.prop('disabled', true).addClass('sbs-submitting').text(busyLabel);
            sidebarNextBtn.prop('disabled', true).addClass('sbs-submitting').text(busyLabel);
            this._updateLegalBoxes();

            const customerInfo = {
                customer_name:  $('#sbs-customer-name').val(),
                customer_email: $('#sbs-customer-email').val(),
                  customer_phone: $('#sbs-customer-phone').val(),
                  client_timezone: Intl.DateTimeFormat().resolvedOptions().timeZone || '',
                  notes:          $('#sbs-customer-notes').val(),
                  coupon_code:    $('#sbs-coupon-code').length ? $('#sbs-coupon-code').val() : '',
                  marketing_email_optin: $('#sbs-marketing-email-optin').is(':checked') ? 1 : 0,
                  marketing_sms_optin:   $('#sbs-marketing-sms-optin').is(':checked') ? 1 : 0,
                  consent_accepted: $('#sbs-consent-accepted').length ? ($('#sbs-consent-accepted').is(':checked') ? 1 : 0) : 0,
                consent_signature: $('#sbs-consent-signature').length ? $('#sbs-consent-signature').val() : '',
                policy_acknowledged: $('#sbs-policy-acknowledged').length ? ($('#sbs-policy-acknowledged').is(':checked') ? 1 : 0) : 0,
                tip_amount: parseFloat($('#sbs-tip-amount').val()) || 0,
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
            // -- Email validation on submit (same basic-format rule as the phone) --
            const emailSubmitErr = validateCustomerEmail(customerInfo.customer_email);
            if (emailSubmitErr) {
                restoreSubmitButtons();
                showFieldError('sbs-customer-email', emailSubmitErr);
                document.getElementById('sbs-customer-email') && document.getElementById('sbs-customer-email').scrollIntoView({ behavior: 'smooth', block: 'center' });
                return;
            }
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

            // 4.10.2: one request payload per cart appointment. Shared by the
            // up-front cart check and the submission itself.
            const buildItemPayload = (idx) => {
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
                        gender_preference: self._genderPreferenceFor(s),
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
                    gender_preference: self._genderPreferenceFor(services[0]),
                    selected_options: services[0].options.map(o => o.id),
                    notes:            itemNotes,
                    guest_label:      itemGuestLabel,
                    guest_name:       guestContact.name || '',
                    guest_phone:      guestContact.phone || '',
                    booking_group_id: submissionGroupId,
                    coupon_code:      customerInfo.coupon_code,
                    // Tip/custom fields belong to the complete checkout,
                    // not to every cart request. Apply monetary adjustments
                    // once so grouped services and guest carts cannot double
                    // charge them.
                    tip_amount:       idx === 0 ? customerInfo.tip_amount : 0,
                    custom_fields:    customerInfo.custom_fields,
                    customer_name:    customerInfo.customer_name,
                    customer_email:   customerInfo.customer_email,
                    customer_phone:   customerInfo.customer_phone,
                    otp_channel:      ((typeof yatoonData !== 'undefined') && yatoonData.verifySmsOtp === '1') ? 'sms' : 'email',
                    otp_verified_key: (document.getElementById('sbs-otp-section') && document.getElementById('sbs-otp-section').dataset.verifiedKey) ? document.getElementById('sbs-otp-section').dataset.verifiedKey : '',
                    cof_receipt:      (document.getElementById('yatoon-cof-receipt') && document.getElementById('yatoon-cof-receipt').value) ? document.getElementById('yatoon-cof-receipt').value : '',
                    marketing_email_optin: customerInfo.marketing_email_optin,
                    marketing_sms_optin:   customerInfo.marketing_sms_optin,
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
                return payload;
            };

            // 4.10.2: with online payment, check and reserve EVERY appointment in
            // the cart before charging for the first one. Otherwise a later
            // appointment could fail after earlier ones were already paid.
            const startSubmission = () => {
                if (cartItems.length < 2 || !self._paymentsConfigured()) { submitNext(0); return; }
                self._loadFeatureChunk('recovery').then(async () => {
                    for (let i = 0; i < cartItems.length; i++) {
                        try { await self._prepareCheckout(buildItemPayload(i)); }
                        catch (error) { error.cartIndex = i; throw error; }
                    }
                }).then(() => submitNext(0)).catch(error => {
                    const failedAt = error && typeof error.cartIndex === 'number' ? error.cartIndex : 0;
                    if (error && error.data && error.data.preflight) {
                        self._showToast(error.message, 'error');
                        restoreSubmitButtons();
                        return;
                    }
                    self._showBookingRecovery({ reference: `${bookingReference}-${failedAt + 1}`, failedIndex: failedAt, confirmedCount: 0, message: (error && error.message) || __('This appointment is no longer available. Please choose another time.'), uncertain: !!error?.data?.refundBlocked, refundState: error?.data?.refundState });
                    restoreSubmitButtons();
                });
            };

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

                        self.bookingCart     = [];
                        self.pendingServices = [];
                        self._clearSession();
                        self._clearBookingRecovery();
                        self._bookingAttemptReference = '';
                        self._bookingAttemptFingerprint = '';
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
                        const hint    = errMsg ? `\n\n${__('Details:')} ${errMsg}` : '';
                        const okCount = responses.length - failed.length;
                        self._showToast(self._bookingFailureSummary(okCount, failed.length) + hint, 'error');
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

                const payload = buildItemPayload(idx);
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

                const sentPaymentId = function() {
                    const fields = ['deposit_intent_id', 'paypal_order_id', 'square_payment_id'];
                    for (let i = 0; i < fields.length; i++) {
                        const value = ajaxData instanceof FormData ? ajaxData.get(fields[i]) : ajaxData[fields[i]];
                        if (value) return String(value);
                    }
                    return '';
                };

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
                                const hint   = errMsg ? `\n\n${__('Details:')} ${errMsg}` : '';
                                const okCount = responses.length - 1;
                                self._showToast(self._bookingFailureSummary(okCount, 1) + hint, 'error');
                                const failureData = resp && resp.data ? resp.data : {};
                                // 4.10.2: a payment already went through for this
                                // appointment. Never offer "Review appointment" here:
                                // changing the time starts a new checkout and a
                                // second charge. Keep the paid reference instead.
                                const paymentReceived = !!sentPaymentId();
                                self._showBookingRecovery({
                                    reference: payload.client_reference || failureData.reference || `${bookingReference}-${idx + 1}`,
                                    failedIndex: idx,
                                    confirmedCount: okCount,
                                    message: errMsg || __('The appointment was not confirmed.'),
                                    safeToRetry: failureData.retry_safe === true && !paymentReceived,
                                    uncertain: failureData.outcome_uncertain === true || paymentReceived
                                });
                                if (paymentReceived) self._showPaidRecoveryNotice(payload.client_reference);
                                restoreSubmitButtons();
                                return;
                            }
                            self._forgetPaidCheckout(payload.client_reference);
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
                            ? __('the request timed out')
                            : __('a network error');
                        self._showToast(self._bookingFailureSummary(okCount, 1) + '\n\n' + __('Details:') + ' ' + reason, 'error');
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
                const rememberPayment = (field, id) => {
                    if (self._rememberCheckoutPayment) self._rememberCheckoutPayment(payload.client_reference,field,id);
                };
                const savedPayment = self._checkoutSavedPayment;
                self._checkoutSavedPayment=null;
                // 4.10.2: another checkout in this tab was paid but its appointment
                // was not confirmed. Do not start a second payment until the
                // customer has checked it (or says the salon resolved it).
                const unresolvedPaid = savedPayment ? '' : self._unresolvedPaidCheckout(payload.client_reference);
                if (unresolvedPaid) {
                    self._showBookingRecovery({ reference: unresolvedPaid, failedIndex: idx, confirmedCount: idx, message: __('A payment for an earlier attempt was received, but that appointment is not confirmed yet.'), uncertain: true });
                    self._showPaidRecoveryNotice(unresolvedPaid, true);
                    restoreSubmitButtons();
                    return;
                }
                if (savedPayment) {
                    if (ajaxData instanceof FormData) ajaxData.set(savedPayment.field, savedPayment.id);
                    else ajaxData[savedPayment.field] = savedPayment.id;
                    sendBookingRequest();
                } else if (self._squarePreparedPaymentId && self._squarePreparedPaymentReference === payload.client_reference) {
                    rememberPayment('square_payment_id', self._squarePreparedPaymentId);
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
                            if (!paymentId) { sendBookingRequest(); return; } // nothing was due online
                            rememberPayment('square_payment_id', paymentId);
                            if (ajaxData instanceof FormData) {
                                ajaxData.set('square_payment_id', paymentId);
                            } else {
                                ajaxData.square_payment_id = paymentId;
                            }
                            sendBookingRequest();
                        })
                        .catch(function(error) {
                            const safeRetry = !!(error && error.data && error.data.retry_safe && error.data.preflight);
                            if (!safeRetry) self._showBookingRecovery({reference:payload.client_reference,failedIndex:idx,message:error.message,uncertain:true});
                            self._showToast(error && error.message ? error.message : __('Square payment could not be started.'), 'error');
                            restoreSubmitButtons();
                        });
                } else if (self._paymentProviderEnabled('paypal')) {
                    self._ensurePaymentSdk('paypal')
                        .then(function() { return self._createPayPalPaymentForPayload(payload); })
                        .then(function(orderId) {
                            if (!orderId) { sendBookingRequest(); return; } // nothing was due online
                            rememberPayment('paypal_order_id', orderId);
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
                            if (!intentId) { sendBookingRequest(); return; } // nothing was due online
                            rememberPayment('deposit_intent_id', intentId);
                            if (ajaxData instanceof FormData) {
                                ajaxData.set('deposit_intent_id', intentId);
                            } else {
                                ajaxData.deposit_intent_id = intentId;
                            }
                            sendBookingRequest();
                        })
                        .catch(function(error) {
                            // 4.10.2: the Stripe form could not open, so nothing was charged.
                            // On the first appointment, let the customer simply try again.
                            if (idx === 0 && error && error.data && error.data.preflight) {
                                self._showToast(error.message || __('Stripe payment could not be started.'), 'error');
                                restoreSubmitButtons();
                                return;
                            }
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
                        // 4.10.2: a rule the form can fix (contact, code, policy,
                        // coupon...) was refused before any payment started.
                        const fixable = !!(error && error.data && error.data.preflight);
                        if (fixable && idx === 0) {
                            // Nothing was booked or paid: let the customer correct
                            // the form and press Confirm again.
                            self._showToast(error.message, 'error');
                            restoreSubmitButtons();
                            return;
                        }
                        self._showBookingRecovery({reference:payload.client_reference,failedIndex:idx,confirmedCount:idx,message:error.message,uncertain:!fixable,refundState:error?.data?.refundState});
                        restoreSubmitButtons();
                    });
                } else startPayment();
            };

            try {
                startSubmission();
            } catch (err) {
                console.error(__('Yatoon booking submit error:'), err);
                this._showToast(__('Something went wrong before the booking could be sent. Please refresh and try again.'), 'error');
                restoreSubmitButtons();
            }
        }
        
}
Object.getOwnPropertyNames(CheckoutMethods.prototype).filter(n=>n!=='constructor').forEach(n=>window.YatoonSquareBookingForm.prototype[n]=CheckoutMethods.prototype[n]);
})(window,window.jQuery);
