// The motion player, without a framework, so the class page (Astro) and the admin (Filament) share it:
// a canvas preview that plays while on screen, Jeda/Putar, Dari awal, and Unduh MP4 made in the browser.
import { FORMATS, LABELS, allText, drawFrame, stampWordmark, stillTime, timeline } from './render.js'

const PREVIEW_W = 540
const STYLE_ID = 'pa-motion-style'
const CSS = `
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
`

const ICONS = {
  play: '<path d="M7 5v14l11-7z"/>',
  pause: '<path d="M8 5v14M16 5v14"/>',
  again: '<path d="M4 4v6h6"/><path d="M5.5 15a7 7 0 1 0 1.6-7.3L4 10"/>',
  down: '<path d="M12 4v11"/><path d="m7 10 5 5 5-5"/><path d="M5 20h14"/>',
  image: '<path d="M4 5h16v14H4z"/><path d="m4 16 5-5 4 4 2-2 5 5"/><path d="M15 9h.01"/>',
  wait: '<path d="M12 3a9 9 0 1 0 9 9"/>',
}
const icon = (name, spin = false) => `<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="square" stroke-linejoin="miter" aria-hidden="true"${spin ? ' class="pa-motion-spin"' : ''}>${ICONS[name]}</svg>`

function injectStyle() {
  if (document.getElementById(STYLE_ID)) return
  const style = document.createElement('style')
  style.id = STYLE_ID
  style.textContent = CSS
  document.head.appendChild(style)
}

/** Loads the two typefaces when the page has not, from fontBase (the admin ships its own copies). */
async function ensureFonts(fontBase) {
  if (!document.fonts) return
  const need = [['Barlow Condensed', '600', 'barlow-condensed-600.woff2'], ['Barlow Condensed', '700', 'barlow-condensed-700.woff2'], ['Inter Variable', '400 700', 'inter-variable.woff2']]
  if (fontBase) {
    await Promise.all(need.map(async ([family, weight, file]) => {
      if (document.fonts.check(`${weight.split(' ')[0]} 40px "${family}"`)) return
      try {
        const face = new FontFace(family, `url(${new URL(file, fontBase)}) format("woff2")`, { weight })
        document.fonts.add(await face.load())
      } catch { /* the fallback stack still draws */ }
    }))
  }
  await Promise.all(['600 40px "Barlow Condensed"', '700 40px "Barlow Condensed"', '500 40px "Inter Variable"', '600 40px "Inter Variable"'].map((f) => document.fonts.load(f).catch(() => null)))
}

function save(blob, name) {
  const a = document.createElement('a')
  a.href = URL.createObjectURL(blob)
  a.download = name
  document.body.appendChild(a)
  a.click()
  a.remove()
  setTimeout(() => URL.revokeObjectURL(a.href), 4000)
}

const pngOf = (canvas) => new Promise((resolve, reject) => canvas.toBlob((b) => (b ? resolve(b) : reject(new Error('Gambar gagal dibuat.'))), 'image/png'))

const fileName = (spec) => (spec.judul || 'motion').toLowerCase().replace(/[^a-z0-9]+/g, '-').replace(/^-|-$/g, '') || 'motion'

/**
 * Builds the player inside el. Returns a function that stops it.
 * options.fontBase: URL of a folder with the woff2 files, for pages that do not load the typefaces.
 */
