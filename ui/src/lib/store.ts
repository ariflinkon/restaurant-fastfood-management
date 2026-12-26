import { useEffect, useReducer, useSyncExternalStore } from 'react'
import { BASE, call, keepKey, loadKeys, No, Offline, query, setBranch } from './api'
import { addAct, addPhoto, dropActs, dropPhoto, keep, loadActs, loadPhotos, loadRows, meta, putAct, TABLES, wipe, writeRows, type Act, type Any, type Row, type Table } from './db'
import { effects, type Draft } from './effects'
import { family, lookNow, wear } from './look'
import { clock, day, setLang, today } from './words'

/** The restaurant on this device. `base` is what the server said, `seen` is that with everything on top that it has not heard yet. */
type Maps = Record<Table, Map<string, Row>>
const empty = () => Object.fromEntries(TABLES.map((x) => [x, new Map()])) as Maps
let base = empty(), seen: Maps = base, acts: Act[] = [], tick = 0
export const state = { boot: null as Any | null, stage: 'loading' as 'loading' | 'out' | 'in', online: true, syncing: false, syncedAt: null as string | null, balances: null as Record<string, Record<string, number>> | null, branch: null as string | null, skew: 0, locked: false }
const ears = new Set<() => void>()
const tell = () => { tick++; for (const e of ears) e() }
export const touch = tell
const listen = (f: () => void) => { ears.add(f); return () => { ears.delete(f) } }
export const useStore = () => useSyncExternalStore(listen, () => tick)

// ------------------------------------------------------------------ reading
const lists = new Map<string, { tick: number; rows: Row[] }>()
export const rows = (t: Table): Row[] => { const c = lists.get(t); if (c?.tick === tick) return c.rows; const r = [...seen[t].values()]; lists.set(t, { tick, rows: r }); return r }
export const row = (t: Table, id: string | null | undefined): Row | undefined => (id ? seen[t].get(id) : undefined)
/** Records of one kind, the switched-off ones left out. */
export const records = (kind: string, off = false): Row[] => { const k = `r:${kind}:${off}`, c = lists.get(k); if (c?.tick === tick) return c.rows; const r = rows('records').filter((x) => x.kind === kind && (off || x.is_active)); lists.set(k, { tick, rows: r }); return r }
export const here = (r: Row) => !r.branch || r.branch === branchNow()
export const me = () => state.boot!.me as Any
export const can = (right: string) => (state.boot?.me.may as string[] | undefined)?.includes(right) ?? false
export const is = (...roles: string[]) => roles.includes(state.boot?.me.role)
export const setting = (k: string): Any => state.boot!.shop.settings[k]
export const shop = () => state.boot!.shop as Any
export const branchNow = () => state.branch ?? (state.boot?.me.branch as string)
export const waiting = () => acts.length
export const now = () => Date.now() + state.skew

// ------------------------------------------------------------------ on top of what the server said
const over = () => {
  if (!acts.length) { seen = base; return }
  const own = new Map<Table, Map<string, Row>>()
  const of = (t: Table) => { let m = own.get(t); if (!m) own.set(t, (m = new Map(base[t]))); return m }
  const d: Draft = { all: (t) => (own.get(t) ?? base[t]).values(), get: (t, id) => (id ? (own.get(t) ?? base[t]).get(id) : undefined), put: (t, r) => { of(t).set(r.id, r) }, me: state.boot?.me ?? {}, branch: branchNow() }
  for (const a of acts) { try { effects[a.type]?.(d, a.data, a.at, a.uuid) } catch { /* the guess is only a guess */ } }
  seen = { ...base, ...Object.fromEntries(own) } as Maps
}
const redo = () => { over(); tell() }

// ------------------------------------------------------------------ talking with the server
type News = { feed: { rev: number; stamp: string; fresh: boolean; more: boolean; tables: Partial<Record<Table, Row[]>>; balances?: Any }; boot: Any | null; now: string; last: { bill: number; token: number } | null }
let rev = 0, stamp = '', mark = ''
const learn = async (n: News) => {
  const f = n.feed
  state.skew = new Date(n.now).getTime() - Date.now()
  if (Math.abs(state.skew) < 30000) state.skew = 0
  if (f.fresh) base = empty()
  for (const [t, list] of Object.entries(f.tables)) { const m = (base[t as Table] = new Map(base[t as Table])); for (const r of list ?? []) m.set(r.id, r) }
  rev = f.rev; stamp = f.stamp
  if (f.balances) state.balances = f.balances
  if (n.boot) await dress(n.boot)
  if (n.last) await atLeast(n.last)
  state.online = true; state.syncedAt = new Date().toISOString()
  // A pending act keeps its own guess, so the store on disk only holds what the server said.
  await writeRows(f.tables, { rev, stamp, boot: state.boot, balances: state.balances, syncedAt: state.syncedAt }, f.fresh)
}
export const dress = async (b: Any) => { state.boot = b; mark = b.mark ?? ''; setLang(b.look.language); void wear(b.look, b.brand.colours) }
const gone = async (e: unknown) => {
  if (e instanceof Offline) { state.online = false; tell(); return true }
  if (e instanceof No && e.status === 401) { state.stage = 'out'; tell(); return true }
  return false
}
let line: Promise<unknown> = Promise.resolve()
/** One talk after the other: the number of the last change is only right when nobody overtakes. */
const inLine = <T,>(work: () => Promise<T>): Promise<T> => { const p = line.then(work, work); line = p.catch(() => {}); return p }

