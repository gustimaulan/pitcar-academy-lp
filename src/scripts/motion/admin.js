// Entry for the admin AI page: mounts a player in every [data-pa-motion] element and a poster in
// every [data-pa-poster] element, including ones Livewire adds after an answer lands. Bundled to backend/public/js/motion by npm run build:motion.
import { mountMotion, mountPoster } from './player.js'

const fontBase = new URL('./fonts/', import.meta.url)

const kinds = [
  ['data-pa-motion', mountMotion, 'Motion tidak bisa ditampilkan.'],
  ['data-pa-poster', mountPoster, 'Poster tidak bisa ditampilkan.'],
]

function mountAll(root = document) {
  for (const [attr, mount, failed] of kinds) {
    root.querySelectorAll(`[${attr}]:not([data-pa-mounted])`).forEach((el) => {
      el.setAttribute('data-pa-mounted', '')
      try {
        mount(el, JSON.parse(el.getAttribute(attr)), { fontBase })
      } catch {
        el.textContent = failed
      }
    })
  }
}

mountAll()
new MutationObserver(() => mountAll()).observe(document.body, { childList: true, subtree: true })
