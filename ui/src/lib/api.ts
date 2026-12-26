import type { Any } from './db'
import { native } from './native'
import { isEn, t } from './words'

export const BASE = (__APP__ ? (import.meta.env.VITE_BASE as string) : (window.__BASE ?? location.origin)).replace(/\/$/, '')
/** The server said no, with words for the person who works here. */
export class No extends Error { constructor(public code: string, bn: string, en: string, public status = 422, public more: Any = {}) { super(isEn() ? en : bn) } }
/** There is no line to the server. */
export class Offline extends Error { constructor() { super(t('ইন্টারনেট নেই। নেট এলে আবার চেষ্টা করুন।', 'There is no internet. Try again later.')) } }

/** The app keeps its keys in the safe of the phone; a browser has them in a cookie that scripts cannot read. */
let keys: { key?: string; device?: string } = {}
export const loadKeys = async () => { if (__APP__) keys = JSON.parse((await native.secret('keys')) ?? '{}') }
export const keepKey = async (k: Partial<typeof keys>) => { keys = { ...keys, ...k }; if (__APP__) await native.secret('keys', JSON.stringify(keys)) }
export const hasKey = () => !__APP__ || !!keys.key
let branch: string | null = null
export const setBranch = (b: string | null) => { branch = b }

export const headers = (): Record<string, string> => ({ Accept: 'application/json', 'X-Resto': '1', ...(__APP__ ? { 'X-Resto-App': '1', ...(keys.key ? { Authorization: `Bearer ${keys.key}` } : {}), ...(keys.device ? { 'X-Resto-Device': keys.device } : {}) } : {}), ...(branch ? { 'X-Branch': branch } : {}) })
export const call = async <T = Any>(path: string, body?: Any | FormData, wait = 12000): Promise<T> => {
  let a: Response
  try { a = await fetch(`${BASE}/api/${path}`, { method: body ? 'POST' : 'GET', headers: { ...headers(), ...(body && !(body instanceof FormData) ? { 'Content-Type': 'application/json' } : {}) }, body: body instanceof FormData ? body : body && JSON.stringify(body), credentials: __APP__ ? 'omit' : 'same-origin', signal: AbortSignal.timeout(wait) }) } catch { throw new Offline() }
  if (a.status === 502 || a.status === 503 || a.status === 504) throw new Offline()
  const j = (await a.json().catch(() => null)) as Any | null
  if (a.ok && j) return j as T
  const e = j?.error as Any | undefined
  if (a.status === 429 && !e) throw new No('SLOW', 'একটু পরে আবার চেষ্টা করুন।', 'Try again in a moment.', 429)
  throw new No(e?.code ?? 'ERROR', e?.bn ?? (a.status === 422 ? 'কিছু ঘর ঠিকভাবে পূরণ হয়নি।' : 'কাজটি হয়নি। আবার চেষ্টা করুন।'), e?.en ?? j?.message ?? 'That did not work. Try again.', a.status, e ?? {})
}
export const query = (q: Record<string, string | number | boolean | null | undefined>) => { const s = new URLSearchParams(Object.entries(q).filter(([, v]) => v !== null && v !== undefined && v !== false).map(([k, v]) => [k, v === true ? '1' : String(v)])).toString(); return s ? `?${s}` : '' }
export const photoUrl = (shop: string, uuid: string) => `${BASE}/api/public/photo/${shop}/${uuid}`
