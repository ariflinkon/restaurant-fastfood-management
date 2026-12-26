import { round } from './calc'
import type { Any, Row } from './db'
import { native } from './native'
import { a4, DASH, dots, LINE, loadImage, P, picture, slip, T, windowPrint, type Part } from './paper'
import { link, records, row, rows, setting, shop, state, touch } from './store'
import { account, orderType } from './names'
import { clock, day, digits, isEn, minutes, num, percent, setLang, t, taka, when } from './words'

/** Tickets for the kitchen, bills for the guest, and the way they reach a printer. */
export type Printer = { kind: 'none' | 'lan' | 'bluetooth' | 'usb' | 'system'; host?: string | null; width?: 58 | 80 }
/** The printer this device has itself; a Bluetooth printer belongs to one phone. */
export const ownPrinter = (): Printer | null => JSON.parse(localStorage.getItem('printer') ?? 'null')
export const keepPrinter = (p: Printer | null) => { if (p) localStorage.setItem('printer', JSON.stringify(p)); else localStorage.removeItem('printer') }
export const printsKitchen = () => (localStorage.getItem('kot') ?? '1') === '1'
export const setPrintsKitchen = (on: boolean) => localStorage.setItem('kot', on ? '1' : '0')
export const receiptPrinter = (): Printer => ownPrinter() ?? (setting('receipt') as Printer)
/** A browser has no way to a printer in the network, only the print window. */
const reach = (p: Printer | null | undefined): Printer => (!p || p.kind === 'none' ? { kind: 'none' } : __APP__ ? p : { ...p, kind: 'system' })

type Job = { id: string; name: string; at: number; go: () => Promise<void>; problem: string }
/** Paper that did not come out. It stays here with a warning until it is printed or thrown away. */
export const stuck: Job[] = []
const print = async (name: string, printer: Printer, parts: Part[]) => {
  const p = reach(printer), width = p.width === 58 ? 58 : 80
  if (p.kind === 'none') return
  const go = async () => { const c = await slip(parts, width); if (p.kind === 'system') await windowPrint([c], width, name); else await native.slip(p.kind as 'lan', p.host ?? '', dots(c)) }
  try { await go() } catch (e) { stuck.push({ id: crypto.randomUUID(), name, at: Date.now(), go, problem: (e as Error).message }); touch() }
}
export const again = async (id: string) => { const j = stuck.find((x) => x.id === id); if (!j) return; try { await j.go(); drop(id) } catch (e) { j.problem = (e as Error).message; touch() } }
export const drop = (id: string) => { const i = stuck.findIndex((x) => x.id === id); if (i >= 0) stuck.splice(i, 1); touch() }

export const tableNames = (ids: string[] | null | undefined) => (ids ?? []).map((i) => row('records', i)?.data.name ?? '?').join(' + ')
export const place = (o: Row) => (o.tables?.length ? `${t('টেবিল', 'Table')} ${tableNames(o.tables)}` : o.platform ? (row('parties', o.platform)?.name ?? '') : orderType(o.type))

const ticket = (o: Row, items: Row[], title: string, what: string): Part[] => [
  T(title, { size: 1, bold: true, centre: true, white: what !== 'new' }), T(digits(o.no), { head: true, size: 3, centre: true }), T(place(o), { head: true, size: 1.6, centre: true }),
  P(clock(Date.now()), row('members', o.member)?.name ?? '', { size: 0.9 }), ...(o.platform && o.data?.platform_no ? [T(digits(o.data.platform_no), { size: 1, centre: true, bold: true })] : []), LINE,
  ...items.flatMap((i): Part[] => [T(`${num(i.qty)} × ${i.name}`, { size: 1.35, bold: true }), ...(i.addons?.length ? [T(`  + ${i.addons.map((a: Any) => a.name).join(', ')}`, { size: 1.05 })] : []), ...(i.note ? [T(`  » ${i.note}`, { size: 1.1, bold: true })] : []), ...(what === 'cancel' && i.reason ? [T(`  ${i.reason}`, { size: 1 })] : []), { kind: 'gap', h: 0.25 }]),
  ...(o.note ? [LINE, T(o.note, { size: 1.1, bold: true })] : []), ...(o.due_at ? [T(`${t('সময়', 'For')}: ${when(o.due_at)}`, { size: 1.2, bold: true })] : []),
]
/** One ticket for each counter that has something to do. */
export const kitchen = async (o: Row, items: Row[], what: 'new' | 'more' | 'cancel') => {
  if (!printsKitchen()) return
  const stations = setting('stations') as Any[], title = { new: t('নতুন অর্ডার', 'New order'), more: t('আরও যোগ হলো', 'Added'), cancel: t('বাতিল', 'Cancelled') }[what]
  for (const s of stations) { const mine = items.filter((i) => !i.is_combo && (i.station === s.id || (s === stations[0] && !stations.some((x) => x.id === i.station)))); if (mine.length) await print(`KOT ${o.no}`, s.printer, ticket(o, mine, `${title} · ${s.name}`, what)) }
}
export const itemsOf = (order: string) => rows('order_items').filter((i) => i.order === order)

