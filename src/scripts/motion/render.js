// Motion AI Pitcar Academy: a scene plan from the buat_motion tool (backend/app/Services/Ai/MotionPlan.php)
// drawn on a canvas at time t, in the Diagnostic Bay look of DESIGN.md: one red, square corners,
// condensed uppercase headings, the stage grid and corner brackets. Sizes are fractions of the
// canvas width, so the small preview and the 1080p export are the same picture.

export const FORMATS = { story: [1080, 1920], feed: [1080, 1350], persegi: [1080, 1080] }
export const LABELS = { story: 'Story 9:16', feed: 'Feed 4:5', persegi: 'Persegi 1:1' }
export const END = 2.5 // closing card, seconds; MotionPlan::END in the backend
const TRANSITION = { potong: 0, pudar: 0.45, geser: 0.5, zoom: 0.45 }
const IN = 0.6 // seconds a text takes to arrive

const FILL = '#CC0000' // Workshop Red, behind white text
const SIGNAL = '#FF6464' // Signal Red, red on the night ground
const DISPLAY = '"Barlow Condensed", "Arial Narrow", sans-serif'
const BODY = '"Inter Variable", Inter, system-ui, sans-serif'
const MONO = 'ui-monospace, "SF Mono", Menlo, Consolas, monospace'

const THEMES = {
  malam: { bg: '#0A0A0A', grid: 'rgba(42,42,42,.55)', text: '#FAFAF9', muted: '#A8A29E', accent: SIGNAL, block: FILL, onBlock: '#FFFFFF', chip: '#121212', chipLine: '#2A2A2A', onChip: '#FAFAF9', node: SIGNAL, night: true, wordA: '#FAFAF9', wordB: SIGNAL },
  kertas: { bg: '#FAFAF9', grid: 'rgba(231,229,228,.9)', text: '#0A0A0A', muted: '#57534E', accent: FILL, block: FILL, onBlock: '#FFFFFF', chip: '#F3F3F1', chipLine: '#E7E5E4', onChip: '#0A0A0A', node: FILL, night: false, wordA: '#0A0A0A', wordB: FILL },
  merah: { bg: FILL, grid: 'rgba(255,255,255,.13)', text: '#FFFFFF', muted: 'rgba(255,255,255,.82)', accent: '#FFFFFF', block: '#FFFFFF', onBlock: FILL, chip: 'rgba(0,0,0,.2)', chipLine: 'rgba(255,255,255,.3)', onChip: '#FFFFFF', node: '#FFFFFF', night: false, wordA: '#FFFFFF', wordB: '#0A0A0A' },
}

// Display roles are uppercase Barlow Condensed; reading roles are Inter in sentence case.
const STYLE = {
  judul: { font: DISPLAY, size: 0.105, weight: 700, lh: 0.95, upper: true, lines: 3 },
  subjudul: { font: BODY, size: 0.05, weight: 600, lh: 1.3, lines: 3 },
  angka: { font: DISPLAY, size: 0.26, weight: 700, lh: 0.9, upper: true, lines: 1 },
  harga: { font: DISPLAY, size: 0.12, weight: 700, lh: 1, lines: 2 }, // not uppercased: Rp keeps its spelling
  label: { font: DISPLAY, size: 0.05, weight: 600, lh: 1.1, upper: true, track: 0.03, lines: 2 },
  kecil: { font: BODY, size: 0.032, weight: 500, lh: 1.4, lines: 4 },
}

const clamp = (v, a = 0, b = 1) => Math.min(b, Math.max(a, v))
const easeOut = (x) => 1 - (1 - x) ** 3
const easeInOut = (x) => (x < 0.5 ? 4 * x ** 3 : 1 - (-2 * x + 2) ** 3 / 2)
const easeBack = (x) => 1 + 2.2 * (x - 1) ** 3 + 1.2 * (x - 1) ** 2
const easeElastic = (x) => (x <= 0 ? 0 : x >= 1 ? 1 : 2 ** (-9 * x) * Math.sin((x * 10 - 0.75) * ((2 * Math.PI) / 3)) + 1)

export const hasEnd = (spec) => !!(spec.penutup?.logo || spec.penutup?.ajakan || spec.penutup?.kontak)

