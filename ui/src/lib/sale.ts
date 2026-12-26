import { inSlot, isOut, offerOff, priceOf, round, variantOf, type Line } from './calc'
import type { Any, Row } from './db'
import { branchNow, records, row, rows, setting, touch, shop } from './store'
import { minutes, t, taka, today } from './words'

export type CartItem = { uuid: string; item: string; variant: string; addons: string[]; qty: number; price: number; note: string | null; name: string }
export type Cart = { order: string | null; type: string; platform: string | null; tables: string[]; guests: number | null; party: string | null; name: string | null; phone: string | null; note: string | null; due_at: string | null; data: Any; items: CartItem[] }
const empty = (): Cart => ({ order: null, type: 'parcel', platform: null, tables: [], guests: null, party: null, name: null, phone: null, note: null, due_at: null, data: {}, items: [] })
/** What is chosen but not sent. It lives through a closed app. */
export let cart: Cart = { ...empty(), ...JSON.parse(localStorage.getItem('cart') ?? '{}') }
export const setCart = (x: Partial<Cart>) => { cart = { ...cart, ...x }; localStorage.setItem('cart', JSON.stringify(cart)); touch() }
export const clearCart = (keep: Partial<Cart> = {}) => { cart = { ...empty(), ...keep }; localStorage.setItem('cart', JSON.stringify(cart)); touch() }

export const items = () => [...records('item')].sort((a, b) => (a.data.sort ?? 0) - (b.data.sort ?? 0) || a.data.name.localeCompare(b.data.name))
export const categories = () => [...records('category')].sort((a, b) => (a.data.sort ?? 0) - (b.data.sort ?? 0))
export const title = (x: Any, en: boolean) => (en && x.name_en ? x.name_en : x.name)
export const options = () => records('addons').flatMap((r) => r.data.options as Any[])
export const canSell = (i: Row) => !isOut(i.data) && inSlot(i.data, shop().settings)
export const oneFor = (i: Row, variant: string, addons: string[], type: string, platform: string | null) => priceOf(i.data, variant, type, platform) + addons.reduce((s, a) => s + Number(options().find((o) => o.id === a)?.price ?? 0), 0)
export const nameOf = (i: Row, variant: string) => { const v = variantOf(i.data, variant); return i.data.name + (v.name ? ` (${v.name})` : '') }
/** Another kind of order can have other prices. */
export const reprice = (type: string, platform: string | null) => cart.items.map((l) => { const i = row('records', l.item); return i ? { ...l, price: oneFor(i, l.variant, l.addons, type, platform) } : l })
export const cartSum = () => cart.items.reduce((s, l) => s + round(l.price * l.qty), 0)
/** What sells most here, from the orders this device knows. */
export const popular = (n = 12) => { const c = new Map<string, number>(); for (const i of rows('order_items')) if (!i.parent && i.state !== 'cancelled') c.set(i.item, (c.get(i.item) ?? 0) + i.qty); return items().filter((i) => i.data.popular || c.has(i.id)).sort((a, b) => Number(!!b.data.popular) * 1e6 + (c.get(b.id) ?? 0) - Number(!!a.data.popular) * 1e6 - (c.get(a.id) ?? 0)).slice(0, n) }

const mine = (o: Row) => o.branch === branchNow()
export const openOrders = () => rows('orders').filter((o) => mine(o) && o.state === 'open').sort((a, b) => a.at.localeCompare(b.at))
export const askedOrders = () => rows('orders').filter((o) => mine(o) && o.state === 'asked')
export const orderAt = (table: string) => rows('orders').find((o) => mine(o) && o.state === 'open' && o.type === 'dine' && o.tables?.includes(table))
export const itemsIn = (order: string) => rows('order_items').filter((i) => i.order === order)
export const live = (order: string) => itemsIn(order).filter((i) => i.state !== 'cancelled' && !i.parent)
export const openLines = (order: string) => live(order).filter((i) => i.qty - i.billed > 0.0001)
export const orderSum = (order: string) => live(order).reduce((s, i) => s + round(i.price * i.qty), 0)
/** What still has to be paid at a table, with nothing added. */
export const openSum = (order: string) => openLines(order).reduce((s, i) => s + round(i.price * (i.qty - i.billed)), 0)
export const kitchenState = (order: string): string => { const l = itemsIn(order).filter((i) => i.state !== 'cancelled' && !i.is_combo); if (!l.length) return 'new'; const has = (...s: string[]) => l.some((i) => s.includes(i.state)); return has('held') && !has('new', 'cooking', 'ready', 'served') ? 'held' : has('new') && !has('cooking') ? 'new' : has('new', 'cooking') ? 'cooking' : has('ready') ? 'ready' : 'served' }

export type TableState = 'free' | 'sat' | 'eats' | 'pays' | 'dirty'
export const tableState = (tb: Row): { state: TableState; order?: Row; minutes: number; long: boolean; booked?: Row } => {
  const order = orderAt(tb.id), soon = records('booking').find((b) => b.data.state === 'booked' && b.data.tables?.includes(tb.id) && Math.abs(new Date(b.data.at).getTime() - Date.now()) < 90 * 60000)
  if (!order) return tb.data.seated_at && minutes(tb.data.seated_at) < 240 ? { state: 'sat', minutes: minutes(tb.data.seated_at), long: false } : { state: tb.data.dirty ? 'dirty' : 'free', minutes: 0, long: false, booked: soon }
  const m = minutes(order.at)
  return { state: order.billed_at ? 'pays' : live(order.id).some((i) => i.state === 'served') ? 'eats' : 'sat', order, minutes: m, long: m >= setting('alerts').table_minutes, booked: soon }
}
export const tableWord = (s: string) => ({ free: t('খালি', 'Free'), sat: t('বসেছে', 'Seated'), eats: t('খাচ্ছে', 'Eating'), pays: t('বিল চেয়েছে', 'Wants the bill'), dirty: t('পরিষ্কার বাকি', 'To be cleaned') })[s] ?? s

export const goodOffers = (lines: Line[]) => records('offer').map((o) => ({ o, off: offerOff({ data: o.data }, lines) })).filter((x) => x.off > 0).sort((a, b) => b.off - a.off)
export const birthdayNear = (p: Row | undefined) => { if (!p?.birthday) return false; const now = new Date(`${today()}T12:00`), b = new Date(`${today().slice(0, 4)}${String(p.birthday).slice(4, 10)}T12:00`); return Math.abs(now.getTime() - b.getTime()) <= 3 * 86400000 }

/** The words of a message, with what belongs in the gaps. */
export const message = (texts: Record<string, string>, event: string, v: Any) => (texts[event] ?? '').replace(/\{(\w+)\}/g, (_, k: string) => (k === 'shop' ? shop().name : k === 'phone' ? (shop().phone ?? '') : (v[k] ?? '')))
export const money = taka
