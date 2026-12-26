import { openDB, type IDBPDatabase } from 'idb'

/** What the device keeps: the rows of the restaurant, what still has to be sent, and a few things of the device itself. */
// eslint-disable-next-line @typescript-eslint/no-explicit-any
export type Any = Record<string, any>
export type Row = Any & { id: string }
export const TABLES = ['branches', 'members', 'parties', 'goods', 'stocks', 'lots', 'records', 'orders', 'order_items', 'bills', 'shifts', 'entries', 'conflicts'] as const
export type Table = (typeof TABLES)[number]
export type Act = { n?: number; uuid: string; type: string; data: Any; at: string; offline: boolean }

let opened: Promise<IDBPDatabase> | null = null
const db = () => (opened ??= openDB('resto', 1, { upgrade(d) { d.createObjectStore('rows', { keyPath: ['t', 'id'] }); d.createObjectStore('acts', { keyPath: 'n', autoIncrement: true }); d.createObjectStore('meta'); d.createObjectStore('photos', { keyPath: 'uuid' }) } }))

export const meta = async <T>(key: string): Promise<T | undefined> => (await db()).get('meta', key)
export const keep = async (key: string, value: unknown) => { await (await db()).put('meta', value, key) }
export const loadRows = async () => (await db()).getAll('rows') as Promise<(Row & { t: Table })[]>
export const loadActs = async () => (await db()).getAll('acts') as Promise<Act[]>
export const addAct = async (a: Act) => (await (await db()).add('acts', a)) as number
export const putAct = async (a: Act) => { await (await db()).put('acts', a) }
export const dropActs = async (ns: number[]) => { const x = (await db()).transaction('acts', 'readwrite'); for (const n of ns) void x.store.delete(n); await x.done }
/** Rows and the number they belong to are written together, so a battery that dies in between leaves nothing half. */
export const writeRows = async (tables: Partial<Record<Table, Row[]>>, metas: Any, fresh: boolean) => {
  const x = (await db()).transaction(['rows', 'meta'], 'readwrite')
  if (fresh) void x.objectStore('rows').clear()
  for (const [t, rows] of Object.entries(tables)) for (const r of rows ?? []) void x.objectStore('rows').put({ t, ...r })
  for (const [k, v] of Object.entries(metas)) void x.objectStore('meta').put(v, k)
  await x.done
}
export type Photo = { uuid: string; subject: string; of: string; blob: Blob }
export const addPhoto = async (p: Photo) => { await (await db()).put('photos', p) }
export const loadPhotos = async () => (await db()).getAll('photos') as Promise<Photo[]>
export const dropPhoto = async (uuid: string) => { await (await db()).delete('photos', uuid) }
export const wipe = async () => { const d = await db(); const x = d.transaction(['rows', 'acts', 'meta', 'photos'], 'readwrite'); for (const s of ['rows', 'acts', 'meta', 'photos']) void x.objectStore(s).clear(); await x.done }