/** Scene schedule: the next scene starts before this one ends, by the length of the transition. */
export function timeline(spec) {
  const scenes = []
  let start = 0
  const list = [...(spec.adegan || [])]
  if (hasEnd(spec)) list.push({ end: true, durasi: END, teks: [], transisi: 'potong', aksen: 'tidak', gerak_latar: 'diam' })
  list.forEach((s, i) => {
    const prev = scenes[i - 1]
    const tin = prev ? TRANSITION[prev.transisi] || 0 : 0
    if (prev) start = prev.stop - tin
    scenes.push({ ...s, start, stop: start + s.durasi, tin, inKind: prev?.transisi || 'potong' })
  })
  return { scenes, total: scenes.length ? scenes[scenes.length - 1].stop : 0 }
}

/** When every text of the first scene is in: the still picture for reduced motion. */
export function stillTime(tl) {
  const s = tl.scenes[0]
  if (!s) return 0
  const last = Math.max(0, ...s.teks.map((t) => t.tunda || 0))
  return Math.min(s.stop - 0.05, s.start + last + IN + 0.4)
}

function setFont(ctx, st, size) {
  ctx.font = `${st.weight} ${size}px ${st.font}`
  if ('letterSpacing' in ctx) ctx.letterSpacing = st.track ? `${st.track * size}px` : '0px'
}

function wrap(ctx, text, maxW) {
  const lines = []
  let line = ''
  for (const word of text.split(' ')) {
    const test = line ? `${line} ${word}` : word
    if (ctx.measureText(test).width <= maxW || !line) line = test
    else { lines.push(line); line = word }
  }
  if (line) lines.push(line)
  return lines
}

/** Size and lines of each text, then stacked per position (atas, tengah, bawah). */
function layout(ctx, scene, W, H) {
  const items = scene.teks.map((t) => {
    const st = STYLE[t.peran] || STYLE.subjudul
    const text = st.upper ? t.isi.toLocaleUpperCase('id') : t.isi
    // Inside the corner brackets the text stays clear of the bracket arms.
    const maxW = W * (scene.aksen === 'kurung' && t.posisi === 'tengah' ? 0.7 : 0.84)
    const boxed = t.peran === 'harga' || t.peran === 'label'
    const innerW = boxed ? maxW - W * 0.1 : maxW
    let size = st.size * W
    let lines
    for (let k = 0; k < 7; k += 1) {
      setFont(ctx, st, size)
      lines = wrap(ctx, text, innerW)
      if (lines.length <= st.lines && lines.every((l) => ctx.measureText(l).width <= innerW)) break
      size *= 0.88
    }
    const lineH = size * st.lh
    const textW = Math.max(...lines.map((l) => ctx.measureText(l).width))
    const node = t.peran === 'label' ? size * 0.32 : 0
    const padX = boxed ? W * (t.peran === 'harga' ? 0.045 : 0.032) : 0
    const padY = boxed ? size * (t.peran === 'harga' ? 0.24 : 0.38) : 0
    return { ...t, text, st, size, lines, lineH, textW, node, padX, padY, h: lines.length * lineH + padY * 2, w: textW + padX * 2 + (node ? node + size * 0.4 : 0) }
  })
  const centers = { atas: 0.2, tengah: 0.5, bawah: 0.8 }
  const gap = W * 0.032
  for (const pos of ['atas', 'tengah', 'bawah']) {
    const group = items.filter((i) => i.posisi === pos)
    if (!group.length) continue
    const total = group.reduce((a, i) => a + i.h, 0) + gap * (group.length - 1)
    let y = clamp(centers[pos] * H - total / 2, H * 0.07, H * 0.93 - total)
    for (const i of group) { i.y = y; y += i.h + gap }
  }
  return items
}

function textMotion(item, local) {
  const a = clamp((local - item.tunda) / IN)
  const e = easeOut(a)
  const m = { alpha: 1, dx: 0, dy: 0, scale: 1, chars: Infinity }
  switch (item.masuk) {
    case 'naik': m.dy = (1 - e) * 0.06; m.alpha = e; break
    case 'turun': m.dy = -(1 - e) * 0.06; m.alpha = e; break
    case 'kiri': m.dx = -(1 - e) * 0.14; m.alpha = e; break
    case 'kanan': m.dx = (1 - e) * 0.14; m.alpha = e; break
    case 'zoom': m.scale = 0.7 + 0.3 * easeBack(a); m.alpha = clamp(a * 2); break
    case 'pantul': m.scale = easeElastic(clamp((local - item.tunda) / 0.9)); m.alpha = clamp(a * 3); break
    case 'ketik': {
      const len = item.lines.join(' ').length
      m.chars = Math.floor(len * clamp((local - item.tunda) / Math.min(1.4, len * 0.045)))
      break
    }
    default: m.alpha = easeInOut(clamp((local - item.tunda) / 0.8))
  }
  return m
}