const bilingual = async <R,>(work: () => R | Promise<R>) => { const before = isEn() ? 'en' : 'bn'; setLang(setting('receipt').language ?? 'bn'); try { return await work() } finally { setLang(before) } }
const logo = async () => { const l = shop().logo; return l ? await loadImage(l) : null }
/** The bill of the restaurant: its own logo, its own words. `part` is the share of one guest. */
export const billParts = async (b: Row, part?: { i: number; of: number; amount: number }): Promise<Part[]> => bilingual(async () => {
  const s = shop(), vat = setting('vat'), rc = setting('receipt'), img = await logo(), party = row('parties', b.party), back = b.refund_of
  return [
    ...(img ? [{ kind: 'image', image: img, h: 3.4 } as Part] : []), T(s.name, { head: true, size: 1.7, centre: true }), ...(s.address ? [T(s.address, { size: 0.85, centre: true })] : []), ...(s.phone ? [T(digits(s.phone), { size: 0.9, centre: true })] : []),
    ...(vat.on && vat.bin ? [T(`BIN: ${vat.bin}`, { size: 0.85, centre: true })] : []), ...(back ? [T(t('রিফান্ড', 'Refund'), { white: true, bold: true })] : []), DASH,
    P(`${t('বিল', 'Bill')} ${digits(b.no)}`, `${day(b.at)} ${clock(b.at)}`, { size: 0.9 }), P(b.tables?.length ? `${t('টেবিল', 'Table')} ${tableNames(b.tables)}` : orderType(b.type), row('orders', b.order) ? `${t('টোকেন', 'Token')} ${digits(row('orders', b.order)!.no)}` : '', { size: 0.9 }), ...(party ? [T(`${party.name}${party.phone ? ` · ${digits(party.phone)}` : ''}`, { size: 0.9 })] : []), DASH,
    ...(b.lines as Any[]).flatMap((l): Part[] => [P(`${l.name}${l.addons?.length ? ` + ${l.addons.join(', ')}` : ''}`, taka(round(l.price * l.qty), false)), ...(l.qty !== 1 ? [T(`  ${num(l.qty)} × ${taka(l.price, false)}`, { size: 0.85 })] : [])]), DASH,
    P(t('মোট', 'Subtotal'), taka(b.sub, false)), ...(([['ছাড়', 'Discount', -b.discount], ['সার্ভিস চার্জ', 'Service', b.service], ['প্যাকেজিং', 'Packing', b.packing], ['ডেলিভারি', 'Delivery', b.fee], ['টিপস', 'Tips', b.tips]] as [string, string, number][]).filter((x) => x[2]).map((x) => P(t(x[0], x[1]), taka(x[2], false)))),
    ...(b.vat ? [P(`${t('ভ্যাট', 'VAT')} ${percent(b.vat_rate)}${b.vat_in ? ` (${t('দামের ভেতরে', 'included')})` : ''}`, taka(b.vat, false))] : []), ...(b.rounding ? [P(t('খুচরা সমন্বয়', 'Rounding'), taka(b.rounding, false))] : []), LINE, P(t('সর্বমোট', 'Total'), taka(b.total), { size: 1.5, bold: true }),
    ...(b.payments ?? []).map((p: Any) => P(account(p.account), taka(p.amount, false), { size: 0.95 })), ...(b.due ? [P(t('বাকি', 'Due'), taka(b.due, false), { bold: true })] : []), ...(b.reason ? [T(b.reason, { size: 0.9 })] : []), ...(b.efd ? [T(`EFD/SDC: ${b.efd}`, { size: 0.85 })] : []),
    ...(part ? [LINE, T(t(`${digits(part.of)} ভাগের ${digits(part.i)} নম্বর`, `Share ${part.i} of ${part.of}`), { centre: true, bold: true }), T(taka(part.amount), { head: true, centre: true, size: 1.8 })] : []),
    ...(b.token && !back ? [{ kind: 'gap', h: 0.4 }, { kind: 'qr', text: link(`f/${b.token}`), size: 0.3, under: t('খাবার কেমন লাগল জানান', 'Tell us how it was') }] as Part[] : []), ...(rc.footer ? [T(rc.footer, { centre: true, size: 0.95 })] : []),
  ]
})
/** The bill before it is paid, with the payment code of the restaurant. */
export const preview = async (o: Row, lines: { name: string; qty: number; price: number }[], s: Any): Promise<Part[]> => bilingual(async () => { const img = await logo(), q = await payCode(); return [...(img ? [{ kind: 'image', image: img, h: 3 } as Part] : []), T(shop().name, { head: true, size: 1.6, centre: true }), T(t('এটি পরিশোধের রসিদ নয়', 'This is not a receipt'), { centre: true, size: 0.85 }), DASH, P(place(o), clock(Date.now())), DASH, ...lines.map((l) => P(`${num(l.qty)} × ${l.name}`, taka(round(l.price * l.qty), false))), DASH, ...(([['ছাড়', 'Discount', -s.discount], ['সার্ভিস চার্জ', 'Service', s.service], ['ভ্যাট', 'VAT', s.vat]] as [string, string, number][]).filter((x) => x[2]).map((x) => P(t(x[0], x[1]), taka(x[2], false)))), P(t('সর্বমোট', 'Total'), taka(s.total), { size: 1.5, bold: true }), ...(q ? [{ kind: 'image', image: q, h: 8 } as Part, T(t('QR স্ক্যান করে টাকা দিন', 'Scan to pay'), { centre: true })] : []), ...payLines().map((l) => T(l, { centre: true }))] })
export const payLines = () => { const p = setting('pay'); return (['bkash', 'nagad', 'rocket'] as const).filter((k) => p[k]).map((k) => `${account(k)}: ${digits(p[k])}`) }
export const payCode = async () => { const q = setting('pay').qr; return q ? await loadImage(link(`api/public/photo/${shop().id}/${q}`)) : null }