type Result = { uuid: string; ok: boolean; result?: Any; error?: Any }
const send = () => inLine(async (): Promise<Result[]> => {
  const all: Result[] = []
  while (acts.length) {
    const some = acts.slice(0, 25)
    state.syncing = true; tell()
    try {
      const a = await call<{ results: Result[] } & News>('acts', { acts: some.map(({ uuid, type, data, at, offline }) => { const { shown: _shown, ...rest } = data; return { uuid, type, data: rest, at, offline } }), since: rev, stamp, boot: mark })
      const done = new Set(a.results.map((r) => r.uuid))
      await dropActs(some.filter((x) => done.has(x.uuid)).map((x) => x.n!))
      acts = acts.filter((x) => !done.has(x.uuid))
      await learn(a)
      all.push(...a.results)
      over()
    } catch (e) {
      if (e instanceof Offline) for (const x of acts) if (!x.offline) { x.offline = true; await putAct(x) }
      if (e instanceof No && e.status === 422 && !e.more.code) { // the act itself cannot be read: it would stop the line for ever
        await dropActs([some[0].n!]); acts = acts.slice(1); all.push({ uuid: some[0].uuid, ok: false, error: { code: e.code, bn: e.message, en: e.message } }); continue
      }
      await gone(e)
      throw e
    } finally { state.syncing = false; tell() }
  }
  void sendPhotos()
  return all
})
/** Does something: at once on this device, and at the server as soon as there is a line. `queued` when the server has not heard it yet. */
export const act = async (type: string, data: Any): Promise<Any & { queued?: boolean }> => {
  const a: Act = { uuid: crypto.randomUUID(), type, data, at: new Date(now()).toISOString(), offline: !state.online || !navigator.onLine }
  a.n = await addAct(a); acts = [...acts, a]; redo()
  try {
    const r = (await send()).find((x) => x.uuid === a.uuid)
    if (r && !r.ok) throw new No(r.error!.code, r.error!.bn, r.error!.en, 422, r.error!)
    return r?.result ?? {}
  } catch (e) {
    if (e instanceof Offline) return { queued: true }
    // Refused as a whole (package ended, signed out): it stays here and goes later.
    if (e instanceof No && acts.includes(a) && (e.status === 402 || e.status === 403)) { await dropActs([a.n!]); acts = acts.filter((x) => x !== a); redo() }
    if (e instanceof No && e.status === 401) return { queued: true }
    throw e
  }
}
export const sync = (): Promise<void> => (acts.length ? send().then(() => {}, () => {}) : inLine(async () => {
  try {
    for (;;) { const n = await call<News>(`feed${query({ since: rev, stamp, boot: mark })}`); await learn(n); if (!n.feed.more) break }
    over(); state.stage = 'in'; tell(); void sendPhotos()
  } catch (e) { if (!(await gone(e))) throw e }
}).catch(() => {}))
/** First the small number, and the rest only when it moved. */
export const pulse = async () => { if (acts.length) return sync(); try { const p = await call<{ rev: number }>('pulse', undefined, 6000); const back = !state.online; state.online = true; if (p.rev !== rev || back) await sync() } catch (e) { await gone(e) } }

// ------------------------------------------------------------------ numbers of this device
const atLeast = async (last: { bill: number; token: number }) => { const c = (await meta<Any>('numbers')) ?? {}; const pend = (k: string, re: RegExp) => Math.max(0, ...acts.map((a) => Number(re.exec(String(a.data[k] ?? ''))?.[1] ?? 0))); await keep('numbers', { ...c, bill: Math.max(last.bill, pend('no', /-(\d+)$/)), day: today(), token: Math.max(last.token, c.day === today() ? (c.token ?? 0) : 0) }) }
let counting: Promise<unknown> = Promise.resolve()
const count = (f: (c: Any) => string): Promise<string> => { const p = counting.then(async () => { const c = (await meta<Any>('numbers')) ?? { bill: 0, token: 0 }; const x = f(c); await keep('numbers', c); return x }); counting = p.catch(() => {}); return p }
const prefix = () => (state.boot?.device?.prefix as string) ?? 'Q'
/** A-000123 without a gap, also without internet. */
export const billNo = () => count((c) => `${prefix()}-${String((c.bill = (c.bill ?? 0) + 1)).padStart(6, '0')}`)
/** The number of a bill that was refused is used again. */
export const giveBack = (no: string) => count((c) => { if (Number(no.split('-')[1]) === c.bill) c.bill--; return '' })
export const tokenNo = () => count((c) => { if (c.day !== today()) { c.day = today(); c.token = 0 } return `${prefix()}${(c.token = (c.token ?? 0) + 1)}` })

