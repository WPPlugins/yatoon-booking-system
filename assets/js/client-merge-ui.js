/* Shared local customer consolidation review for WordPress and staff PWA. */
(function () {
    'use strict';
    const escape = value => String(value == null ? '' : value).replace(/[&<>"']/g, char => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[char]));
    const uuid = () => window.crypto && crypto.randomUUID ? crypto.randomUUID() : 'xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx'.replace(/[xy]/g,c=>{const r=Math.random()*16|0;return (c==='x'?r:r&3|8).toString(16);});
    window.YatoonClientMerge = {
        open(options) {
            const root=options.container, base=options.client;
            const t=options.translate || (text=>text);
            const selected=new Map((options.initialProfiles || [base]).map(row=>[Number(row.id),row]));
            let target=Number(base.id), sequence=0, frozen=null;
            root.innerHTML=`<div class="ycm"><h2>${escape(t('Merge customer profiles'))}</h2><p>${escape(t('Select matching profiles for the same person. Keep one primary profile; original appointments and history are retained.'))}</p><label>${escape(t('Search customers'))}<input class="ycm-search" type="search" placeholder="${escape(t('Name, email or phone'))}"></label><div class="ycm-list" aria-live="polite"></div><div class="ycm-review"></div><p class="ycm-error" role="alert"></p><div class="ycm-actions"><button type="button" data-cm-preview>${escape(t('Preview merge'))}</button><button type="button" data-cm-cancel>${escape(t('Cancel'))}</button></div></div>`;
            const error=root.querySelector('.ycm-error'),list=root.querySelector('.ycm-list'),review=root.querySelector('.ycm-review'),preview=root.querySelector('[data-cm-preview]');
            const draw=rows=>{
                const visible=new Map(selected);rows.forEach(row=>visible.set(Number(row.id),row));
                list.innerHTML=[...visible.values()].map(row=>`<label class="ycm-row"><input type="checkbox" data-cm-id="${Number(row.id)}" ${selected.has(Number(row.id))?'checked':''} ${Number(row.id)===Number(base.id)?'disabled':''}><span><strong>${escape(row.customer_name||t('Unnamed customer'))}</strong><small>${escape(row.customer_phone||'—')} · ${escape(row.customer_email||'—')}</small><small>${Number(row.id)===Number(base.id)?escape(t('Current profile')):escape(t(row.match||'Selected profile'))} · #${Number(row.id)}</small></span></label>`).join('');
                list.querySelectorAll('[data-cm-id]').forEach(input=>input.onchange=()=>{const id=Number(input.dataset.cmId);sequence++;input.checked?selected.set(id,visible.get(id)):selected.delete(id);if(!selected.has(target))target=Number(base.id);review.textContent='';preview.disabled=selected.size<2;error.textContent='';});
                preview.disabled=selected.size<2;
            };
            const search=term=>{const current=++sequence;options.request('candidates',{client_id:base.id,term}).done(resp=>{if(!root.isConnected||current!==sequence)return;if(!resp.success){error.textContent=resp.data&&resp.data.message||t('Could not load matching profiles.');return;}draw(resp.data.clients||[]);}).fail(()=>{if(current===sequence)error.textContent=t('Could not load matching profiles. Try searching again.');});};
            let timer;root.querySelector('.ycm-search').oninput=event=>{clearTimeout(timer);timer=setTimeout(()=>search(event.target.value.trim()),250);};
            root.querySelector('[data-cm-cancel]').onclick=()=>{sequence++;options.cancel();};
            const choosePrimary=()=>{
                review.innerHTML=`<h3>${escape(t('Choose the profile to keep'))}</h3>${[...selected.values()].map(row=>`<label class="ycm-primary"><input type="radio" name="ycm-primary" value="${Number(row.id)}" ${Number(row.id)===target?'checked':''}><span>${escape(row.customer_name||t('Unnamed customer'))}<small>${escape(row.customer_phone||'—')} · ${escape(row.customer_email||'—')}</small></span></label>`).join('')}<button type="button" data-cm-review>${escape(t('Review selected profiles'))}</button>`;
                review.querySelectorAll('[name="ycm-primary"]').forEach(input=>input.onchange=()=>{target=Number(input.value);});
                review.querySelector('[data-cm-review]').onclick=()=>{
                    const ids=[...selected.keys()].sort((a,b)=>a-b), requestSequence=++sequence;error.textContent='';preview.disabled=true;review.querySelector('[data-cm-review]').disabled=true;
                    options.request('preview',{ids,target_id:target}).done(resp=>{if(!root.isConnected || requestSequence!==sequence)return;preview.disabled=false;if(!resp.success){error.textContent=resp.data&&resp.data.message||t('Could not preview merge.');choosePrimary();return;}
                        const plan=resp.data,keep=plan.clients.find(row=>Number(row.id)===Number(plan.target_id));
                        review.innerHTML=`<div class="ycm-summary"><h3>${escape(t('Keep'))}: ${escape(keep.customer_name)}</h3><p>${escape(keep.customer_phone||'—')} · ${escape(keep.customer_email||'—')}</p><div class="ycm-profiles">${plan.clients.map(row=>`<p><strong>${escape(row.customer_name || t('Unnamed customer'))}</strong> · #${Number(row.id)}<small>${escape(row.customer_phone || '—')} · ${escape(row.customer_email || '—')}${options.showPoints ? ' · ' + Number(row.loyalty_points || 0) + ' pts' : ''}</small></p>`).join('')}</div>${options.showPoints?`<strong>${Number(plan.balance).toLocaleString()} ${escape(t('points after merge'))}</strong><p>${escape(t(plan.points_note))}</p>`:''}<p>${escape(t('Notes, preferences, visit history and linked local records will be combined. Original appointment contact details stay unchanged.'))}</p><p>${escape(t('Square and other provider accounts are not merged by this operation.'))}</p><label class="ycm-confirm"><input type="checkbox" data-cm-confirm>${escape(t('I checked these profiles belong to the same person. A shared household phone is not enough.'))}</label><button type="button" data-cm-save disabled>${escape(t('Merge profiles'))}</button><button type="button" data-cm-back>${escape(t('Back'))}</button></div>`;
                        const save=review.querySelector('[data-cm-save]');review.querySelector('[data-cm-confirm]').onchange=event=>save.disabled=!event.target.checked;
                        review.querySelector('[data-cm-back]').onclick=()=>{frozen=null;choosePrimary();};
                        save.onclick=()=>{
                            if(!frozen)frozen={ids:plan.ids || ids,target_id:plan.target_id,fingerprint:plan.fingerprint,operation_id:uuid(),confirmed:1};
                            sequence++;save.disabled=true;root.querySelectorAll('input,[data-cm-preview],[data-cm-back]').forEach(element=>element.disabled=true);error.textContent='';
                            const retry=message=>{error.textContent=message;save.disabled=false;save.textContent=t('Retry same merge');};
                            options.request('commit',frozen).done(result=>{if(!root.isConnected)return;if(result.success){sequence++;options.complete(result.data,ids);}else retry(result.data&&result.data.message||t('Merge was not confirmed. Retry the same request or cancel and refresh.'));}).fail(()=>retry(t('No response received. Retry this same merge to check its saved receipt; do not start another merge.')));
                        };
                    }).fail(()=>{if(requestSequence!==sequence)return;preview.disabled=false;error.textContent=t('Preview could not be loaded. Try again.');choosePrimary();});
                };
            };
            preview.onclick=choosePrimary;draw([]);search('');
        }
    };
})();