export const printBill = async (b: Row) => { const n = b.split?.way === 'equal' || b.split?.way === 'amount' ? (b.payments ?? []).filter((p: Any) => p.who) : []; await print(b.no, receiptPrinter(), await billParts(b)); for (const p of n) await print(b.no, receiptPrinter(), await billParts(b, { i: p.who, of: b.split.parts ?? n.length, amount: p.amount })) }
export const printParts = (name: string, parts: Part[]) => print(name, receiptPrinter().kind === 'none' ? { kind: 'system', width: 80 } : receiptPrinter(), parts)
export const billPicture = async (b: Row) => picture(await slip(await billParts(b), 80))

/** An invoice in the form of Mushak-6.3: seller, buyer, every line with its VAT. */
export const invoice = async (b: Row): Promise<Part[]> => {
  const vat = setting('vat'), s = shop(), r = b.vat_rate, c = (text: string, w = 1, right = true) => ({ text, w, right }), k = b.sub > 0 ? 1 - b.discount / b.sub : 1
  const lines = (b.lines as Any[]).map((l) => { const all = round(l.price * l.qty * k), v = b.vat_in ? round((all * r) / (100 + r)) : round((all * r) / 100); return { name: l.name as string, qty: l.qty as number, net: b.vat_in ? all - v : all, v } })
  return [T(t('কর চালানপত্র', 'Tax invoice'), { head: true, size: 1.8, centre: true }), T(t('মূসক-৬.৩ এর ছকে তৈরি', 'In the form of Mushak-6.3'), { centre: true }), { kind: 'gap', h: 0.8 },
    P(`${t('বিক্রেতা', 'Seller')}: ${vat.name || s.name}`, `${t('চালান', 'Invoice')} ${digits(b.no)}`, { bold: true }), P(`BIN: ${vat.bin ?? '-'}`, `${day(b.at, true)} ${clock(b.at)}`), T(vat.address || s.address || ''), ...(b.efd || rowEfd(b) ? [T(`EFD/SDC: ${b.efd ?? rowEfd(b)}`)] : []), { kind: 'gap', h: 0.5 },
    T(`${t('ক্রেতা', 'Buyer')}: ${b.buyer?.name ?? row('parties', b.party)?.name ?? t('সাধারণ ক্রেতা', 'Walk-in guest')}`, { bold: true }), ...(b.buyer?.address ? [T(b.buyer.address)] : []), ...(b.buyer?.bin ? [T(`BIN: ${b.buyer.bin}`)] : []), { kind: 'gap', h: 0.6 },
    { kind: 'row', head: true, size: 0.9, cells: [c(t('ক্রম', 'No'), 0.5, false), c(t('পণ্য বা সেবা', 'Goods or service'), 3, false), c(t('পরিমাণ', 'Quantity')), c(t('দাম', 'Price'), 1.2), c(t('হার', 'Rate'), 0.8), c(t('ভ্যাট', 'VAT'), 1.1), c(t('সহ মোট', 'Total'), 1.3)] },
    ...lines.map((l, i): Part => ({ kind: 'row', line: true, size: 0.9, cells: [c(digits(i + 1), 0.5, false), c(l.name, 3, false), c(num(l.qty)), c(taka(l.net, false), 1.2), c(percent(r), 0.8), c(taka(l.v, false), 1.1), c(taka(l.net + l.v, false), 1.3)] })), { kind: 'gap', h: 0.4 },
    ...(b.service + b.packing ? [P(t('সার্ভিস ও প্যাকেজিং', 'Service and packing'), taka(b.service + b.packing, false))] : []), P(t('মোট ভ্যাট', 'Total VAT'), taka(b.vat, false), { bold: true }), P(t('সর্বমোট', 'Grand total'), taka(b.total), { bold: true, size: 1.3 })]
}
const rowEfd = (b: Row) => records('efd').find((r) => r.ref === b.id)?.data.number as string | undefined
export const printInvoice = async (b: Row) => windowPrint(await a4(await invoice(b)), 210, `VAT ${b.no}`)