// ------------------------------------------------------------------ pictures
/** Made small before it leaves the phone. A picture that has to prove something gets the time written on it. */
export const shrink = async (file: Blob, most = 1280, stamp?: string): Promise<Blob> => { const img = await createImageBitmap(file, { imageOrientation: 'from-image' }), k = Math.min(1, most / Math.max(img.width, img.height)), c = document.createElement('canvas'); c.width = Math.round(img.width * k); c.height = Math.round(img.height * k); const x = c.getContext('2d')!; x.fillStyle = '#fff'; x.fillRect(0, 0, c.width, c.height); x.drawImage(img, 0, 0, c.width, c.height); if (stamp !== undefined) { const h = Math.round(c.width / 22), words = `${day(new Date(), true)} ${clock(new Date())}  ${stamp}`; x.fillStyle = '#241614'; x.fillRect(0, c.height - h * 1.8, c.width, h * 1.8); x.fillStyle = '#fff'; x.font = `600 ${h}px ${family(lookNow().body)}, sans-serif`; x.fillText(words, h * 0.6, c.height - h * 0.6) } return new Promise((r) => c.toBlob((b) => r(b!), 'image/jpeg', 0.8)) }
export const fresh = new Map<string, string>()
export const photo = async (file: Blob, subject: string, of: string, stamp?: string): Promise<string> => { const uuid = crypto.randomUUID(), blob = await shrink(file, subject === 'item' ? 900 : 1280, stamp); fresh.set(uuid, URL.createObjectURL(blob)); await addPhoto({ uuid, subject, of, blob }); void sendPhotos(); return uuid }
let sending = false
const sendPhotos = async () => {
  if (sending) return
  sending = true
  try { for (const p of await loadPhotos()) { const f = new FormData(); f.set('uuid', p.uuid); f.set('subject', p.subject); f.set('of', p.of); f.set('picture', p.blob, 'p.jpg'); try { await call('files', f, 40000); await dropPhoto(p.uuid) } catch (e) { if (e instanceof Offline) break; if (e instanceof No && e.status !== 429) { if (e.status !== 402) await dropPhoto(p.uuid) } } } } finally { sending = false }
}

// ------------------------------------------------------------------ start and end
export const start = async () => {
  await loadKeys()
  const [r, a, m] = await Promise.all([loadRows(), loadActs(), Promise.all(['rev', 'stamp', 'boot', 'balances', 'syncedAt', 'branch'].map((k) => meta<Any>(k)))])
  for (const { t, ...x } of r) base[t]?.set(x.id, x as Row)
  acts = a.sort((x, y) => x.n! - y.n!)
  rev = Number(m[0] ?? 0); stamp = String(m[1] ?? ''); state.balances = m[3] ?? null; state.syncedAt = (m[4] as unknown as string) ?? null; state.branch = (m[5] as unknown as string) ?? null; setBranch(state.branch)
  for (const p of await loadPhotos()) fresh.set(p.uuid, URL.createObjectURL(p.blob))
  if (m[2]) { await dress(m[2]); state.stage = 'in' }
  redo()
  if (state.stage === 'in') void sync(); else { await sync(); if (state.stage === 'loading') { state.stage = 'out'; tell() } }
}
export const choose = async (b: string | null) => { state.branch = b; setBranch(b); await keep('branch', b); redo(); void sync() }
/** Somebody else takes the device. The rows of the one before go, because the next may see less. */
export const leave = async (all = false): Promise<string | null> => {
  if (acts.length) await send()
  const a = await call<{ next: string | null }>('session/leave', {}).catch(() => ({ next: null }))
  if (__APP__) await keepKey(all ? { key: undefined, device: undefined } : { key: undefined })
  const numbers = await meta('numbers')
  await wipe(); await keep('numbers', numbers); base = empty(); acts = []; rev = 0; stamp = ''; mark = ''; state.boot = null; state.branch = null; setBranch(null); state.stage = 'out'; redo()
  return a.next
}
export const resync = async () => { stamp = ''; mark = ''; await sync() }

let live = 0
/** While such a screen is open and looked at, the device asks every few seconds whether something moved. */
export const useLive = () => useEffect(() => { live++; void pulse(); return () => { live-- } }, [])
let last = 0
setInterval(() => { if (document.hidden || state.stage !== 'in') return; const wait = live > 0 ? 4500 : state.online ? 45000 : 12000; if (Date.now() - last >= wait - 300) { last = Date.now(); void pulse() } }, 1500)
addEventListener('online', () => { if (state.stage === 'in') void sync() })
document.addEventListener('visibilitychange', () => { if (!document.hidden && state.stage === 'in') void pulse() })
/** Draws again by the clock, for minutes that run. */
export const useClock = (seconds = 20) => { const [, f] = useReducer((x: number) => x + 1, 0); useEffect(() => { const i = setInterval(f, seconds * 1000); return () => clearInterval(i) }, [seconds]) }
export const link = (path: string) => `${BASE}/${path}`
