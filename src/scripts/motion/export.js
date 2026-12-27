// Motion to a video file in the browser. MP4 H.264 through WebCodecs (mediabunny, loaded only here),
// faster than playback; browsers without WebCodecs record the canvas live with MediaRecorder.
import { FORMATS, drawFrame, timeline } from './render.js'

const FPS = 30

export async function exportVideo(spec, onProgress = () => {}) {
  const [W, H] = FORMATS[spec.format] || FORMATS.story
  const tl = timeline(spec)
  const canvas = document.createElement('canvas')
  canvas.width = W
  canvas.height = H
  const ctx = canvas.getContext('2d')
  const frames = Math.ceil(tl.total * FPS)

  if (typeof window.VideoEncoder === 'function') {
    const mb = await import('mediabunny')
    if (await mb.canEncodeVideo('avc', { width: W, height: H })) {
      const output = new mb.Output({ format: new mb.Mp4OutputFormat({ fastStart: 'in-memory' }), target: new mb.BufferTarget() })
      const source = new mb.CanvasSource(canvas, { codec: 'avc', bitrate: mb.QUALITY_HIGH })
      output.addVideoTrack(source, { frameRate: FPS })
      await output.start()
      for (let i = 0; i < frames; i += 1) {
        drawFrame(ctx, spec, tl, i / FPS, W, H)
        await source.add(i / FPS, 1 / FPS)
        onProgress((i + 1) / frames)
      }
      await output.finalize()
      return { blob: new Blob([output.target.buffer], { type: 'video/mp4' }), ext: 'mp4' }
    }
  }
  return recordLive(canvas, ctx, spec, tl, W, H, onProgress)
}

function recordLive(canvas, ctx, spec, tl, W, H, onProgress) {
  const types = ['video/mp4;codecs=avc1', 'video/mp4', 'video/webm;codecs=vp9', 'video/webm']
  const type = typeof window.MediaRecorder === 'function' && types.find((t) => MediaRecorder.isTypeSupported(t))
  if (!type || !canvas.captureStream) {
    return Promise.reject(new Error('Browser ini belum bisa membuat video. Pakai Chrome, Edge, atau Safari versi terbaru.'))
  }
  return new Promise((resolve, reject) => {
    const chunks = []
    const recorder = new MediaRecorder(canvas.captureStream(FPS), { mimeType: type, videoBitsPerSecond: 8_000_000 })
    recorder.ondataavailable = (e) => e.data.size && chunks.push(e.data)
    recorder.onerror = () => reject(new Error('Perekaman video gagal.'))
    recorder.onstop = () => resolve({ blob: new Blob(chunks, { type: type.split(';')[0] }), ext: type.includes('mp4') ? 'mp4' : 'webm' })
    drawFrame(ctx, spec, tl, 0, W, H)
    recorder.start()
    const t0 = performance.now()
    const tick = () => {
      const t = (performance.now() - t0) / 1000
      drawFrame(ctx, spec, tl, Math.min(t, tl.total), W, H)
      onProgress(Math.min(1, t / tl.total))
      if (t < tl.total) requestAnimationFrame(tick)
      else recorder.stop()
    }
    requestAnimationFrame(tick)
  })
}
