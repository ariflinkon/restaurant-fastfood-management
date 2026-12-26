/* Keeps the app itself on the device, so the restaurant opens without internet. Orders and bills lie in the database of the browser, never here. */
const CACHE = 'resto-1', base = new URL('./', self.location).href
const files = async () => {
  const list = new Set([base, `${base}manifest.webmanifest`])
  for (const f of Object.values(await (await fetch(`${base}build/manifest.json`, { cache: 'no-cache' })).json())) for (const x of [f.file, ...(f.css ?? []), ...(f.assets ?? [])]) list.add(`${base}build/${x}`)
  return list
}
const fill = async () => {
  const c = await caches.open(CACHE), list = await files(), have = new Set((await c.keys()).map((r) => r.url))
  await Promise.all([...list].filter((u) => !have.has(u) || !u.includes('/build/')).map(async (u) => { const a = await fetch(u, { cache: 'no-cache' }); if (a.ok && !a.redirected) await c.put(u, a) }))
  for (const u of have) if (u.includes('/build/') && !list.has(u)) await c.delete(u)
}
const kept = (e, ignoreSearch) => caches.match(e.request, { ignoreSearch }).then((a) => a ?? fetch(e.request).then((n) => { if (n.ok) { const copy = n.clone(); void caches.open(CACHE).then((c) => c.put(e.request, copy)) } return n }))
self.addEventListener('install', (e) => e.waitUntil(fill().then(() => self.skipWaiting())))
self.addEventListener('activate', (e) => e.waitUntil((async () => { for (const k of await caches.keys()) if (k.startsWith('resto-') && k !== CACHE) await caches.delete(k); await self.clients.claim() })()))
self.addEventListener('fetch', (e) => {
  const u = new URL(e.request.url), path = u.href.slice(base.length)
  if (e.request.method !== 'GET' || !u.href.startsWith(base)) return
  // Pictures of dishes and letters never change under the same name.
  if (path.startsWith('api/public/photo/') || /^(media|fonts|brand|mark)\//.test(path)) { e.respondWith(kept(e, true)); return }
  if (/^(api|site|login|sso)(\/|$|\?)/.test(path) || /^(o|t|track|b|f)\//.test(path)) return
  if (path.startsWith('build/') && !path.startsWith('build/manifest')) { e.respondWith(kept(e, true)); return }
  if (e.request.mode === 'navigate') e.respondWith(fetch(e.request).then((a) => { if (a.ok && !a.redirected) { const copy = a.clone(); e.waitUntil(caches.open(CACHE).then((c) => c.put(base, copy)).then(fill).catch(() => {})) } return a }).catch(async () => (await caches.match(base)) ?? Response.error()))
})
