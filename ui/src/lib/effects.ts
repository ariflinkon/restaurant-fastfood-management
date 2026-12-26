import { round, variantOf } from './calc'
import type { Any, Row, Table } from './db'

/**
 * What an act changes on this device before the server has answered. The server decides; when its rows come, these guesses are thrown away.
 * `Draft` gives copies, so the rows that came from the server stay as they are.
 */
export type Draft = { all(t: Table): Iterable<Row>; get(t: Table, id: string | null | undefined): Row | undefined; put(t: Table, r: Row): void; me: Any; branch: string }
const upd = (d: Draft, t: Table, id: string | null | undefined, set: Any) => { const r = d.get(t, id); if (r) d.put(t, { ...r, ...set }) }
const itemsOf = (d: Draft, order: string) => [...d.all('order_items')].filter((i) => i.order === order)
const openAt = (d: Draft, tables: string[]) => [...d.all('orders')].find((o) => o.state === 'open' && o.type === 'dine' && o.branch === d.branch && o.tables?.some((x: string) => tables.includes(x)))
const table = (d: Draft, id: string, set: Any) => { const r = d.get('records', id); if (r) d.put('records', { ...r, data: { ...r.data, ...set } }) }
const cache = new Map<string, string>()
/** The uuid of a dish inside a combo: the same on every device and on the server (Kitchen::child). */
const child = (id: string, n: number) => { const k = `${id}/${n}`; if (!cache.has(k)) cache.set(k, `${id.slice(0, 24)}${sha256(k).slice(0, 12)}`); return cache.get(k)! }
const money = (d: Draft, kind: string, line: Any, at: string) => {
  d.put('entries', { id: `${line.batch}-${line.n ?? 0}`, kind, money: 0, owed: 0, party: null, account: null, ref: null, text: null, category: null, undoes: null, branch: d.branch, member: d.me.id, day: at.slice(0, 10), created_at: at, waits: true, ...line })
  if (line.party && line.owed) { const p = d.get('parties', line.party); if (p) d.put('parties', { ...p, due: (p.due ?? 0) + line.owed }) }
}
const stock = (d: Draft, good: string, qty: number) => { const s = [...d.all('stocks')].find((x) => x.good === good && x.branch === d.branch); d.put('stocks', s ? { ...s, qty: s.qty + qty } : { id: `s-${good}`, good, branch: d.branch, qty }) }
const factorOf = (d: Draft, good: string, unit: string) => { const g = d.get('goods', good); return Number(g?.units?.find((u: Any) => u.name === unit)?.factor ?? ({ g: 1, kg: 1000, ml: 1, l: 1000, pcs: 1, hali: 4, dozen: 12 } as Any)[unit] ?? 1) }

const add = (d: Draft, order: Row, lines: Any[], state: string, at: string) => {
  const kot = 1 + Math.max(0, ...itemsOf(d, order.id).map((i) => i.kot ?? 0))
  for (const l of lines) {
    if (d.get('order_items', l.uuid)) continue
    const it = d.get('records', l.item)?.data
    if (!it) continue
    const v = variantOf(it, l.variant), opts = [...d.all('records')].filter((r) => r.kind === 'addons').flatMap((r) => r.data.options as Any[]), one = (id: string, more: Any): Row => ({ id, order: order.id, member: d.me.id, addons: null, parent: null, is_combo: false, billed: 0, note: l.note ?? null, state, kot: state === 'new' ? kot : 0, sent_at: state === 'new' ? at : null, cooking_at: null, ready_at: null, served_at: null, created_at: at, waits: true, ...more }) as Row
    d.put('order_items', one(l.uuid, { item: l.item, variant: v.id, name: it.name + (v.name ? ` (${v.name})` : ''), qty: l.qty, price: l.price, station: it.station ?? 'main', minutes: it.minutes ?? 0, is_combo: !!it.combo?.length, addons: l.addons?.length ? l.addons.map((a: string) => opts.find((o) => o.id === a)).filter(Boolean) : null }))
    ;(it.combo ?? []).forEach((c: Any, n: number) => { const dish = d.get('records', c.item)?.data; if (!dish) return; const size = variantOf(dish, c.variant); d.put('order_items', one(child(l.uuid, n), { item: c.item, variant: size.id, name: dish.name + (size.name ? ` (${size.name})` : ''), qty: l.qty * c.qty, price: 0, parent: l.uuid, station: dish.station ?? 'main', minutes: dish.minutes ?? 0 })) })
  }
}
const release = (d: Draft, order: string, from: string, at: string) => { const rows = itemsOf(d, order), kot = 1 + Math.max(0, ...rows.map((i) => i.kot ?? 0)); for (const i of rows) if (i.state === from) d.put('order_items', { ...i, state: 'new', kot, sent_at: at }) }
const pays = (d: Draft, kind: string, way: number, x: Any, at: string, batch: string, more: Any = {}) => (x.payments ?? []).forEach((p: Any, n: number) => money(d, kind, { batch, n, account: p.account, money: way * p.amount, owed: x.party ? -way * p.amount : 0, party: x.party ?? null, text: x.text ?? null, ref: x.ref ?? null, category: x.category ?? null, ...more }, at))

