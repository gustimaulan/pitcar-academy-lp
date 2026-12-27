import{a as $,b as E,c as F,d as q,e as T,f as I}from"./chunks/chunk-4TINPGW5.js";import"./chunks/chunk-6DHFEWGX.js";var P=540,B="pa-motion-style",W=`
.pa-motion{margin:0;max-width:20rem;border:1px solid rgba(128,128,128,.4);background:transparent;color:inherit}
.pa-motion-stage{position:relative;background:#0A0A0A}
.pa-motion-stage canvas{display:block;width:100%;height:100%}
.pa-motion-bar{display:flex;flex-wrap:wrap;align-items:center;gap:.25rem;padding:.375rem;border-top:1px solid rgba(128,128,128,.4)}
.pa-motion-btn{display:inline-flex;align-items:center;gap:.375rem;min-height:2.75rem;padding:0 .625rem;border:1px solid transparent;border-radius:0;background:transparent;color:inherit;font:inherit;font-size:.8125rem;font-weight:600;cursor:pointer}
.pa-motion-btn:hover{border-color:rgba(128,128,128,.5)}
.pa-motion-btn:active{background:rgba(128,128,128,.15)}
.pa-motion-btn:focus-visible{outline:3px solid #CC0000;outline-offset:1px}
.pa-motion-btn:disabled{cursor:not-allowed;opacity:.55}
.pa-motion-btn svg{width:.875rem;height:.875rem;flex:none}
.pa-motion-meta{margin-left:auto;padding:0 .375rem;font-size:.75rem;font-variant-numeric:tabular-nums;opacity:.75}
.pa-motion-error{margin:0;padding:.5rem .75rem;border-top:1px solid rgba(128,128,128,.4);font-size:.8125rem;color:#CC0000}
.dark .pa-motion-error{color:#FF6464}
@media (min-width:640px){.pa-motion-btn{min-height:2.25rem}}
@media (prefers-reduced-motion:reduce){.pa-motion-spin{animation:none!important}}
@keyframes pa-motion-spin{to{transform:rotate(360deg)}}
.pa-motion-spin{animation:pa-motion-spin 1s linear infinite}
`,N={play:'<path d="M7 5v14l11-7z"/>',pause:'<path d="M8 5v14M16 5v14"/>',again:'<path d="M4 4v6h6"/><path d="M5.5 15a7 7 0 1 0 1.6-7.3L4 10"/>',down:'<path d="M12 4v11"/><path d="m7 10 5 5 5-5"/><path d="M5 20h14"/>',wait:'<path d="M12 3a9 9 0 1 0 9 9"/>'},s=(t,e=!1)=>`<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="square" stroke-linejoin="miter" aria-hidden="true"${e?' class="pa-motion-spin"':""}>${N[t]}</svg>`;function D(){if(document.getElementById(B))return;let t=document.createElement("style");t.id=B,t.textContent=W,document.head.appendChild(t)}async function J(t){if(!document.fonts)return;let e=[["Barlow Condensed","600","barlow-condensed-600.woff2"],["Barlow Condensed","700","barlow-condensed-700.woff2"],["Inter Variable","400 700","inter-variable.woff2"]];t&&await Promise.all(e.map(async([a,d,c])=>{if(!document.fonts.check(`${d.split(" ")[0]} 40px "${a}"`))try{let m=new FontFace(a,`url(${new URL(c,t)}) format("woff2")`,{weight:d});document.fonts.add(await m.load())}catch{}})),await Promise.all(['600 40px "Barlow Condensed"','700 40px "Barlow Condensed"','500 40px "Inter Variable"','600 40px "Inter Variable"'].map(a=>document.fonts.load(a).catch(()=>null)))}var _=t=>(t.judul||"motion").toLowerCase().replace(/[^a-z0-9]+/g,"-").replace(/^-|-$/g,"")||"motion";function R(t,e,a={}){D();let[d,c]=$[e.format]||$.story,m=P,k=Math.round(P*c/d),p=F(e),L=window.matchMedia?.("(prefers-reduced-motion: reduce)").matches,O=p.total.toFixed(1).replace(".",",");t.innerHTML=`
    <figure class="pa-motion">
      <div class="pa-motion-stage" style="aspect-ratio:${d} / ${c}">
        <canvas width="${m}" height="${k}" role="img"></canvas>
      </div>
      <figcaption class="pa-motion-bar">
        <button type="button" class="pa-motion-btn" data-act="toggle" aria-pressed="false">${s("play")}<span>Putar</span></button>
        <button type="button" class="pa-motion-btn" data-act="again">${s("again")}<span>Dari awal</span></button>
        <button type="button" class="pa-motion-btn" data-act="download">${s("down")}<span>Unduh MP4</span></button>
        <span class="pa-motion-meta">${E[e.format]||""} \xB7 ${O} dtk</span>
      </figcaption>
      <p class="pa-motion-error" role="alert" hidden></p>
    </figure>`;let u=t.querySelector("canvas");u.setAttribute("aria-label",`Motion: ${I(e)}`);let H=u.getContext("2d"),f=t.querySelector('[data-act="toggle"]'),r=t.querySelector('[data-act="download"]'),b=t.querySelector(".pa-motion-error"),l=0,g=0,h=0,o=!1,w=!0,y=null,v=()=>T(H,e,p,l,m,k),S=()=>{f.setAttribute("aria-pressed",String(o)),f.innerHTML=`${s(o?"pause":"play")}<span>${o?"Jeda":"Putar"}</span>`},A=n=>{l=(n-g)/1e3%(p.total+1),v(),h=requestAnimationFrame(A)},x=()=>{o||!w||(o=!0,g=performance.now()-l*1e3,h=requestAnimationFrame(A),S())},M=()=>{o=!1,cancelAnimationFrame(h),S()};return f.addEventListener("click",()=>o?M():x()),t.querySelector('[data-act="again"]').addEventListener("click",()=>{l=0,g=performance.now(),o?v():x()}),r.addEventListener("click",async()=>{b.hidden=!0,r.disabled=!0;let n=r.querySelector("span");r.firstElementChild.outerHTML=s("wait",!0),n.textContent="Membuat video 0%";try{let{exportVideo:C}=await import("./chunks/export-S3QQ6KAG.js"),{blob:V,ext:j}=await C(e,z=>{n.textContent=`Membuat video ${Math.round(z*100)}%`}),i=document.createElement("a");i.href=URL.createObjectURL(V),i.download=`${_(e)}.${j}`,document.body.appendChild(i),i.click(),i.remove(),setTimeout(()=>URL.revokeObjectURL(i.href),4e3)}catch(C){b.textContent=C?.message||"Video gagal dibuat.",b.hidden=!1}finally{r.disabled=!1,r.firstElementChild.outerHTML=s("down"),n.textContent="Unduh MP4"}}),J(a.fontBase).then(()=>{w&&(l=L?q(p):0,v(),!L&&(y=new IntersectionObserver(([n])=>n.isIntersecting?x():M(),{threshold:.4}),y.observe(u)))}),()=>{w=!1,M(),y?.disconnect()}}var Y=new URL("./fonts/",import.meta.url);function U(t=document){t.querySelectorAll("[data-pa-motion]:not([data-pa-mounted])").forEach(e=>{e.setAttribute("data-pa-mounted","");try{R(e,JSON.parse(e.getAttribute("data-pa-motion")),{fontBase:Y})}catch{e.textContent="Motion tidak bisa ditampilkan."}})}U();new MutationObserver(()=>U()).observe(document.body,{childList:!0,subtree:!0});