export function mountMotion(el, spec, options = {}) {
  injectStyle()
  const [W, H] = FORMATS[spec.format] || FORMATS.story
  const PW = PREVIEW_W
  const PH = Math.round((PREVIEW_W * H) / W)
  const tl = timeline(spec)
  const reduce = window.matchMedia?.('(prefers-reduced-motion: reduce)').matches
  const seconds = tl.total.toFixed(1).replace('.', ',')

  el.innerHTML = `
    <figure class="pa-motion">
      <div class="pa-motion-stage" style="aspect-ratio:${W} / ${H}">
        <canvas width="${PW}" height="${PH}" role="img"></canvas>
      </div>
      <figcaption class="pa-motion-bar">
        <button type="button" class="pa-motion-btn" data-act="toggle" aria-pressed="false">${icon('play')}<span>Putar</span></button>
        <button type="button" class="pa-motion-btn" data-act="again">${icon('again')}<span>Dari awal</span></button>
        <button type="button" class="pa-motion-btn" data-act="png">${icon('image')}<span>Unduh PNG</span></button>
        <button type="button" class="pa-motion-btn" data-act="download">${icon('down')}<span>Unduh MP4</span></button>
        <span class="pa-motion-meta">${LABELS[spec.format] || ''} · ${seconds} dtk</span>
      </figcaption>
      <p class="pa-motion-error" role="alert" hidden></p>
    </figure>`
  const canvas = el.querySelector('canvas')
  canvas.setAttribute('aria-label', `Motion: ${allText(spec)}`)
  const ctx = canvas.getContext('2d')
  const toggle = el.querySelector('[data-act="toggle"]')
  const download = el.querySelector('[data-act="download"]')
  const error = el.querySelector('.pa-motion-error')

  let time = 0
  let begun = 0
  let raf = 0
  let playing = false
  let alive = true
  let observer = null

  const draw = () => drawFrame(ctx, spec, tl, time, PW, PH)
  const setToggle = () => {
    toggle.setAttribute('aria-pressed', String(playing))
    toggle.innerHTML = `${icon(playing ? 'pause' : 'play')}<span>${playing ? 'Jeda' : 'Putar'}</span>`
  }
  const loop = (now) => {
    time = ((now - begun) / 1000) % (tl.total + 1) // one second of rest before it repeats
    draw()
    raf = requestAnimationFrame(loop)
  }
  const play = () => {
    if (playing || !alive) return
    playing = true
    begun = performance.now() - time * 1000
    raf = requestAnimationFrame(loop)
    setToggle()
  }
  const pause = () => {
    playing = false
    cancelAnimationFrame(raf)
    setToggle()
  }

  toggle.addEventListener('click', () => (playing ? pause() : play()))
  el.querySelector('[data-act="again"]').addEventListener('click', () => {
    time = 0
    begun = performance.now()
    if (!playing) play()
    else draw()
  })
  // The frame on screen, at full size: pause on the scene you want, then save it.
  el.querySelector('[data-act="png"]').addEventListener('click', async () => {
    error.hidden = true
    try {
      const full = document.createElement('canvas')
      full.width = W
      full.height = H
      drawFrame(full.getContext('2d'), spec, tl, time < 0.3 ? stillTime(tl) : Math.min(time, tl.total), W, H)
      save(await pngOf(full), `${fileName(spec)}.png`)
    } catch (e) {
      error.textContent = e?.message || 'Gambar gagal dibuat.'
      error.hidden = false
    }
  })
  download.addEventListener('click', async () => {
    error.hidden = true
    download.disabled = true
    const label = download.querySelector('span')
    download.firstElementChild.outerHTML = icon('wait', true)
    label.textContent = 'Membuat video 0%'
    try {
      const { exportVideo } = await import('./export.js')
      const { blob, ext } = await exportVideo(spec, (p) => { label.textContent = `Membuat video ${Math.round(p * 100)}%` })
      save(blob, `${fileName(spec)}.${ext}`)
    } catch (e) {
      error.textContent = e?.message || 'Video gagal dibuat.'
      error.hidden = false
    } finally {
      download.disabled = false
      download.firstElementChild.outerHTML = icon('down')
      label.textContent = 'Unduh MP4'
    }
  })

  ensureFonts(options.fontBase).then(() => {
    if (!alive) return
    time = reduce ? stillTime(tl) : 0
    draw()
    if (reduce) return
    // Plays only while on screen, so a long chat is not a wall of moving canvases.
    observer = new IntersectionObserver(([e]) => (e.isIntersecting ? play() : pause()), { threshold: 0.4 })
    observer.observe(canvas)
  })

  return () => {
    alive = false
    pause()
    observer?.disconnect()
  }
}

/**
 * A poster from the image model, with the wordmark stamped when asked. The
 * canvas is what gets downloaded, so the file matches what is on screen.
 * spec: { src, logo, width, height, name, text }
 */
export function mountPoster(el, spec, options = {}) {
  injectStyle()
  const W = spec.width || 1024
  const H = spec.height || 1024
  el.innerHTML = `
    <figure class="pa-motion pa-poster">
      <div class="pa-motion-stage" style="aspect-ratio:${W} / ${H}">
        <canvas width="${W}" height="${H}" role="img"></canvas>
      </div>
      <figcaption class="pa-motion-bar">
        <button type="button" class="pa-motion-btn" data-act="png" disabled>${icon('down')}<span>Unduh PNG</span></button>
        <span class="pa-motion-meta">Poster · ${W}x${H}</span>
      </figcaption>
      <p class="pa-motion-error" role="alert" hidden></p>
    </figure>`
  const canvas = el.querySelector('canvas')
  canvas.setAttribute('aria-label', `Poster: ${spec.text || 'Pitcar Academy'}`)
  const button = el.querySelector('[data-act="png"]')
  const error = el.querySelector('.pa-motion-error')
  const fail = (message) => {
    error.textContent = message
    error.hidden = false
  }

  const img = new Image()
  img.decoding = 'async'
  img.onload = async () => {
    if (spec.logo) await ensureFonts(options.fontBase)
    const ctx = canvas.getContext('2d')
    ctx.drawImage(img, 0, 0, W, H)
    if (spec.logo) stampWordmark(ctx, W, H)
    button.disabled = false
  }
  img.onerror = () => fail('Poster tidak bisa dimuat. Muat ulang halaman.')
  img.src = spec.src

  button.addEventListener('click', async () => {
    error.hidden = true
    try {
      save(await pngOf(canvas), `${spec.name || 'poster-pitcar-academy'}.png`)
    } catch (e) {
      fail(e?.message || 'Gambar gagal dibuat.')
    }
  })
}