export const effects: Record<string, (d: Draft, x: Any, at: string, uuid: string) => void> = {
  'order.send': (d, x, at) => {
    let o = d.get('orders', x.uuid) ?? (x.type === 'dine' && x.tables?.length ? openAt(d, x.tables) : undefined)
    if (!o) {
      o = { id: x.uuid, no: x.no ?? '…', branch: d.branch, day: at.slice(0, 10), type: x.type, source: 'staff', state: 'open', platform: x.platform ?? null, party: x.party ?? null, member: d.me.id, rider: null, tables: x.tables ?? null, guests: x.guests ?? null, name: x.name ?? null, phone: x.phone ?? null, note: x.note ?? null, data: x.data ?? null, due_at: x.due_at ?? null, billed_at: null, at, closed_at: null, created_at: at, waits: true }
      d.put('orders', o)
      for (const tb of x.tables ?? []) table(d, tb, { dirty: false, seated_at: null })
    }
    add(d, o, x.items ?? [], x.hold ? 'held' : 'new', at)
  },
  'order.release': (d, x, at) => release(d, x.order, 'held', at),
  'order.accept': (d, x, at) => {
    const o = d.get('orders', x.order); if (!o) return
    const there = o.type === 'dine' ? openAt(d, o.tables ?? []) : undefined
    if (there) { for (const i of itemsOf(d, o.id)) d.put('order_items', { ...i, order: there.id }); d.put('orders', { ...o, state: 'merged' }); release(d, there.id, 'asked', at) } else { d.put('orders', { ...o, state: 'open', at }); release(d, o.id, 'asked', at) }
  },
  'order.refuse': (d, x) => upd(d, 'orders', x.order, { state: 'refused', note: x.reason }),
  'order.cancel': (d, x, at) => { upd(d, 'orders', x.order, { state: 'cancelled', closed_at: at }); for (const i of itemsOf(d, x.order)) d.put('order_items', { ...i, state: 'cancelled', reason: x.reason ?? null }) },
  'order.edit': (d, x, at) => {
    const o = d.get('orders', x.order); if (!o) return
    const set: Any = {}
    for (const k of ['party', 'guests', 'name', 'phone', 'note', 'due_at', 'tables', 'rider'] as const) if (k in x) set[k] = x[k]
    if (x.data || x.stage) set.data = { ...o.data, ...x.data, ...(x.stage ? { [`${x.stage}_at`]: at } : {}) }
    if ('bill_asked' in x) set.billed_at = x.bill_asked ? at : null
    if (x.type) set.type = x.type
    if (x.tables) for (const tb of o.tables ?? []) if (!x.tables.includes(tb)) table(d, tb, { dirty: true })
    d.put('orders', { ...o, ...set })
  },
  'order.join': (d, x) => { for (const w of x.with) { const o = d.get('orders', x.order), other = d.get('orders', w); if (!o || !other) continue; for (const i of itemsOf(d, w)) d.put('order_items', { ...i, order: o.id }); d.put('orders', { ...o, tables: [...new Set([...(o.tables ?? []), ...(other.tables ?? [])])], guests: (o.guests ?? 0) + (other.guests ?? 0) || null }); d.put('orders', { ...other, state: 'merged' }) } },
  'order.part': (d, x) => { const o = d.get('orders', x.order); if (!o) return; d.put('orders', { ...o, id: x.uuid, no: x.no ?? '…', tables: x.tables ?? null, party: null, waits: true }); if (x.tables) d.put('orders', { ...o, tables: (o.tables ?? []).filter((y: string) => !x.tables.includes(y)) }); for (const i of itemsOf(d, x.order)) if (x.items.includes(i.id) || x.items.includes(i.parent)) d.put('order_items', { ...i, order: x.uuid }) },
  'item.step': (d, x, at) => { const rank = ['new', 'cooking', 'ready', 'served'], to = rank.indexOf(x.state); for (const id of x.items) { const i = d.get('order_items', id); if (i && rank.includes(i.state)) d.put('order_items', { ...i, state: x.state, cooking_at: to >= 1 ? (i.cooking_at ?? at) : null, ready_at: to >= 2 ? (i.ready_at ?? at) : null, served_at: to >= 3 ? (i.served_at ?? at) : null }) } },
  'item.cancel': (d, x) => {
    const i = d.get('order_items', x.item); if (!i) return
    if (x.qty && x.qty < i.qty) { d.put('order_items', { ...i, id: x.uuid ?? `${i.id}-c`, qty: x.qty, state: 'cancelled', reason: x.reason ?? null }); d.put('order_items', { ...i, qty: i.qty - x.qty }) } else for (const k of itemsOf(d, i.order)) if (k.id === i.id || k.parent === i.id) d.put('order_items', { ...k, state: 'cancelled', reason: x.reason ?? null })
  },
  'bill.make': (d, x, at) => {
    const o = d.get('orders', x.order); if (!o) return
    const rows = itemsOf(d, o.id), lines = x.lines.map((l: Any) => { const i = rows.find((r) => r.id === l.line); return i && { line: i.id, item: i.item, variant: i.variant, name: i.name, addons: i.addons?.map((a: Any) => a.name) ?? null, qty: l.qty, price: i.price, category: d.get('records', i.item)?.data.category ?? null } }).filter(Boolean)
    const sub = lines.reduce((s: number, l: Any) => s + round(l.price * l.qty), 0), paid = (x.payments ?? []).reduce((s: number, p: Any) => s + p.amount, 0)
    d.put('bills', { id: x.uuid, order: o.id, no: x.no, token: null, branch: d.branch, party: x.party ?? o.party, platform: o.platform, member: d.me.id, waiter: o.member, refund_of: null, type: o.type, source: o.source, tables: o.tables, lines, sub, discount: x.shown?.discount ?? 0, service: x.shown?.service ?? 0, packing: x.packing ?? 0, fee: x.fee ?? 0, tips: x.tips ?? 0, vat_rate: x.vat_rate ?? 0, vat_in: x.vat_in ?? true, vat: x.shown?.vat ?? 0, rounding: x.shown?.rounding ?? 0, total: x.total, paid, due: x.total - paid, payments: x.payments, split: x.split ?? null, buyer: x.buyer ?? null, efd: x.efd ?? null, at, day: at.slice(0, 10), created_at: at, waits: true })
    ;(x.payments ?? []).forEach((p: Any, n: number) => p.account !== 'rider' && money(d, 'sale', { batch: x.uuid, n, account: p.account, money: p.amount, ref: x.uuid, text: x.no }, at))
    const owes = o.platform ?? x.party ?? o.party
    if (x.total > paid && owes) money(d, o.platform ? 'platform_sale' : 'sale_due', { batch: x.uuid, n: 99, party: owes, owed: x.total - paid, ref: x.uuid, text: x.no }, at)
    for (const l of x.lines) { const i = d.get('order_items', l.line); if (i) d.put('order_items', { ...i, billed: i.billed + l.qty }) }
    if (itemsOf(d, o.id).every((i) => i.state === 'cancelled' || i.parent || i.billed >= i.qty - 0.0001)) { d.put('orders', { ...o, state: 'closed', closed_at: at }); for (const tb of o.tables ?? []) table(d, tb, { dirty: true }) }
  },
  'bill.refund': (d, x, at) => { const b = d.get('bills', x.bill); if (!b) return; d.put('bills', { ...b, id: x.uuid, refund_of: b.id, no: x.no, lines: [], sub: -x.amount, discount: 0, total: -x.amount, vat: 0, tips: 0, service: 0, packing: 0, fee: 0, rounding: 0, paid: -x.amount, due: 0, payments: x.payments, reason: x.reason, at, day: at.slice(0, 10), waits: true }); (x.payments ?? []).forEach((p: Any, n: number) => money(d, 'refund', { batch: x.uuid, n, account: p.account, money: -p.amount, ref: x.uuid, text: x.no }, at)) },
  'shift.open': (d, x, at) => d.put('shifts', { id: x.uuid, branch: d.branch, opened_by: d.me.id, opened_at: at, closed_at: null, opening: x.opening, counted: null, diff: null }),
  'shift.close': (d, x, at) => upd(d, 'shifts', x.shift, { closed_at: at, counted: x.counted, closed_by: d.me.id }),
  'record.save': (d, x, at) => { const r = d.get('records', x.uuid); const data = { ...r?.data, ...x.data }; for (const k of Object.keys(data)) if (data[k] === null) delete data[k]; d.put('records', { id: x.uuid, kind: x.kind, branch: r ? r.branch : d.branch, member: r?.member ?? d.me.id, ref: 'ref' in x ? x.ref : (r?.ref ?? null), day: 'day' in x ? x.day : (r?.day ?? null), created_at: r?.created_at ?? at, waits: true, data, is_active: !x.off }) },
  'menu.import': (d, x, at) => { for (const g of x.goods ?? []) effects['good.save'](d, g, at, ''); for (const r of x.records ?? []) effects['record.save'](d, r, at, '') },
  'party.save': (d, x, at) => { const p = d.get('parties', x.uuid); d.put('parties', { due: 0, points: 0, visits: 0, spent: 0, last_at: null, created_at: at, ...p, id: x.uuid, kind: x.kind, name: x.name, phone: x.phone ?? p?.phone ?? null, address: x.address ?? p?.address ?? null, birthday: x.birthday ?? p?.birthday ?? null, is_active: x.is_active ?? true, data: { ...p?.data, ...(x.contract ? { contract: x.contract } : {}), ...('note' in x ? { note: x.note } : {}) }, waits: true }) },
  'good.save': (d, x) => { const g = d.get('goods', x.uuid); d.put('goods', { avg_cost: x.cost ?? 0, last_cost: x.cost ?? 0, ...g, id: x.uuid, name: x.name, kind: x.kind, category: x.category ?? null, base: x.base, units: x.units ?? null, low: x.low ?? 0, trim: x.trim ?? 0, shelf_days: x.shelf_days ?? null, is_active: x.is_active ?? true, waits: true }) },
  'stock.buy': (d, x, at, u) => { let sum = x.transport ?? 0; for (const l of x.lines) { stock(d, l.good, l.qty * factorOf(d, l.good, l.unit)); sum += l.price } const paid = (x.payments ?? []).reduce((s: number, p: Any) => s + p.amount, 0); pays(d, 'purchase', -1, { ...x, party: null }, at, u, { owed: 0 }); if (x.supplier && sum > paid) money(d, 'purchase', { batch: u, n: 99, party: x.supplier, owed: paid - sum, ref: x.uuid }, at); if (x.bazar) { const b = d.get('records', x.bazar); if (b) d.put('records', { ...b, data: { ...b.data, state: 'done', spent: sum, returned: x.returned ?? null } }) } },
  'stock.waste': (d, x) => { for (const l of x.lines) stock(d, l.good, -l.qty * factorOf(d, l.good, l.unit)) },
  'stock.meal': (d, x) => { for (const l of x.lines ?? []) stock(d, l.good, -l.qty * factorOf(d, l.good, l.unit)) },
  'money.expense': (d, x, at, u) => pays(d, 'expense', -1, { ...x, party: null }, at, u),
  'money.collect': (d, x, at, u) => pays(d, x.kind ?? 'collect', 1, x, at, u),
  'money.pay': (d, x, at, u) => pays(d, 'pay', -1, x, at, u),
  'member.attend': (d, x, at) => { const m = x.member ?? d.me.id, dd = x.day ?? at.slice(0, 10), r = [...d.all('records')].find((y) => y.kind === 'attend' && y.ref === m && y.day === dd); const set = x.what === 'absent' ? { absent: true, in: null, out: null } : { absent: false, [x.what]: x.time ?? new Date(at).toTimeString().slice(0, 5) }; d.put('records', { id: r?.id ?? `a-${m}-${dd}`, kind: 'attend', ref: m, day: dd, branch: d.branch, is_active: true, data: { in: null, out: null, ...r?.data, ...set } }) },
  'pot.start': (d, x, at) => d.put('records', { id: x.uuid, kind: 'pot', branch: d.branch, is_active: true, day: at.slice(0, 10), waits: true, data: { name: x.name, items: x.items, plates: x.plates, sold: 0, left: null, short: null, state: 'open', at } }),
  'pot.end': (d, x) => { const p = d.get('records', x.pot); if (p) d.put('records', { ...p, data: { ...p.data, state: 'done', left: x.left, short: p.data.plates - p.data.sold - x.left } }) },
}

