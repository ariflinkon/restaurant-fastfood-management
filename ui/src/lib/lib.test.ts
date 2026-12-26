import { describe, expect, it } from 'vitest'
import { amount, billSums, cut, factor, offerOff, platformPrice } from './calc'
import { csv } from './sheet'
import { cleanPhone, setLang, taka, toPaisa } from './words'

describe('sums', () => {
  it('counts a bill like the server does', () => {
    expect(billSums({ sub: 30000, vat_rate: 5, vat_in: false })).toMatchObject({ vat: 1500, total: 31500, rounding: 0 })
    expect(billSums({ sub: 50000, vat_rate: 5, vat_in: true, tips: 500 })).toMatchObject({ vat: 2381, total: 50500 })
    expect(billSums({ sub: 33333, discount: 3333, service_pct: 10, packing: 1000, vat_rate: 7.5, vat_in: false })).toEqual({ sub: 33333, discount: 3333, service: 3000, packing: 1000, fee: 0, tips: 0, vat: 2550, rounding: 50, total: 36600 })
    expect(billSums({ sub: 5000, discount: 9000 }).total).toBe(0)
  })
  it('knows what a platform keeps, and the price that makes up for it', () => {
    const c = { commission: 25, vat: 15 }
    expect(cut(20000, c)).toBe(5750)
    const p = platformPrice(20000, c)
    expect(p - cut(p, c)).toBeGreaterThanOrEqual(20000)
  })
  it('turns units into each other', () => {
    const rice = { base: 'g', units: [{ name: 'বস্তা', factor: 50000 }] }
    expect([factor(rice, 'kg'), factor(rice, 'বস্তা'), factor({ base: 'pcs' }, 'dozen')]).toEqual([1000, 50000, 12])
    setLang('bn')
    expect(amount(1500, 'g')).toBe('১.৫ কেজি')
  })
  it('gives one free with one', () => {
    const o = { data: { type: 'bogo', buy: 1, free: 1, items: ['a'] } }
    expect(offerOff(o, [{ item: 'a', qty: 3, price: 10000 }, { item: 'b', qty: 1, price: 5000 }])).toBe(10000)
  })
})
describe('words', () => {
  it('reads Bangla numbers', () => {
    expect([toPaisa('১,২৫০.৫০'), cleanPhone('+৮৮ ০১৭১২-৩৪৫৬৭৮')]).toEqual([125050, '01712345678'])
    expect(taka(12345600)).toContain('১,২৩,৪৫৬')
  })
  it('reads a CSV with quotes', () => expect(csv('no,name\n1,"a, ""b"""\n')).toEqual([['no', 'name'], ['1', 'a, "b"']]))
})
