// Entry for the admin AI page: mounts a player in every [data-pa-motion] element, including ones
// Livewire adds after an answer lands. Bundled to backend/public/js/motion by npm run build:motion.
import { mountMotion } from './player.js'

const fontBase = new URL('./fonts/', import.meta.url)

function mountAll(root = document) {
  root.querySelectorAll('[data-pa-motion]:not([data-pa-mounted])').forEach((el) => {
    el.setAttribute('data-pa-mounted', '')
    try {
      mountMotion(el, JSON.parse(el.getAttribute('data-pa-motion')), { fontBase })
    } catch {
      el.textContent = 'Motion tidak bisa ditampilkan.'
    }
  })
}

mountAll()
new MutationObserver(() => mountAll()).observe(document.body, { childList: true, subtree: true })
