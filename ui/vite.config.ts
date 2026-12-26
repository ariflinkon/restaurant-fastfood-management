import { cpSync, mkdirSync, readFileSync } from 'node:fs'
import react from '@vitejs/plugin-react'
import { loadEnv, type Plugin } from 'vite'
import { defineConfig } from 'vitest/config'

/*
 * The same source is built twice. For the website into public/build, which Laravel serves; the server has no Node, so it is kept in the repository.
 * With "--mode app" into dist-app, which goes inside the phone app. There __APP__ is true, and the server is the one in VITE_BASE (.env.app).
 */
const here = import.meta.dirname
const copy = (from: string, to: string, name = from.split('/').at(-1)) => { mkdirSync(`${here}/${to}`, { recursive: true }); cpSync(`${here}/node_modules/${from}`, `${here}/${to}/${name}`) }

/** The letters come from our own server. The phone app carries the two sets it starts with; others are loaded once and kept. */
const files = (app: boolean): Plugin => ({
  name: 'files',
  apply: 'build',
  closeBundle() {
    const { fonts } = JSON.parse(readFileSync(`${here}/src/fonts.json`, 'utf8')) as { fonts: Record<string, { pack: string; files: { file: string }[] }> }
    for (const [key, font] of Object.entries(fonts)) if (!app || key === 'google' || key === 'baloo') for (const f of font.files) copy(`${font.pack}/files/${f.file}`, app ? 'dist-app/fonts' : '../public/fonts')
  },
})

export default defineConfig(({ mode }) => {
  const app = mode === 'app'
  if (app && !loadEnv(mode, here).VITE_BASE) throw new Error('VITE_BASE is needed: the address of the server, such as https://example.com/resto')
  return {
    plugins: [react(), files(app)],
    base: app ? '/' : './',
    publicDir: false,
    define: { __APP__: app },
    build: app ? { outDir: 'dist-app', emptyOutDir: true, target: 'es2022' } : { outDir: '../public/build', emptyOutDir: true, manifest: 'manifest.json', target: 'es2022', rollupOptions: { input: 'src/main.tsx' } },
    test: { environment: 'node' },
  }
})