/** The stage: flat ground, the faint grid moving with gerak_latar, and night light in the malam theme. */
function drawGround(ctx, move, u, W, H, theme) {
  ctx.fillStyle = theme.bg
  ctx.fillRect(0, 0, W, H)
  let scale = 1
  let tx = 0
  switch (move) {
    case 'zoom_masuk': scale = 1 + 0.12 * u; break
    case 'zoom_keluar': scale = 1.12 - 0.12 * u; break
    case 'geser_kiri': tx = -0.08 * W * u; break
    case 'geser_kanan': tx = 0.08 * W * u; break
    default:
  }
  const cell = W * 0.074
  ctx.save()
  ctx.translate(W / 2 + tx, H / 2)
  ctx.scale(scale, scale)
  ctx.strokeStyle = theme.grid
  ctx.lineWidth = Math.max(1, W / 1080)
  ctx.beginPath()
  const nx = Math.ceil(W / cell / 2) + 3
  const ny = Math.ceil(H / cell / 2) + 3
  for (let i = -nx; i <= nx; i += 1) { ctx.moveTo(i * cell, -ny * cell); ctx.lineTo(i * cell, ny * cell) }
  for (let j = -ny; j <= ny; j += 1) { ctx.moveTo(-nx * cell, j * cell); ctx.lineTo(nx * cell, j * cell) }
  ctx.stroke()
  ctx.restore()
  if (theme.night) {
    // Night-only light: a red wash rising from the floor and faint scanlines.
    const wash = ctx.createLinearGradient(0, H * 0.55, 0, H)
    wash.addColorStop(0, 'rgba(204,0,0,0)')
    wash.addColorStop(1, 'rgba(204,0,0,.16)')
    ctx.fillStyle = wash
    ctx.fillRect(0, H * 0.55, W, H * 0.45)
    ctx.fillStyle = 'rgba(255,255,255,.025)'
    for (let y = 0; y < H; y += W * 0.008) ctx.fillRect(0, y, W, W * 0.002)
  }
}

/** Four L-shaped brackets, the stage frame, growing out of the corners of a box. */
function drawBrackets(ctx, x, y, w, h, p, W, color) {
  const arm = W * 0.075 * p
  ctx.save()
  ctx.strokeStyle = color
  ctx.lineWidth = W * 0.006
  ctx.lineCap = 'square'
  ctx.beginPath()
  for (const [cx, cy, sx, sy] of [[x, y, 1, 1], [x + w, y, -1, 1], [x, y + h, 1, -1], [x + w, y + h, -1, -1]]) {
    ctx.moveTo(cx, cy + sy * arm)
    ctx.lineTo(cx, cy)
    ctx.lineTo(cx + sx * arm, cy)
  }
  ctx.stroke()
  ctx.restore()
}

function drawAccent(ctx, scene, items, local, W, H, theme) {
  if (scene.aksen !== 'kurung') return
  const group = items.filter((i) => i.posisi === 'tengah')
  const box = group.length ? group : items.slice(0, 1)
  if (!box.length) return
  const top = box[0].y - W * 0.06
  const bottom = box[box.length - 1].y + box[box.length - 1].h + W * 0.06
  drawBrackets(ctx, W * 0.07, top, W * 0.86, bottom - top, easeOut(clamp(local / 0.7)), W, theme.accent)
}

