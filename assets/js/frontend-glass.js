/* Scroll reveal affects the decorative surface; labels and controls remain sharp. */
(function(){
    'use strict';
    const media=window.matchMedia('(prefers-reduced-motion: reduce)');
    if(media.matches || !window.IntersectionObserver) return;
    const selector='.sbs-booking-container .sbs-service-card,.sbs-booking-container .sbs-service-item';
    const observe=new IntersectionObserver(entries=>entries.forEach(entry=>{
        const progress=Math.min(1,entry.intersectionRatio*1.4);
        entry.target.style.setProperty('--yatoon-reveal',String(progress));
        if(progress===1) observe.unobserve(entry.target);
    }),{threshold:[0,.15,.3,.45,.6,.75,1]});
    function scan(){document.querySelectorAll(selector).forEach(card=>{
        if(card.classList.contains('yatoon-glass-card')) return;
        card.classList.add('yatoon-glass-card');
        const surface=document.createElement('span');surface.className='yatoon-glass-surface';surface.setAttribute('aria-hidden','true');card.appendChild(surface);observe.observe(card);
    });}
    scan();const root=document.querySelector('.sbs-booking-container');
    if(root)new MutationObserver(scan).observe(root,{childList:true,subtree:true});
    media.addEventListener?.('change',event=>{if(event.matches){observe.disconnect();document.querySelectorAll('.yatoon-glass-card').forEach(card=>card.style.setProperty('--yatoon-reveal','1'));}});
})();
