/* Weekly default and date-scoped exceptions; the latter never mutate the default. */
(function () {
    'use strict';
    const keys=['mon','tue','wed','thu','fri','sat','sun'], names=['Monday','Tuesday','Wednesday','Thursday','Friday','Saturday','Sunday'];
    const escape=value=>String(value==null?'':value).replace(/[&<>"']/g,c=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
    const decode=value=>{if(typeof value==='string'){try{return JSON.parse(value);}catch(e){return null;}}return value;};
    window.YatoonStaffHours={
        mount(root,options) {
            const t=options.translate || (text=>text), square=options.platform==='square';
            const weekly=decode(options.weekly), dates=decode(options.overrides)||[], business=decode(options.businessHours)||{};
            const mode=options.mode==='custom'?'custom':options.mode==='inherit'?'inherit':square?'inherit':weekly?'custom':'inherit';
            root.innerHTML=`<div class="ysh"><label class="ysh-source">${escape(t('Default schedule source'))}<select data-hours-mode><option value="inherit">${escape(t(square?'Use Square availability':'Use salon business hours'))}</option><option value="custom">${escape(t(square?'Apply additional Yatoon weekly hours':'Use custom weekly hours'))}</option></select></label><p class="ysh-help">${escape(t(square?'Square controls available appointments. Yatoon hours and dated changes only limit bookings made through Yatoon; they do not change your Square calendar or open unavailable Square times.':'Appointments must fit both the employee hours and the salon business hours.'))}</p>${square?`<a href="https://squareup.com/help/us/en/article/8443-manage-staff-schedules-and-availability-with-square-appointments" target="_blank" rel="noopener noreferrer">${escape(t('Manage recurring and one-time availability in Square'))} ↗</a>`:''}<section class="ysh-weekly"><h3>${escape(t('Recurring weekly hours'))}</h3><p class="ysh-help">${escape(t('Repeats every week. Each day can have its own hours and breaks.'))}</p><div class="ysh-days"></div></section><section class="ysh-once"><h3>${escape(t('One-time changes'))}</h3><p class="ysh-help">${escape(t('Replaces the default hours only on the selected date. Other dates automatically keep the recurring schedule. Blocked times still apply.'))}</p><p class="ysh-zone">${escape(t('Dates and times use the appointment location’s timezone.'))}</p><div class="ysh-dates"></div><button type="button" data-hours-add-date>${escape(t('+ Add one-time change'))}</button></section></div>`;
            const select=root.querySelector('[data-hours-mode]');select.value=mode;
            const addRange=(container,segment,label)=>{
                const row=document.createElement('div');row.className='ysh-range';
                row.innerHTML=`<label>${escape(t('Start'))}<input type="time" data-hours-start value="${escape(segment.start||'09:00')}" aria-label="${escape(label+' '+t('start time'))}" required></label><span aria-hidden="true">–</span><label>${escape(t('End'))}<input type="time" data-hours-end value="${escape(segment.end||'18:00')}" aria-label="${escape(label+' '+t('end time'))}" required></label><button type="button" data-hours-remove-range aria-label="${escape(t('Remove time range')+' '+label)}">${escape(t('Remove'))}</button>`;
                row.querySelector('[data-hours-remove-range]').onclick=()=>{row.remove();};container.appendChild(row);
            };
            const dayBody=(row,day,label)=>{
                const checked=!!day.open;
                row.innerHTML=`<label class="ysh-toggle"><input type="checkbox" data-hours-open ${checked?'checked':''}> <span>${escape(label)}</span></label><span class="ysh-closed">${escape(t('Unavailable'))}</span><div class="ysh-shifts"><div class="ysh-ranges"></div><button type="button" data-hours-add-range>${escape(t('+ Add time range'))}</button></div>`;
                const container=row.querySelector('.ysh-ranges');
                const shifts=Array.isArray(day.segments)&&day.segments.length?day.segments:[{start:day.start||'09:00',end:day.end||'18:00'}];
                shifts.forEach(shift=>addRange(container,shift,label));
                const update=()=>{row.classList.toggle('is-closed',!row.querySelector('[data-hours-open]').checked);};
                row.querySelector('[data-hours-open]').onchange=update;
                row.querySelector('[data-hours-add-range]').onclick=()=>addRange(container,{start:'13:00',end:'18:00'},label);update();
            };
            keys.forEach((key,index)=>{
                const row=document.createElement('div');row.className='ysh-day';row.dataset.hoursDay=key;
                dayBody(row,weekly&&weekly[key]?weekly[key]:business[key]||{open:index<5,start:'09:00',end:'18:00'},t(names[index]));root.querySelector('.ysh-days').appendChild(row);
            });
            const addDate=day=>{
                const row=document.createElement('div');row.className='ysh-date';
                row.innerHTML=`<div class="ysh-date-top"><label>${escape(t('Date'))}<input type="date" data-hours-date value="${escape(day.date||'')}" required></label><span class="ysh-expired" hidden>${escape(t('Past date — default hours have resumed'))}</span><button type="button" data-hours-remove-date>${escape(t('Remove change'))}</button></div><div class="ysh-date-body"></div><label class="ysh-note">${escape(t('Note (optional)'))}<input type="text" data-hours-note maxlength="255" value="${escape(day.note||'')}" placeholder="${escape(t('For example, early finish'))}"></label>`;
                dayBody(row.querySelector('.ysh-date-body'),day,t('Available on this date'));
                const expire=()=>row.querySelector('.ysh-expired').hidden=!(options.today && row.querySelector('[data-hours-date]').value && row.querySelector('[data-hours-date]').value<options.today);
                row.querySelector('[data-hours-date]').onchange=expire;expire();row.querySelector('[data-hours-remove-date]').onclick=()=>row.remove();root.querySelector('.ysh-dates').appendChild(row);
            };
            dates.forEach(addDate);root.querySelector('[data-hours-add-date]').onclick=()=>addDate({open:true,segments:[{start:'09:00',end:'18:00'}]});
            const sourceChanged=()=>root.querySelector('.ysh-weekly').hidden=select.value!=='custom';select.onchange=sourceChanged;sourceChanged();
            const readDay=(row,label)=>{
                const open=row.querySelector('[data-hours-open]').checked;
                const segments=open?[...row.querySelectorAll('.ysh-range')].map(range=>({start:range.querySelector('[data-hours-start]').value,end:range.querySelector('[data-hours-end]').value})):[];
                if(open && (!segments.length || segments.length>8 || segments.some(s=>!s.start||!s.end||s.start>=s.end))){throw new Error(label+': '+t('Enter one to eight valid time ranges, with each end after its start.'));}
                segments.sort((a,b)=>a.start.localeCompare(b.start));for(let i=1;i<segments.length;i++){if(segments[i].start<segments[i-1].end){throw new Error(label+': '+t('Time ranges must not overlap.'));}}
                return {open:open?1:0,segments};
            };
            return {
                serialize() {
                    const weekly={};if(select.value==='custom'){root.querySelectorAll('[data-hours-day]').forEach((row,index)=>weekly[row.dataset.hoursDay]=readDay(row,t(names[index])));}
                    const seen=new Set(),overrides=[];
                    root.querySelectorAll('.ysh-date').forEach(row=>{
                        const date=row.querySelector('[data-hours-date]').value;
                        if(!date || seen.has(date)){throw new Error(t('Each one-time change needs a valid, unique date.'));}seen.add(date);
                        overrides.push({date,...readDay(row.querySelector('.ysh-date-body'),date),note:row.querySelector('[data-hours-note]').value.trim()});
                    });
                    if(overrides.length>366){throw new Error(t('Choose up to 366 dated changes.'));}
                    return {mode:select.value,weekly,overrides};
                }
            };
        }
    };
})();