function drawItem(ctx, item, scene, local, W, H, theme) {
  if (local < item.tunda) return
  const m = textMotion(item, local)
  const cx = W / 2 + m.dx * W
  const top = item.y + m.dy * H
  ctx.save()
  ctx.globalAlpha *= m.alpha
  ctx.translate(cx, top + item.h / 2)
  ctx.scale(m.scale, m.scale)
  ctx.translate(-cx, -(top + item.h / 2))

  const isHeadline = item.peran === 'judul' && item === scene._firstTitle
  let color = item.peran === 'angka' ? theme.accent : item.peran === 'kecil' ? theme.muted : theme.text
  const wipe = easeOut(clamp((local - item.tunda) / 0.45))
  let textX = cx
  let reveal = null // text inside a block shows only where the block has been drawn

  // Square blocks: harga on the fill red, label as a chip with the square node, aksen blok behind the headline.
  if (item.peran === 'harga' || (isHeadline && scene.aksen === 'blok')) {
    const w = item.peran === 'judul' ? item.textW + W * 0.07 : item.w
    const h = item.peran === 'judul' ? item.h + item.size * 0.22 : item.h
    const x = cx - w / 2
    const y = top - (h - item.h) / 2
    ctx.fillStyle = theme.block
    ctx.fillRect(x, y, w * wipe, h)
    reveal = [x, y, w * wipe, h]
    color = theme.onBlock
  } else if (item.peran === 'label') {
    const x = cx - item.w / 2
    ctx.fillStyle = theme.chip
    ctx.fillRect(x, top, item.w * wipe, item.h)
    ctx.strokeStyle = theme.chipLine
    ctx.lineWidth = Math.max(1, W / 540)
    ctx.strokeRect(x, top, item.w * wipe, item.h)
    if (wipe > 0.6) {
      ctx.fillStyle = theme.node
      ctx.fillRect(x + item.padX, top + item.h / 2 - item.node / 2, item.node, item.node)
    }
    color = theme.onChip
    reveal = [x, top, item.w * wipe, item.h]
    textX = cx + (item.node + item.size * 0.4) / 2
  }

  if (reveal) {
    ctx.save()
    ctx.beginPath()
    ctx.rect(...reveal)
    ctx.clip()
  }
  setFont(ctx, item.st, item.size)
  ctx.textAlign = 'center'
  ctx.textBaseline = 'middle'
  ctx.fillStyle = color
  let left = m.chars
  item.lines.forEach((line, n) => {
    if (left <= 0) return
    const shown = left >= line.length ? line : line.slice(0, left)
    left -= line.length + 1
    ctx.fillText(shown, textX, top + item.padY + item.lineH * (n + 0.5) + item.size * 0.04)
  })
  if (reveal) ctx.restore()

  if (isHeadline && scene.aksen === 'garis') {
    const p = easeOut(clamp((local - item.tunda - 0.25) / 0.5))
    const w = Math.min(item.textW, W * 0.5) * p
    ctx.fillStyle = theme.accent
    ctx.fillRect(cx - w / 2, top + item.h + W * 0.016, w, W * 0.008)
  }
  ctx.restore()
}

function drawEnd(ctx, spec, local, W, H, theme) {
  drawGround(ctx, 'zoom_masuk', clamp(local / END), W, H, theme)
  let y = H * 0.44
  if (spec.penutup.logo) {
    const s = easeBack(clamp(local / 0.7))
    let size = W * 0.15
    ctx.save()
    if ('letterSpacing' in ctx) ctx.letterSpacing = '0px'
    ctx.font = `700 ${size}px ${DISPLAY}`
    // The wordmark stays inside the corner brackets on every format.
    const fit = (W * 0.7) / (ctx.measureText('PITCAR').width * 1.1 + ctx.measureText('ACADEMY').width)
    if (fit < 1) size *= fit
    ctx.font = `700 ${size}px ${DISPLAY}`
    ctx.translate(W / 2, y)
    ctx.scale(s, s)
    ctx.textBaseline = 'middle'
    const a = ctx.measureText('PITCAR').width
    const gap = size * 0.1
    const b = ctx.measureText('ACADEMY').width
    const x0 = -(a + gap + b) / 2
    ctx.textAlign = 'left'
    ctx.fillStyle = theme.wordA
    ctx.fillText('PITCAR', x0, 0)
    ctx.fillStyle = theme.wordB
    ctx.fillText('ACADEMY', x0 + a + gap, 0)
    ctx.restore()
    drawBrackets(ctx, W * 0.08, y - size * 0.95, W * 0.84, size * 1.9, easeOut(clamp((local - 0.2) / 0.6)), W, theme.accent)
    y += size * 1.35
  }
  if (spec.penutup.ajakan) {
    const size = W * 0.056
    ctx.font = `600 ${size}px ${DISPLAY}`
    if ('letterSpacing' in ctx) ctx.letterSpacing = `${size * 0.03}px`
    const label = spec.penutup.ajakan.toLocaleUpperCase('id')
    const tw = Math.min(ctx.measureText(label).width, W * 0.74)
    const bw = tw + W * 0.12
    const bh = size * 2
    const s = easeElastic(clamp((local - 0.35) / 0.9))
    ctx.save()
    ctx.globalAlpha = clamp(((local - 0.35) / IN) * 3)
    ctx.translate(W / 2, y)
    ctx.scale(s, s)
    ctx.fillStyle = theme === THEMES.merah ? '#FFFFFF' : FILL
    ctx.fillRect(-bw / 2, -bh / 2, bw, bh)
    ctx.fillStyle = theme === THEMES.merah ? FILL : '#FFFFFF'
    ctx.textAlign = 'center'
    ctx.textBaseline = 'middle'
    ctx.fillText(label, 0, size * 0.04, W * 0.74)
    ctx.restore()
    y += bh / 2 + W * 0.08
  }
  if (spec.penutup.kontak) {
    const a = easeOut(clamp((local - 0.7) / IN))
    const size = W * 0.034
    ctx.save()
    ctx.globalAlpha = a
    ctx.font = `500 ${size}px ${MONO}`
    if ('letterSpacing' in ctx) ctx.letterSpacing = `${size * 0.14}px`
    ctx.fillStyle = theme.muted
    ctx.textAlign = 'center'
    ctx.textBaseline = 'middle'
    ctx.fillText(spec.penutup.kontak.toLocaleUpperCase('id'), W / 2, y + (1 - a) * H * 0.03, W * 0.86)
    ctx.restore()
  }
}

