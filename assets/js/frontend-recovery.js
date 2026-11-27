/* Private checkout recovery; loaded only when submitting or checking an interrupted checkout. */
(function(window,$) {
    'use strict';
    const Form=window.YatoonSquareBookingForm;
    if(!Form || !$) return;
    const __=window.wp?.i18n?.__ ? text=>window.wp.i18n.__(text,'yatoon-booking-system') : text=>text;
    const key=ref=>'yatoon-checkout:'+location.pathname+':'+ref;
    function read(ref) { try { return JSON.parse(sessionStorage.getItem(key(ref)) || 'null'); } catch(e) { return null; } }
    function store(ref,data) { sessionStorage.setItem(key(ref),JSON.stringify(data)); }
    const refundMessages = new Map([
        ['refund_pending', __('Your refund is being processed. Check this status later.')],
        ['refund_failed', __('The refund could not be completed. Contact the salon with your reference.')],
        ['resolved', __('The salon has handled this payment. Check your email or contact the salon with your reference. Do not pay again.')]
    ]);
    function rememberRefund(reference, saved, status) {
        const latest = read(reference) || saved;
        // A late payment or status response cannot reopen a refunded checkout.
        const state = latest.refundState !== 'resolved' && refundMessages.has(status.state)
            ? status.state : latest.refundState;
        if (!refundMessages.has(state)) return null;
        delete latest.payment;
        latest.refundState = state;
        store(reference, latest);
        const $squareBox = $('#sbs-square-payment-box');
        if ($squareBox.attr('data-yatoon-checkout-reference') === reference) $squareBox.hide();
        return { state, message: refundMessages.get(state) };
    }
    function post(action,payload) {
        return new Promise((resolve,reject)=>$.ajax({url:yatoonData.ajaxUrl || yatoonData.ajax_url,type:'POST',timeout:45000,data:Object.assign({},payload,{action,nonce:yatoonData.nonce}),success:json=>{ if(json?.success) { resolve(json.data); return; } const error=new Error(json?.data?.message || __('Checkout status could not be verified.')); error.data=json?.data || {}; reject(error); },error:xhr=>{ const body=xhr?.responseJSON; if(body?.data?.message) { const error=new Error(body.data.message); error.data=body.data; reject(error); return; } reject(new Error(__('The connection was interrupted. Check the checkout status before trying again.'))); }}));
    }
    Form.prototype._prepareCheckout=async function(payload) {
        let saved=read(payload.client_reference);
        if(!saved) {
            if(!window.crypto?.getRandomValues) throw new Error(__('Secure checkout is unavailable in this browser.'));
            saved={token:Array.from(crypto.getRandomValues(new Uint8Array(32)),b=>b.toString(16).padStart(2,'0')).join(''),created:Date.now()};
            try { store(payload.client_reference,saved); } catch(e) { throw new Error(__('Allow temporary browser storage before paying, so an interrupted checkout can be recovered.')); }
        }
        payload.checkout_token=saved.token;
        if (yatoonData.turnstileEnabled && typeof window.yatoonGetTurnstileToken === 'function') {
            try {
                payload.cf_turnstile_response = await window.yatoonGetTurnstileToken();
            } catch (turnstileError) {
                // Only "Strict mode" stops a checkout whose browser could not run the check.
                if (yatoonData.turnstileFailClosed) { const e=new Error(__('The security check did not complete. Please try again.')); e.data={preflight:true}; throw e; }
                payload.cf_turnstile_response = '';
            }
        }
        const status=await post('yatoon_checkout_prepare',payload);
        const refund = rememberRefund(payload.client_reference, saved, status);
        if (refund) {
            const error = new Error(refund.message);
            error.data = { refundBlocked: true, refundState: refund.state };
            throw error;
        }
        // A cached identifier is only reusable after a fresh provider verification.
        delete saved.payment;
        if(status.state==='paid_unbooked' && status.payment_field && status.payment_id) saved.payment={field:status.payment_field,id:status.payment_id};
        store(payload.client_reference,saved);
        if(status.state==='confirmed') { try { sessionStorage.removeItem(key(payload.client_reference)); } catch(e) {} throw new Error(__('This appointment is already confirmed. Check My Appointments or your confirmation email.')); }
        return saved;
    };
    Form.prototype._rememberCheckoutPayment=function(reference,field,id) {
        const saved=read(reference);
        if(saved && !saved.refundState) { saved.payment={field,id};store(reference,saved); }
    };
    Form.prototype._checkCheckoutStatus=async function(reference,$panel) {
        $panel.find('.sbs-checkout-resume').remove();
        const saved=read(reference);
        if(!saved) throw new Error(__('This browser has no recovery token. Contact the salon with your reference.'));
        const result=await post('yatoon_checkout_status',{client_reference:reference,checkout_token:saved.token});
        const refund = rememberRefund(reference, saved, result);
        if (refund) {
            $panel.find('h3').first().text(__('Checkout recovery'));
            $panel.find('.sbs-booking-recovery-message').text(refund.message);
            $panel.find('.sbs-booking-recovery-guidance, .sbs-checkout-resume, .sbs-booking-recovery-retry, .sbs-booking-recovery-edit, .sbs-paid-recovery-resolved').remove();
            const recovery = this._bookingRecoveryState;
            if (recovery?.reference === reference) {
                Object.assign(recovery, { message: refund.message, refundState: refund.state, safeToRetry: false, uncertain: true });
                this._saveSession();
            }
            return refund;
        }
        const text=result.state==='confirmed' ? __('Your appointment was confirmed. Check My Appointments or your confirmation email.')
            : result.message || __('The payment result is not confirmed yet. Check again or contact the salon before paying.');
        $panel.find('.sbs-booking-recovery-message').text(text);
        // 4.10.2: a confirmed attempt no longer blocks a new payment in this tab.
        if(result.state==='confirmed') { try { sessionStorage.removeItem(key(reference)); } catch(e) {} }
        if(result.state==='paid_unbooked' && result.payment_field && result.payment_id) {
            saved.payment={field:result.payment_field,id:result.payment_id};store(reference,saved);
            if(!$panel.find('.sbs-checkout-resume').length) $('<button/>',{type:'button',class:'sbs-checkout-resume',text:__('Resume appointment confirmation')}).appendTo($panel.find('.sbs-booking-recovery-actions')).on('click',()=>{this._clearBookingRecovery();this.submitBooking();});
        }
        return result;
    };
})(window,window.jQuery);
