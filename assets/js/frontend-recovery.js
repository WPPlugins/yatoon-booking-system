/* Private checkout recovery; loaded only when submitting or checking an interrupted checkout. */
(function(window,$) {
    'use strict';
    const Form=window.YatoonSquareBookingForm;
    if(!Form || !$) return;
    const __=window.wp?.i18n?.__ ? text=>window.wp.i18n.__(text,'yatoon-booking-system') : text=>text;
    const key=ref=>'yatoon-checkout:'+location.pathname+':'+ref;
    function read(ref) { try { return JSON.parse(sessionStorage.getItem(key(ref)) || 'null'); } catch(e) { return null; } }
    function store(ref,data) { sessionStorage.setItem(key(ref),JSON.stringify(data)); }
    function post(action,payload) {
        return new Promise((resolve,reject)=>$.ajax({url:yatoonData.ajaxUrl || yatoonData.ajax_url,type:'POST',timeout:45000,data:Object.assign({},payload,{action,nonce:yatoonData.nonce}),success:json=>json?.success ? resolve(json.data) : reject(new Error(json?.data?.message || __('Checkout status could not be verified.'))),error:()=>reject(new Error(__('The connection was interrupted. Check the checkout status before trying again.')))}));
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
            payload.cf_turnstile_response = await window.yatoonGetTurnstileToken();
        }
        const status=await post('yatoon_checkout_prepare',payload);
        // A cached identifier is only reusable after a fresh provider verification.
        delete saved.payment;
        if(status.state==='paid_unbooked' && status.payment_field && status.payment_id) saved.payment={field:status.payment_field,id:status.payment_id};
        store(payload.client_reference,saved);
        if(status.state==='confirmed') throw new Error(__('This appointment is already confirmed. Check My Appointments or your confirmation email.'));
        return saved;
    };
    Form.prototype._rememberCheckoutPayment=function(reference,field,id) {
        const saved=read(reference);
        if(saved) { saved.payment={field,id};store(reference,saved); }
    };
    Form.prototype._checkCheckoutStatus=async function(reference,$panel) {
        const saved=read(reference);
        if(!saved) throw new Error(__('This browser has no recovery token. Contact the salon with your reference.'));
        const result=await post('yatoon_checkout_status',{client_reference:reference,checkout_token:saved.token});
        const text=result.state==='confirmed' ? __('Your appointment was confirmed. Check My Appointments or your confirmation email.')
            : result.message || __('The payment result is not confirmed yet. Check again or contact the salon before paying.');
        $panel.find('.sbs-booking-recovery-message').text(text);
        if(result.state==='paid_unbooked') {
            saved.payment={field:result.payment_field,id:result.payment_id};store(reference,saved);
            if(!$panel.find('.sbs-checkout-resume').length) $('<button/>',{type:'button',class:'sbs-checkout-resume',text:__('Resume appointment confirmation')}).appendTo($panel.find('.sbs-booking-recovery-actions')).on('click',()=>{this._clearBookingRecovery();this.submitBooking();});
        }
        return result;
    };
})(window,window.jQuery);
