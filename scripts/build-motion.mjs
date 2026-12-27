// Bundles the motion player for the admin AI page into backend/public/js/motion, with the fonts it
// needs (the admin does not load Barlow Condensed). The backend deploy runs no JS build, so the
// output is committed, like Filament's own assets. Run after changing src/scripts/motion.
import { build } from 'esbuild'
import { copyFileSync, mkdirSync, rmSync } from 'node:fs'

const out = 'backend/public/js/motion'
rmSync(out, { recursive: true, force: true })
mkdirSync(`${out}/fonts`, { recursive: true })

await build({
  entryPoints: ['src/scripts/motion/admin.js'],
  outdir: out,
  bundle: true,
  splitting: true,
  format: 'esm',
  minify: true,
  target: 'es2022',
  chunkNames: 'chunks/[name]-[hash]',
  legalComments: 'none',
})

const fonts = {
  'barlow-condensed-600.woff2': 'node_modules/@fontsource/barlow-condensed/files/barlow-condensed-latin-600-normal.woff2',
  'barlow-condensed-700.woff2': 'node_modules/@fontsource/barlow-condensed/files/barlow-condensed-latin-700-normal.woff2',
  'inter-variable.woff2': 'node_modules/@fontsource-variable/inter/files/inter-latin-wght-normal.woff2',
}
for (const [name, from] of Object.entries(fonts)) copyFileSync(from, `${out}/fonts/${name}`)
console.log(`motion player -> ${out}`)