/** A sticker for every table, six on a page. */
export const stickers = async (tables: Row[]): Promise<HTMLCanvasElement[]> => {
  const pages: HTMLCanvasElement[] = []
  for (let i = 0; i < tables.length; i += 6) {
    const c = document.createElement('canvas'); c.width = 1240; c.height = 1754; const x = c.getContext('2d')!; x.fillStyle = '#fff'; x.fillRect(0, 0, 1240, 1754)
    for (const [n, tb] of tables.slice(i, i + 6).entries()) {
      const one = await slip([T(shop().name, { head: true, size: 1.5, centre: true }), { kind: 'qr', text: link(`t/${tb.ref}`), size: 0.52 }, T(`${t('টেবিল', 'Table')} ${digits(tb.data.name)}`, { head: true, size: 2, centre: true }), T(t('স্ক্যান করে মেনু দেখুন, অর্ডার দিন', 'Scan for the menu and to order'), { centre: true, size: 0.85 })], 80)
      const X = 40 + (n % 2) * 590, Y = 40 + Math.floor(n / 2) * 565
      x.setLineDash([8, 8]); x.strokeStyle = '#999'; x.strokeRect(X, Y, 570, 545); const k = Math.min(530 / one.width, 525 / one.height); x.drawImage(one, X + (570 - one.width * k) / 2, Y + (545 - one.height * k) / 2, one.width * k, one.height * k)
    }
    pages.push(c)
  }
  return pages
}
export const late = (i: Any, at = Date.now()) => ['new', 'cooking'].includes(i.state) && minutes(i.sent_at, at) >= (i.minutes || setting('alerts').late_minutes)
export const offlineNote = () => !state.online