/** SHA-256 without waiting, for the uuid of a dish in a combo; the browser only has one that answers later. */
function sha256(text: string): string {
  const K: number[] = [], H: number[] = [], rot = (x: number, n: number) => (x >>> n) | (x << (32 - n))
  for (let c = 2; K.length < 64; c++) { let p = true; for (let i = 2; i * i <= c; i++) if (c % i === 0) { p = false; break } if (p) { if (H.length < 8) H.push((Math.sqrt(c) * 2 ** 32) | 0); K.push((Math.cbrt(c) * 2 ** 32) | 0) } }
  const m = new TextEncoder().encode(text), len = ((m.length + 9 + 63) >> 6) << 6, b = new Uint8Array(len), v = new DataView(b.buffer)
  b.set(m); b[m.length] = 0x80; v.setUint32(len - 4, m.length * 8)
  for (let at = 0; at < len; at += 64) {
    const w = Array.from({ length: 16 }, (_, i) => v.getInt32(at + i * 4))
    for (let i = 16; i < 64; i++) { const x = w[i - 15], y = w[i - 2]; w[i] = (w[i - 16] + (rot(x, 7) ^ rot(x, 18) ^ (x >>> 3)) + w[i - 7] + (rot(y, 17) ^ rot(y, 19) ^ (y >>> 10))) | 0 }
    let [a, bb, c, d, e, f, g, h] = H
    for (let i = 0; i < 64; i++) { const t1 = (h + (rot(e, 6) ^ rot(e, 11) ^ rot(e, 25)) + ((e & f) ^ (~e & g)) + K[i] + w[i]) | 0, t2 = ((rot(a, 2) ^ rot(a, 13) ^ rot(a, 22)) + ((a & bb) ^ (a & c) ^ (bb & c))) | 0; h = g; g = f; f = e; e = (d + t1) | 0; d = c; c = bb; bb = a; a = (t1 + t2) | 0 }
    ;[a, bb, c, d, e, f, g, h].forEach((x, i) => { H[i] = (H[i] + x) | 0 })
  }
  return H.map((x) => (x >>> 0).toString(16).padStart(8, '0')).join('')
}
export const childId = child
