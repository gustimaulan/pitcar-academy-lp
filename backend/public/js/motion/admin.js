import{a as L,b as F,c as I,d as S,e as P,f as T,g as B}from"./chunks/chunk-PWTOTBRS.js";import"./chunks/chunk-6DHFEWGX.js";var U=540,H="pa-motion-style",Y=`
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
.pa-poster{max-width:24rem}
@media (prefers-reduced-motion:reduce){.pa-motion-spin{animation:none!important}}
@keyframes pa-motion-spin{to{transform:rotate(360deg)}}
.pa-motion-spin{animation:pa-motion-spin 1s linear infinite}
`,K={play:'<path d="M7 5v14l11-7z"/>',pause:'<path d="M8 5v14M16 5v14"/>',again:'<path d="M4 4v6h6"/><path d="M5.5 15a7 7 0 1 0 1.6-7.3L4 10"/>',down:'<path d="M12 4v11"/><path d="m7 10 5 5 5-5"/><path d="M5 20h14"/>',image:'<path d="M4 5h16v14H4z"/><path d="m4 16 5-5 4 4 2-2 5 5"/><path d="M15 9h.01"/>',wait:'<path d="M12 3a9 9 0 1 0 9 9"/>'},l=(t,e=!1)=>`<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="square" stroke-linejoin="miter" aria-hidden="true"${e?' class="pa-motion-spin"':""}>${K[t]}</svg>`;function R(){if(document.getElementById(H))return;let t=document.createElement("style");t.id=H,t.textContent=Y,document.head.appendChild(t)}async function z(t){if(!document.fonts)return;let e=[["Barlow Condensed","600","barlow-condensed-600.woff2"],["Barlow Condensed","700","barlow-condensed-700.woff2"],["Inter Variable","400 700","inter-variable.woff2"]];t&&await Promise.all(e.map(async([a,n,o])=>{if(!document.fonts.check(`${n.split(" ")[0]} 40px "${a}"`))try{let d=new FontFace(a,`url(${new URL(o,t)}) format("woff2")`,{weight:n});document.fonts.add(await d.load())}catch{}})),await Promise.all(['600 40px "Barlow Condensed"','700 40px "Barlow Condensed"','500 40px "Inter Variable"','600 40px "Inter Variable"'].map(a=>document.fonts.load(a).catch(()=>null)))}function E(t,e){let a=document.createElement("a");a.href=URL.createObjectURL(t),a.download=e,document.body.appendChild(a),a.click(),a.remove(),setTimeout(()=>URL.revokeObjectURL(a.href),4e3)}var V=t=>new Promise((e,a)=>t.toBlob(n=>n?e(n):a(new Error("Gambar gagal dibuat.")),"image/png")),O=t=>(t.judul||"motion").toLowerCase().replace(/[^a-z0-9]+/g,"-").replace(/^-|-$/g,"")||"motion";function W(t,e,a={}){R();let[n,o]=L[e.format]||L.story,d=U,b=Math.round(U*o/n),i=I(e),f=window.matchMedia?.("(prefers-reduced-motion: reduce)").matches,m=i.total.toFixed(1).replace(".",",");t.innerHTML=`
    <figure class="pa-motion">
      <div class="pa-motion-stage" style="aspect-ratio:${n} / ${o}">
        <canvas width="${d}" height="${b}" role="img"></canvas>
      </div>
      <figcaption class="pa-motion-bar">
        <button type="button" class="pa-motion-btn" data-act="toggle" aria-pressed="false">${l("play")}<span>Putar</span></button>
        <button type="button" class="pa-motion-btn" data-act="again">${l("again")}<span>Dari awal</span></button>
        <button type="button" class="pa-motion-btn" data-act="png">${l("image")}<span>Unduh PNG</span></button>
        <button type="button" class="pa-motion-btn" data-act="download">${l("down")}<span>Unduh MP4</span></button>
        <span class="pa-motion-meta">${F[e.format]||""} \xB7 ${m} dtk</span>
      </figcaption>
      <p class="pa-motion-error" role="alert" hidden></p>
    </figure>`;let s=t.querySelector("canvas");s.setAttribute("aria-label",`Motion: ${B(e)}`);let N=s.getContext("2d"),h=t.querySelector('[data-act="toggle"]'),u=t.querySelector('[data-act="download"]'),g=t.querySelector(".pa-motion-error"),p=0,w=0,y=0,c=!1,v=!0,x=null,$=()=>P(N,e,i,p,d,b),A=()=>{h.setAttribute("aria-pressed",String(c)),h.innerHTML=`${l(c?"pause":"play")}<span>${c?"Jeda":"Putar"}</span>`},q=r=>{p=(r-w)/1e3%(i.total+1),$(),y=requestAnimationFrame(q)},M=()=>{c||!v||(c=!0,w=performance.now()-p*1e3,y=requestAnimationFrame(q),A())},k=()=>{c=!1,cancelAnimationFrame(y),A()};return h.addEventListener("click",()=>c?k():M()),t.querySelector('[data-act="again"]').addEventListener("click",()=>{p=0,w=performance.now(),c?$():M()}),t.querySelector('[data-act="png"]').addEventListener("click",async()=>{g.hidden=!0;try{let r=document.createElement("canvas");r.width=n,r.height=o,P(r.getContext("2d"),e,i,p<.3?S(i):Math.min(p,i.total),n,o),E(await V(r),`${O(e)}.png`)}catch(r){g.textContent=r?.message||"Gambar gagal dibuat.",g.hidden=!1}}),u.addEventListener("click",async()=>{g.hidden=!0,u.disabled=!0;let r=u.querySelector("span");u.firstElementChild.outerHTML=l("wait",!0),r.textContent="Membuat video 0%";try{let{exportVideo:C}=await import("./chunks/export-LXH7G6UL.js"),{blob:D,ext:J}=await C(e,_=>{r.textContent=`Membuat video ${Math.round(_*100)}%`});E(D,`${O(e)}.${J}`)}catch(C){g.textContent=C?.message||"Video gagal dibuat.",g.hidden=!1}finally{u.disabled=!1,u.firstElementChild.outerHTML=l("down"),r.textContent="Unduh MP4"}}),z(a.fontBase).then(()=>{v&&(p=f?S(i):0,$(),!f&&(x=new IntersectionObserver(([r])=>r.isIntersecting?M():k(),{threshold:.4}),x.observe(s)))}),()=>{v=!1,k(),x?.disconnect()}}function j(t,e,a={}){R();let n=e.width||1024,o=e.height||1024;t.innerHTML=`
    <figure class="pa-motion pa-poster">
      <div class="pa-motion-stage" style="aspect-ratio:${n} / ${o}">
        <canvas width="${n}" height="${o}" role="img"></canvas>
      </div>
      <figcaption class="pa-motion-bar">
        <button type="button" class="pa-motion-btn" data-act="png" disabled>${l("down")}<span>Unduh PNG</span></button>
        <span class="pa-motion-meta">Poster \xB7 ${n}x${o}</span>
      </figcaption>
      <p class="pa-motion-error" role="alert" hidden></p>
    </figure>`;let d=t.querySelector("canvas");d.setAttribute("aria-label",`Poster: ${e.text||"Pitcar Academy"}`);let b=t.querySelector('[data-act="png"]'),i=t.querySelector(".pa-motion-error"),f=s=>{i.textContent=s,i.hidden=!1},m=new Image;m.decoding="async",m.onload=async()=>{e.logo&&await z(a.fontBase);let s=d.getContext("2d");s.drawImage(m,0,0,n,o),e.logo&&T(s,n,o),b.disabled=!1},m.onerror=()=>f("Poster tidak bisa dimuat. Muat ulang halaman."),m.src=e.src,b.addEventListener("click",async()=>{i.hidden=!0;try{E(await V(d),`${e.name||"poster-pitcar-academy"}.png`)}catch(s){f(s?.message||"Gambar gagal dibuat.")}})}var Q=new URL("./fonts/",import.meta.url),X=[["data-pa-motion",W,"Motion tidak bisa ditampilkan."],["data-pa-poster",j,"Poster tidak bisa ditampilkan."]];function G(t=document){for(let[e,a,n]of X)t.querySelectorAll(`[${e}]:not([data-pa-mounted])`).forEach(o=>{o.setAttribute("data-pa-mounted","");try{a(o,JSON.parse(o.getAttribute(e)),{fontBase:Q})}catch{o.textContent=n}})}G();new MutationObserver(()=>G()).observe(document.body,{childList:!0,subtree:!0});
