import fonts from '../fonts.json'
import { BASE } from './api'

export type Face = { family: string; weight: string; url: string; range: string }
export type Brand = { name: string; name_en: string; title: string; title_en: string; apk: string; pictures: Record<string, string | null>; colours: Record<string, string>; letters: { body: string; heading: string; faces: Face[] } }
type Font = { name: string; heading?: boolean; files: { file: string; weight: string; set: string }[] }
export const FONTS = fonts.fonts as unknown as Record<string, Font>
const ranges = fonts.ranges as Record<string, string>
export const START = { body: 'google', heading: 'baloo' }
const INSIDE = ['google', 'baloo']
const done = new Map<string, Promise<void>>()

/** Loads letters once and keeps them on the device. Two sets are inside the phone app. */
export const loadFont = (key: string): Promise<void> => {
  const f = FONTS[key]
  if (!f) return Promise.resolve()
  if (!done.has(key)) done.set(key, Promise.all(f.files.map(async (x) => {
    const url = __APP__ && INSIDE.includes(key) ? `fonts/${x.file}` : `${BASE}/fonts/${x.file}`
    const c = 'caches' in window ? await caches.open('letters').catch(() => null) : null
    let a = await c?.match(url)
    if (!a) { a = await fetch(url); if (!a.ok) throw new Error(url); await c?.put(url, a.clone()).catch(() => {}) }
    const face = new FontFace(f.name, await a.arrayBuffer(), { weight: x.weight, unicodeRange: ranges[x.set] })
    document.fonts.add(await face.load())
  })).then(() => {}).catch(() => { done.delete(key) }))
  return done.get(key)!
}
export const family = (key: string) => `'${FONTS[key]?.name ?? FONTS.google.name}'`
export type Look = { body: string; heading: string; size: 'small' | 'normal' | 'large' }
let now: Look = { ...START, size: 'normal' }
export const lookNow = () => now
export const wear = async (look: Look, colours?: Record<string, string>) => {
  now = look
  const s = document.documentElement.style
  if (colours) { s.setProperty('--main', colours.main); s.setProperty('--accent', colours.accent); document.querySelector('meta[name=theme-color]')?.setAttribute('content', colours.main) }
  document.documentElement.dataset.size = look.size
  await Promise.all([loadFont(look.body), loadFont(look.heading)])
  s.setProperty('--body', family(look.body)); s.setProperty('--head', family(look.heading))
}
