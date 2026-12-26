/** The same sums as app/Support/Calc.php, Menu.php and Offers.php of the server: a bill that was written without internet is right to the paisa. */
import type { Any } from './db'
import { num, t } from './words'
export const round = (n: number) => Math.floor(Number(n.toFixed(6)) + 0.5)
export type BillIn = { sub: number; discount?: number; service_pct?: number; packing?: number; fee?: number; tips?: number; vat_rate?: number; vat_in?: boolean }
export const billSums = (b: BillIn) => {
  const discount = Math.min(b.sub, Math.max(0, b.discount ?? 0)), service = round(((b.sub - discount) * (b.service_pct ?? 0)) / 100)
  const packing = b.packing ?? 0, fee = b.fee ?? 0, tips = b.tips ?? 0, taxable = b.sub - discount + service + packing, rate = b.vat_rate ?? 0, inside = b.vat_in ?? true
  const vat = rate <= 0 ? 0 : round(inside ? (taxable * rate) / (100 + rate) : (taxable * rate) / 100), exact = taxable + (inside ? 0 : vat) + fee + tips, total = round(exact / 100) * 100
  return { sub: b.sub, discount, service, packing, fee, tips, vat, rounding: total - exact, total }
}
export const cut = (gross: number, c: Any | null | undefined) => { const n = (k: string) => Number(c?.[k] ?? 0), com = (gross * n('commission')) / 100; return round(com + (com * n('vat')) / 100 + (gross * n('pay')) / 100 + (gross * n('other')) / 100) }
/** What a dish has to cost at a platform so that as much stays as at the table. */
export const platformPrice = (price: number, c: Any | null | undefined, extra = 0) => { const n = (k: string) => Number(c?.[k] ?? 0), share = (n('commission') * (1 + n('vat') / 100) + n('pay') + n('other')) / 100; return share >= 0.95 ? 0 : Math.ceil((price + extra) / (1 - share) / 500) * 500 }

export const variantOf = (item: Any, id?: string | null) => item.variants.find((v: Any) => v.id === id) ?? item.variants[0]
export const priceOf = (item: Any, variant: string | null | undefined, type: string, platform?: string | null): number => { const v = variantOf(item, variant); return Number(v.prices?.[type === 'platform' ? (platform ?? '') : type === 'pre' ? 'parcel' : type] ?? v.price) }
const two = (n: number) => String(n).padStart(2, '0')
export const hhmm = (d: Date) => `${two(d.getHours())}:${two(d.getMinutes())}`
export const isOut = (item: Any, d = new Date()) => item.out === `${d.getFullYear()}-${two(d.getMonth() + 1)}-${two(d.getDate())}`
export const inSlot = (item: Any, settings: Any, d = new Date()) => { const s: string[] = item.slots ?? []; const now = hhmm(d); return !s.length || settings.slots.some((x: Any) => s.includes(x.id) && (!x.ramadan || settings.ramadan?.on) && now >= x.from && now <= x.to) }

export type Line = { item: string; category?: string | null; qty: number; price: number }
export const offerOff = (offer: { data: Any; is_active?: boolean }, lines: Line[], at = new Date()): number => {
  const o = offer.data, sub = lines.reduce((s, l) => s + round(l.price * l.qty), 0), now = hhmm(at), day = `${at.getFullYear()}-${two(at.getMonth() + 1)}-${two(at.getDate())}`
  if (offer.is_active === false || sub < (o.min ?? 0) || (o.until && day > o.until) || (o.days?.length && !o.days.map(Number).includes(at.getDay())) || (o.from && now < o.from) || (o.to && now > o.to) || (o.limit && (o.used ?? 0) >= o.limit)) return 0
  const any = !o.items?.length && !o.categories?.length, mine = lines.filter((l) => any || o.items?.includes(l.item) || o.categories?.includes(l.category ?? ''))
  const base = mine.reduce((s, l) => s + round(l.price * l.qty), 0)
  let off = 0
  if (o.type === 'percent') off = round((base * o.value) / 100)
  else if (o.type === 'amount') off = Math.min(base, Number(o.value))
  else { const buy = o.buy ?? 1, free = o.free ?? 1, prices = mine.flatMap((l) => Array(Math.max(0, Math.min(500, Math.floor(l.qty)))).fill(l.price) as number[]).sort((a, b) => a - b); off = prices.slice(0, Math.floor(prices.length / (buy + free)) * free).reduce((s, p) => s + p, 0) }
  return o.most > 0 ? Math.min(off, o.most) : off
}

const STD: Record<string, [string, number][]> = { g: [['g', 1], ['kg', 1000]], ml: [['ml', 1], ['l', 1000]], pcs: [['pcs', 1], ['hali', 4], ['dozen', 12]] }
/** Kilogram and gram, and the sacks and tins of a good itself: App\Support\Units. */
export const units = (good: Any): { name: string; factor: number }[] => [...STD[good.base].map(([name, factor]) => ({ name, factor })), ...(good.units ?? [])]
export const factor = (good: Any, unit: string): number => Number(units(good).findLast((u) => u.name === unit)?.factor ?? 1)
export const unitName = (u: string) => ({ g: t('গ্রাম', 'g'), kg: t('কেজি', 'kg'), ml: t('মিলি', 'ml'), l: t('লিটার', 'l'), pcs: t('পিস', 'pcs'), hali: t('হালি', 'fours'), dozen: t('ডজন', 'dozen') })[u] ?? u
/** 1500 g becomes ১.৫ কেজি */
export const amount = (qty: number, base: string) => (base === 'pcs' ? `${num(qty)} ${unitName('pcs')}` : Math.abs(qty) >= 1000 ? `${num(qty / 1000)} ${unitName(base === 'g' ? 'kg' : 'l')}` : `${num(qty)} ${unitName(base)}`)
/** The unit people buy it in. */
export const big = (base: string) => ({ g: 'kg', ml: 'l' })[base] ?? 'pcs'
