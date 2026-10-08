/* Yatoon checkout payment providers: loaded lazily on the review step. */
(function(window, $) {
    'use strict';
    const __ = (window.wp && window.wp.i18n && typeof window.wp.i18n.__ === 'function')
        ? function(text) { return window.wp.i18n.__(text, 'yatoon-booking-system'); }
        : function(text) { return text; };
    const BookingForm = window.YatoonSquareBookingForm;
    if (!BookingForm || !$) return;

    class YatoonPaymentMethods {
        _squarePaymentsReady() {
            return !!(
                typeof yatoonData !== 'undefined' &&
                yatoonData.squarePaymentsEnabled &&
                yatoonData.squareApplicationId &&
                yatoonData.squareLocationId &&
                window.Square &&
                typeof window.Square.payments === 'function'
            );
        }

        _paymentProviderEnabled(provider) {
            if (typeof yatoonData === 'undefined') return false;
            if (provider === 'square') return !!yatoonData.squarePaymentsEnabled;
            if (provider === 'paypal') return !!yatoonData.paypalPaymentsEnabled;
            if (provider === 'stripe') return !!yatoonData.depositEnabled;
            return false;
        }

        _ensurePaymentSdk(provider) {
            const ready = {
                square: () => this._squarePaymentsReady(),
                paypal: () => this._paypalPaymentsReady(),
                stripe: () => this._stripePaymentsReady()
            }[provider];
            const url = {
                square: yatoonData.squareSdkUrl,
                paypal: yatoonData.paypalSdkUrl,
                stripe: yatoonData.stripeSdkUrl
            }[provider];

            if (ready && ready()) return Promise.resolve();
            if (!url) return Promise.reject(new Error(__('The secure payment service is not configured.')));
            this._paymentSdkPromises = this._paymentSdkPromises || {};
            if (this._paymentSdkPromises[provider]) return this._paymentSdkPromises[provider];

            this._paymentSdkPromises[provider] = new Promise(function(resolve, reject) {
                const script = document.createElement('script');
                script.src = url;
                script.async = true;
                script.dataset.yatoonPaymentSdk = provider;
                script.onload = function() {
                    if (ready && ready()) resolve();
                    else reject(new Error(__('The secure payment service did not initialize.')));
                };
                script.onerror = function() {
                    reject(new Error(__('The secure payment service could not be loaded. Check your connection and try again.')));
                };
                document.head.appendChild(script);
            }).catch((error) => {
                delete this._paymentSdkPromises[provider];
                throw error;
            });
            return this._paymentSdkPromises[provider];
        }

        _paypalPaymentsReady() {
            return !!(
                typeof yatoonData !== 'undefined' &&
                yatoonData.paypalPaymentsEnabled &&
                window.paypal &&
                typeof window.paypal.Buttons === 'function'
            );
        }

        _stripePaymentsReady() {
            return !!(
                typeof yatoonData !== 'undefined' &&
                yatoonData.depositEnabled &&
                yatoonData.stripePublishableKey &&
                typeof window.Stripe === 'function'
            );
        }

        _createStripePaymentForPayload(payload) {
            const self = this;
            return new Promise(function(resolve, reject) {
                if (!self._stripePaymentsReady()) {
                    reject(new Error(__('Stripe payment form is not ready. Please refresh and try again.')));
                    return;
                }
                const fd = new FormData();
                Object.keys(payload).forEach(function(key) {
                    const value = payload[key];
                    if (Array.isArray(value)) value.forEach(function(item) { fd.append(key + '[]', item); });
                    else fd.append(key, value == null ? '' : value);
                });
                fd.set('action', 'yatoon_stripe_create_intent');
                fd.set('nonce', yatoonData.nonce);
                fetch(yatoonData.ajax_url || yatoonData.ajaxUrl, { method: 'POST', body: fd, credentials: 'same-origin' })
                    .then(function(response) { return response.json(); })
                    .then(function(json) {
                        if (json?.success && json.data?.already_paid && json.data.intent_id) { resolve(json.data.intent_id); return; }
                        if (!json || !json.success || !json.data || !json.data.client_secret) {
                            throw new Error(json && json.data && json.data.message ? json.data.message : __('Could not start the Stripe payment.'));
                        }
                        let $box = $('#sbs-stripe-payment-box');
                        if (!$box.length) {
                            $box = $(`
                                <div id="sbs-stripe-payment-box" style="margin:16px 0;padding:16px;border:1px solid #ddd6fe;border-radius:14px;background:#f5f3ff;">
                                    <div style="font-size:14px;font-weight:800;color:#2e1065;margin-bottom:6px;">Secure Stripe Payment</div>
                                    <div id="sbs-stripe-payment-amount" style="font-size:13px;color:#475569;margin-bottom:12px;"></div>
                                    <div id="sbs-stripe-payment-element"></div>
                                    <button type="button" id="sbs-stripe-pay-button" style="width:100%;min-height:46px;margin-top:14px;border:0;border-radius:9px;background:#635bff;color:#fff;font-weight:800;cursor:pointer;">${yatoonData.nativePaymentMode === 'full' ? __('Pay total') : __('Pay deposit')}</button>
                                    <div id="sbs-stripe-payment-status" style="font-size:12px;color:#64748b;margin-top:10px;"></div>
                                </div>`);
                            const $form = $('#sbs-booking-form');
                            if ($form.length) $form.prepend($box);
                            else $('.sbs-step-5').prepend($box);
                        }
                        $('#sbs-stripe-payment-element').empty();
                        $('#sbs-stripe-payment-amount').text((yatoonData.nativePaymentMode === 'full' ? __('Full payment due now:') : __('Deposit due now:')) + ' ' + (json.data.deposit_display || ''));
                        const stripe = window.Stripe(yatoonData.stripePublishableKey);
                        const elements = stripe.elements({ clientSecret: json.data.client_secret });
                        const paymentElement = elements.create('payment');
                        paymentElement.mount('#sbs-stripe-payment-element');
                        const $status = $('#sbs-stripe-payment-status');
                        $('#sbs-stripe-pay-button').off('.yatoonStripe').on('click.yatoonStripe', function() {
                            const $button = $(this).prop('disabled', true).text(__('Processing...'));
                            $status.text(__('Confirming your payment securely...'));
                            stripe.confirmPayment({
                                elements: elements,
                                redirect: 'if_required'
                            }).then(function(result) {
                                if (result.error) throw new Error(result.error.message || __('Stripe could not complete the payment.'));
                                if (!result.paymentIntent || result.paymentIntent.status !== 'succeeded') {
                                    throw new Error(__('Stripe payment is not complete.'));
                                }
                                $status.text(__('Payment approved. Confirming your appointment...'));
                                $box.hide();
                                resolve(result.paymentIntent.id);
                            }).catch(function(error) {
                                $button.prop('disabled', false).text(yatoonData.nativePaymentMode === 'full' ? __('Pay total') : __('Pay deposit'));
                                $status.text(error.message || __('Stripe payment failed.'));
                                self._showToast(error.message || __('Stripe payment failed.'), 'error');
                                reject(error);
                            });
                        });
                        $box.show();
                        if ($box[0] && $box[0].scrollIntoView) $box[0].scrollIntoView({ behavior: 'smooth', block: 'center' });
                    }).catch(reject);
            });
        }

        _createPayPalPaymentForPayload(payload) {
            const self = this;
            return new Promise(function(resolve, reject) {
                if (!self._paypalPaymentsReady()) {
                    reject(new Error(__('PayPal Checkout is not ready. Please refresh and try again.')));
                    return;
                }

                let $box = $('#sbs-paypal-payment-box');
                if (!$box.length) {
                    $box = $(`
                        <div id="sbs-paypal-payment-box" style="margin:16px 0;padding:16px;border:1px solid #bfdbfe;border-radius:14px;background:#eff6ff;">
                            <div style="font-size:14px;font-weight:800;color:#172554;margin-bottom:6px;">Secure PayPal Payment</div>
                            <div style="font-size:13px;color:#475569;margin-bottom:12px;">${yatoonData.nativePaymentMode === 'full' ? __('Pay the full appointment total with PayPal to confirm your booking.') : __('Choose PayPal below to pay the deposit and confirm your appointment.')}</div>
                            <div id="sbs-paypal-button-container"></div>
                            <div id="sbs-paypal-payment-status" style="font-size:12px;color:#64748b;margin-top:10px;"></div>
                        </div>`);
                    const $form = $('#sbs-booking-form');
                    if ($form.length) $form.prepend($box);
                    else $('.sbs-step-5').prepend($box);
                }
                const $status = $('#sbs-paypal-payment-status');
                const endpoint = yatoonData.ajax_url || yatoonData.ajaxUrl;

                function post(action, extra) {
                    const fd = new FormData();
                    Object.keys(payload).forEach(function(key) {
                        const value = payload[key];
                        if (Array.isArray(value)) value.forEach(function(item) { fd.append(key + '[]', item); });
                        else fd.append(key, value == null ? '' : value);
                    });
                    fd.set('action', action);
                    fd.set('nonce', yatoonData.nonce);
                    Object.keys(extra || {}).forEach(function(key) { fd.set(key, extra[key]); });
                    return fetch(endpoint, { method: 'POST', body: fd, credentials: 'same-origin' })
                        .then(function(response) { return response.json(); })
                        .then(function(json) {
                            if (!json || !json.success || !json.data) {
                                throw new Error(json && json.data && json.data.message ? json.data.message : __('PayPal payment failed.'));
                            }
                            return json.data;
                        });
                }

                $('#sbs-paypal-button-container').empty();
                window.paypal.Buttons({
                    style: { layout: 'vertical', shape: 'rect', label: 'paypal' },
                    createOrder: function() {
                        $status.text(__('Preparing secure PayPal Checkout...'));
                        return post('yatoon_paypal_create_order').then(function(data) {
                            if (data.amount_display) $status.text((yatoonData.nativePaymentMode === 'full' ? __('Full payment due now:') : __('Deposit due now:')) + ' ' + data.amount_display);
                            return data.order_id;
                        });
                    },
                    onApprove: function(data) {
                        $status.text(__('Confirming your PayPal payment...'));
                        return post('yatoon_paypal_capture_order', { order_id: data.orderID }).then(function(result) {
                            $status.text(__('Payment approved. Confirming your appointment...'));
                            $box.hide();
                            resolve(result.order_id || data.orderID);
                        }).catch(function(error) {
                            $status.text(error.message || __('PayPal could not capture the payment.'));
                            self._showToast(error.message || __('PayPal could not capture the payment.'), 'error');
                            reject(error);
                        });
                    },
                    onCancel: function() {
                        const error = new Error(__('PayPal Checkout was cancelled.'));
                        $status.text(error.message);
                        reject(error);
                    },
                    onError: function(error) {
                        $status.text(__('PayPal Checkout could not be opened. Please try again.'));
                        self._showToast(error && error.message ? error.message : __('PayPal Checkout failed.'), 'error');
                        reject(error instanceof Error ? error : new Error(__('PayPal Checkout failed.')));
                    }
                }).render('#sbs-paypal-button-container').then(function() {
                    $box.show();
                    if ($box[0] && $box[0].scrollIntoView) $box[0].scrollIntoView({ behavior: 'smooth', block: 'center' });
                }).catch(reject);
            });
        }

        _squareMethods() {
            const methods = (yatoonData && Array.isArray(yatoonData.squarePaymentMethods))
                ? yatoonData.squarePaymentMethods
                : ['card'];
            return methods.length ? methods : ['card'];
        }

        _previewSquarePayment(payload) {
            const fd = new FormData();
            Object.keys(payload).forEach(function(key) {
                const val = payload[key];
                if (Array.isArray(val)) {
                    val.forEach(function(itemVal) { fd.append(key + '[]', itemVal); });
                } else {
                    fd.append(key, val == null ? '' : val);
                }
            });
            fd.set('action', 'yatoon_square_preview_payment');
            return fetch((yatoonData.ajax_url || yatoonData.ajaxUrl), {
                method: 'POST',
                body: fd,
                credentials: 'same-origin'
            }).then(function(resp) { return resp.json(); }).then(function(json) {
                if (!json || !json.success || !json.data) {
                    const msg = json && json.data && json.data.message ? json.data.message : __('Could not calculate the Square payment amount.');
                    throw new Error(msg);
                }
                return json.data;
            });
        }

        _buildSquarePaymentRequest(payments, preview) {
            return payments.paymentRequest({
                countryCode: (yatoonData.squareCountryCode || 'US').toUpperCase(),
                currencyCode: (preview.currency || yatoonData.currency || 'USD').toUpperCase(),
                total: {
                    amount: preview.amount || '0.00',
                    label: yatoonData.squarePaymentMode === 'full' ? __('Appointment total') : __('Booking deposit'),
                }
            });
        }

        _ensureSquarePaymentCard(payload) {
            const self = this;
            const payloadKey = JSON.stringify({
                services_json: payload.services_json || '',
                service_id: payload.service_id || '',
                selected_options: payload.selected_options || [],
                coupon_code: payload.coupon_code || '',
                customer_email: payload.customer_email || '',
                customer_phone: payload.customer_phone || '',
                client_reference: payload.client_reference || '',
                checkout_token: payload.checkout_token || '',
                start_at: payload.start_at || '',
                location: payload.yatoon_location_id || 0,
                tip_amount: payload.tip_amount || 0,
                gift_card_code: payload.gift_card_code || ''
            });
            if (!this._squareCardPromise || this._squarePaymentPayloadKey !== payloadKey) {
                this._squarePaymentPayloadKey = payloadKey;
                this._squareCardPromise = new Promise(function(resolve, reject) {
                    if (!self._squarePaymentsReady()) {
                        reject(new Error(__('Square payment form is not ready. Please refresh and try again.')));
                        return;
                    }

                    let $box = $('#sbs-square-payment-box');
                    if (!$box.length) {
                        const modeText = yatoonData.squarePaymentMode === 'full'
                            ? __('Pay securely now to confirm your appointment.')
                            : __('Pay your deposit securely now to confirm your appointment.');
                        $box = $(`
                            <div id="sbs-square-payment-box" class="sbs-square-payment-box" style="margin:16px 0;padding:16px;border:1px solid #dbeafe;border-radius:14px;background:#eff6ff;">
                                <div style="font-size:14px;font-weight:800;color:#1e3a8a;margin-bottom:6px;">Secure Square Payment</div>
                                <div style="font-size:13px;color:#475569;margin-bottom:12px;">${modeText}</div>
                                <div id="sbs-square-payment-amount" style="font-size:13px;font-weight:800;color:#0f172a;margin-bottom:12px;"></div>
                                <div id="sbs-square-method-tabs" style="display:flex;flex-wrap:wrap;gap:8px;margin-bottom:12px;"></div>
                                <button id="sbs-square-apple-pay-button" type="button" class="sbs-square-method-panel" data-method-panel="apple_pay" style="display:none;width:100%;min-height:44px;border-radius:8px;border:0;background:#000;color:#fff;font-weight:800;">Apple Pay</button>
                                <div id="sbs-square-google-pay" class="sbs-square-method-panel" data-method-panel="google_pay" style="display:none;"></div>
                                <div id="sbs-square-cash-app-pay" class="sbs-square-method-panel" data-method-panel="cash_app_pay" style="display:none;"></div>
                                <div id="sbs-square-gift-card-container" class="sbs-square-method-panel" data-method-panel="gift_card" style="display:none;"></div>
                                <div id="sbs-square-card-container"></div>
                                <div id="sbs-square-payment-status" style="font-size:12px;color:#64748b;margin-top:10px;"></div>
                            </div>
                        `);
                        const $form = $('#sbs-booking-form');
                        if ($form.length) $form.prepend($box);
                        else $('.sbs-step-5').prepend($box);
                    }

                    $('#sbs-square-payment-status').text(__('Loading secure Square card form...'));
                    self._previewSquarePayment(payload)
                        .then(function(preview) {
                            $('#sbs-square-payment-amount').text((preview.payment_mode === 'full' ? __('Pay now:') : __('Deposit due now:')) + ' ' + preview.amount_display);
                            return Promise.resolve(window.Square.payments(yatoonData.squareApplicationId, yatoonData.squareLocationId))
                                .then(function(payments) {
                                    const enabled = self._squareMethods();
                                    const state = { payments: payments, preview: preview, methods: {}, selected: enabled[0] || 'card' };
                                    const paymentRequest = self._buildSquarePaymentRequest(payments, preview);
                                    const methodLabels = {
                                        card: 'Card',
                                        apple_pay: __('Apple Pay'),
                                        google_pay: __('Google Pay'),
                                        cash_app_pay: __('Cash App'),
                                        gift_card: __('Gift Card')
                                    };
                                    const $tabs = $('#sbs-square-method-tabs').empty();
                                    enabled.forEach(function(method) {
                                        $('<button/>', {
                                            type: 'button',
                                            class: 'sbs-square-method-tab',
                                            'data-method': method,
                                            text: methodLabels[method] || method
                                        }).css({
                                            border: '1px solid #bfdbfe',
                                            background: method === state.selected ? '#1d4ed8' : '#fff',
                                            color: method === state.selected ? '#fff' : '#1e3a8a',
                                            borderRadius: '999px',
                                            padding: '8px 12px',
                                            fontWeight: '800',
                                            cursor: 'pointer'
                                        }).appendTo($tabs);
                                    });

                                    function selectMethod(method) {
                                        state.selected = method;
                                        $('.sbs-square-method-tab').each(function() {
                                            const active = $(this).data('method') === method;
                                            $(this).css({ background: active ? '#1d4ed8' : '#fff', color: active ? '#fff' : '#1e3a8a' });
                                        });
                                        $('.sbs-square-method-panel').hide();
                                        $('#sbs-square-card-container').toggle(method === 'card');
                                        $('[data-method-panel="' + method + '"]').show();
                                        $('#sbs-square-payment-status').text(method === 'apple_pay' || method === 'cash_app_pay'
                                            ? __('Tap the wallet button above to authorize payment, then booking will continue automatically.')
                                            : __('Payment details are encrypted by Square.'));
                                    }
                                    $(document).off('click.squareMethod').on('click.squareMethod', '.sbs-square-method-tab', function() {
                                        selectMethod($(this).data('method'));
                                    });

                                    const initTasks = [];
                                    if (enabled.includes('card')) {
                                        initTasks.push(payments.card().then(function(card) {
                                            state.methods.card = card;
                                            return card.attach('#sbs-square-card-container');
                                        }));
                                    }
                                    if (enabled.includes('gift_card') && typeof payments.giftCard === 'function') {
                                        initTasks.push(payments.giftCard().then(function(giftCard) {
                                            state.methods.gift_card = giftCard;
                                            return giftCard.attach('#sbs-square-gift-card-container');
                                        }).catch(function() {}));
                                    }
                                    if (enabled.includes('apple_pay') && typeof payments.applePay === 'function') {
                                        initTasks.push(payments.applePay(paymentRequest).then(function(applePay) {
                                            state.methods.apple_pay = applePay;
                                            $('#sbs-square-apple-pay-button').off('click.squareApple').on('click.squareApple', function(e) {
                                                e.preventDefault();
                                                self._handleSquareWalletButton(payload, applePay, 'apple_pay');
                                            });
                                        }).catch(function() {
                                            $('[data-method="apple_pay"], [data-method-panel="apple_pay"]').hide();
                                        }));
                                    }
                                    if (enabled.includes('google_pay') && typeof payments.googlePay === 'function') {
                                        initTasks.push(payments.googlePay(paymentRequest).then(function(googlePay) {
                                            state.methods.google_pay = googlePay;
                                            return googlePay.attach('#sbs-square-google-pay');
                                        }).catch(function() {
                                            $('[data-method="google_pay"], [data-method-panel="google_pay"]').hide();
                                        }));
                                    }
                                    if (enabled.includes('cash_app_pay') && typeof payments.cashAppPay === 'function') {
                                        initTasks.push(payments.cashAppPay(paymentRequest, {
                                            redirectURL: window.location.href,
                                            referenceId: 'yatoon-' + Date.now()
                                        }).then(function(cashAppPay) {
                                            state.methods.cash_app_pay = cashAppPay;
                                            cashAppPay.addEventListener('ontokenization', function(event) {
                                                const detail = event.detail || {};
                                                if (detail.error) {
                                                    self._showToast(__('Cash App Pay could not be authorized.'), 'error');
                                                    return;
                                                }
                                                if (detail.tokenResult && detail.tokenResult.status === 'OK') {
                                                    self._finishSquareTokenPayment(payload, detail.tokenResult.token, 'cash_app_pay');
                                                }
                                            });
                                            return cashAppPay.attach('#sbs-square-cash-app-pay');
                                        }).catch(function() {
                                            $('[data-method="cash_app_pay"], [data-method-panel="cash_app_pay"]').hide();
                                        }));
                                    }

                                    return Promise.all(initTasks).then(function() {
                                        self._squarePaymentState = state;
                                        selectMethod(state.methods[state.selected] ? state.selected : (state.methods.card ? 'card' : Object.keys(state.methods)[0]));
                                        resolve(state);
                                    });
                                });
                        })
                        .catch(function(err) {
                            self._squareCardPromise = null;
                            reject(err);
                        });
                });
            }
            return this._squareCardPromise;
        }

        _finishSquareTokenPayment(payload, token, method) {
            const self = this;
            $('#sbs-square-payment-status').text(__('Completing') + ' ' + (method || __('Square')) + ' ' + __('payment...'));
            return this._sendSquareTokenPayment(payload, token)
                .then(function(paymentId) {
                    self._squarePreparedPaymentId = paymentId;
                    self._squarePreparedPaymentReference = payload.client_reference;
                    if (self._rememberCheckoutPayment) self._rememberCheckoutPayment(payload.client_reference, 'square_payment_id', paymentId);
                    $('#sbs-square-payment-status').text(__('Payment approved by Square. Confirming your booking...'));
                    self._isSubmitting = false;
                    self.submitBooking();
                    return paymentId;
                })
                .catch(function(err) {
                    self._showToast(err && err.message ? err.message : __('Square payment failed. Please try again.'), 'error');
                    throw err;
                });
        }

        _handleSquareWalletButton(payload, paymentMethod, method) {
            const self = this;
            $('#sbs-square-payment-status').text(__('Opening') + ' ' + (method === 'apple_pay' ? __('Apple Pay') : __('Square wallet')) + '...');
            return paymentMethod.tokenize()
                .then(function(result) {
                    if (!result || result.status !== 'OK' || !result.token) {
                        const detail = result && result.errors && result.errors.length
                            ? result.errors.map(function(e) { return e.message; }).join(' ')
                            : __('The wallet payment was not authorized.');
                        throw new Error(detail);
                    }
                    return self._finishSquareTokenPayment(payload, result.token, method);
                })
                .catch(function(err) {
                    $('#sbs-square-payment-status').text(err && err.message ? err.message : __('Wallet payment failed.'));
                    self._showToast(err && err.message ? err.message : __('Wallet payment failed. Please try again.'), 'error');
                });
        }

        _sendSquareTokenPayment(payload, token) {
            const fd = new FormData();
            Object.keys(payload).forEach(function(key) {
                const val = payload[key];
                if (Array.isArray(val)) {
                    val.forEach(function(itemVal) { fd.append(key + '[]', itemVal); });
                } else {
                    fd.append(key, val == null ? '' : val);
                }
            });
            fd.set('action', 'yatoon_square_create_payment');
            fd.set('source_id', token);
            return fetch((yatoonData.ajax_url || yatoonData.ajaxUrl), {
                method: 'POST',
                body: fd,
                credentials: 'same-origin'
            }).then(function(resp) { return resp.json(); }).then(function(json) {
                if (!json || !json.success || !json.data || !json.data.payment_id) {
                    const msg = json && json.data && json.data.message ? json.data.message : __('Square payment failed. Please try again.');
                    throw new Error(msg);
                }
                return json.data.payment_id;
            });
        }

        _createSquarePaymentForPayload(payload) {
            const self = this;
            if (!this._squarePaymentsReady()) {
                return Promise.reject(new Error(__('Square payment is enabled but the secure payment form is unavailable.')));
            }

            return this._ensureSquarePaymentCard(payload)
                .then(function(state) {
                    $('#sbs-square-payment-box').show();
                    const box = document.getElementById('sbs-square-payment-box');
                    if (box) box.scrollIntoView({ behavior: 'smooth', block: 'center' });
                    const method = state.selected || 'card';
                    const paymentMethod = state.methods[method];
                    if (!paymentMethod) {
                        throw new Error(__('This Square payment method is not available on this device. Please choose another method.'));
                    }
                    if (method === 'cash_app_pay') {
                        $('#sbs-square-payment-status').text(__('Tap the Cash App Pay button above to authorize payment.'));
                        return new Promise(function() {});
                    }
                    $('#sbs-square-payment-status').text(__('Securing your payment with Square...'));
                    return paymentMethod.tokenize();
                })
                .then(function(result) {
                    if (!result || result.status !== 'OK' || !result.token) {
                        const detail = result && result.errors && result.errors.length
                            ? result.errors.map(function(e) { return e.message; }).join(' ')
                            : __('Please check your card details and try again.');
                        throw new Error(detail);
                    }
                    return self._sendSquareTokenPayment(payload, result.token);
                })
                .then(function(paymentId) {
                    $('#sbs-square-payment-status').text(__('Payment approved by Square.'));
                    return paymentId;
                })
                .catch(function(err) {
                    $('#sbs-square-payment-status').text(err && err.message ? err.message : __('Square payment failed.'));
                    self._showToast(err && err.message ? err.message : __('Square payment failed. Please try again.'), 'error');
                    throw err;
                });
        }
    }

    Object.getOwnPropertyNames(YatoonPaymentMethods.prototype).forEach(function(name) {
        if (name === 'constructor') return;
        Object.defineProperty(
            BookingForm.prototype,
            name,
            Object.getOwnPropertyDescriptor(YatoonPaymentMethods.prototype, name)
        );
    });
})(window, window.jQuery);