function transitionFx(ctx, kind, p, incoming, W, H) {
  const e = easeInOut(clamp(p))
  if (kind === 'pudar') { if (incoming) ctx.globalAlpha *= e }
  else if (kind === 'geser') ctx.translate(incoming ? W * (1 - e) : -W * e, 0)
  else if (kind === 'zoom') {
    const s = incoming ? 1.15 - 0.15 * e : 1 + 0.25 * e
    ctx.translate(W / 2, H / 2)
    ctx.scale(s, s)
    ctx.translate(-W / 2, -H / 2)
    ctx.globalAlpha *= incoming ? e : 1 - e
  }
}

/** Draws one frame at time t (seconds). */
export function drawFrame(ctx, spec, tl, t, W, H) {
  const theme = THEMES[spec.latar] || THEMES.malam
  ctx.save()
  ctx.fillStyle = theme.bg
  ctx.fillRect(0, 0, W, H)
  const active = tl.scenes.filter((s) => t >= s.start && t < s.stop)
  if (!active.length && tl.scenes.length) active.push(tl.scenes[tl.scenes.length - 1])
  for (const scene of active) {
    const local = Math.min(t, scene.stop) - scene.start
    const out = TRANSITION[scene.transisi] || 0
    ctx.save()
    if (scene.tin && local < scene.tin) transitionFx(ctx, scene.inKind, local / scene.tin, true, W, H)
    else if (out && scene !== tl.scenes[tl.scenes.length - 1] && t > scene.stop - out) transitionFx(ctx, scene.transisi, (t - (scene.stop - out)) / out, false, W, H)
    if (scene.end) drawEnd(ctx, spec, local, W, H, theme)
    else {
      drawGround(ctx, scene.gerak_latar, clamp(local / scene.durasi), W, H, theme)
      const items = layout(ctx, scene, W, H)
      const marked = { ...scene, _firstTitle: items.find((i) => i.peran === 'judul') }
      drawAccent(ctx, marked, items, local, W, H, theme)
      items.forEach((i) => drawItem(ctx, i, marked, local, W, H, theme))
    }
    ctx.restore()
  }
  ctx.restore()
}

/**
 * The PITCAR ACADEMY wordmark on a night plate in the bottom-left corner of a
 * poster. Drawn here, not by the image model, so the spelling and type are exact.
 */
export function stampWordmark(ctx, W, H) {
  const size = Math.round(Math.min(W, H) * 0.045)
  const margin = Math.round(Math.min(W, H) * 0.04)
  ctx.save()
  if ('letterSpacing' in ctx) ctx.letterSpacing = '0px'
  ctx.font = `700 ${size}px ${DISPLAY}`
  ctx.textBaseline = 'middle'
  ctx.textAlign = 'left'
  const a = ctx.measureText('PITCAR').width
  const gap = size * 0.18
  const b = ctx.measureText('ACADEMY').width
  const padX = size * 0.6
  const h = size * 1.7
  const y = H - margin - h
  ctx.fillStyle = '#0A0A0A'
  ctx.fillRect(margin, y, a + gap + b + padX * 2, h)
  ctx.fillStyle = '#FAFAF9'
  ctx.fillText('PITCAR', margin + padX, y + h / 2 + size * 0.04)
  ctx.fillStyle = SIGNAL
  ctx.fillText('ACADEMY', margin + padX + a + gap, y + h / 2 + size * 0.04)
  ctx.restore()
}

export const allText = (spec) => [
  ...(spec.adegan || []).flatMap((s) => s.teks.map((t) => t.isi)),
  spec.penutup?.logo ? 'Pitcar Academy' : '', spec.penutup?.ajakan, spec.penutup?.kontak,
].filter(Boolean).join('. ')
