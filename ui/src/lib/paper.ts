import QR from 'qrcode'
import { family, lookNow } from './look'
import { native } from './native'

/** Every paper is drawn first and then printed as a picture, so Bangla is right on every printer. One list of lines makes a slip, a PDF or a picture to send. */
export type Cell = { text: string; w?: number; right?: boolean; bold?: boolean }
export type Part =
  | { kind: 'text'; text: string; size?: number; bold?: boolean; head?: boolean; centre?: boolean; right?: boolean; gap?: number; white?: boolean }
  | { kind: 'pair'; left: string; right: string; size?: number; bold?: boolean; gap?: number }
  | { kind: 'row'; cells: Cell[]; size?: number; head?: boolean; line?: boolean }
  | { kind: 'line'; dash?: boolean; thick?: number }
  | { kind: 'gap'; h: number }
  | { kind: 'qr'; text: string; size?: number; under?: string }
  | { kind: 'image'; image: CanvasImageSource & { width: number; height: number }; h: number }
  | { kind: 'break' }
export const T = (text: string, o: Omit<Extract<Part, { kind: 'text' }>, 'kind' | 'text'> = {}): Part => ({ kind: 'text', text, ...o })
export const P = (left: string, right: string, o: { size?: number; bold?: boolean; gap?: number } = {}): Part => ({ kind: 'pair', left, right, ...o })
export const LINE: Part = { kind: 'line' }
export const DASH: Part = { kind: 'line', dash: true }

const wrap = (x: CanvasRenderingContext2D, text: string, w: number) => {
  const out: string[] = []
  for (const para of text.split('\n')) {
    let now = ''
    for (const word of para.split(' ')) {
      const next = now ? `${now} ${word}` : word
      if (x.measureText(next).width <= w || !now) { now = next; while (x.measureText(now).width > w && now.length > 1) { let k = now.length - 1; while (k > 1 && x.measureText(now.slice(0, k)).width > w) k--; out.push(now.slice(0, k)); now = now.slice(k) } } else { out.push(now); now = word }
    }
    out.push(now)
  }
  return out
}
type Page = { w: number; pad: number; base: number; h?: number; margin?: number }
/** Draws onto pages of a width; without a height it is one long slip. */
export const draw = async (parts: Part[], p: Page): Promise<HTMLCanvasElement[]> => {
  const look = lookNow(), body = family(look.body), head = family(look.heading), big = { small: 0.92, normal: 1, large: 1.12 }[look.size]
  await document.fonts.ready
  const qrs = new Map<Part, HTMLCanvasElement>()
  for (const x of parts) if (x.kind === 'qr') { const c = document.createElement('canvas'); await QR.toCanvas(c, x.text, { margin: 0, width: Math.round((x.size ?? 0.42) * p.w), errorCorrectionLevel: 'M' }); qrs.set(x, c) }
  const pages: HTMLCanvasElement[] = [], inner = p.w - p.pad * 2, top = p.margin ?? Math.round(p.base * 0.7)
  let c!: HTMLCanvasElement, x!: CanvasRenderingContext2D, y = 0
  const paper = () => { c = document.createElement('canvas'); c.width = p.w; c.height = p.h ?? 12000; x = c.getContext('2d', { willReadFrequently: !p.h })!; x.fillStyle = '#fff'; x.fillRect(0, 0, c.width, c.height); x.fillStyle = '#000'; x.textBaseline = 'alphabetic'; y = top; pages.push(c) }
  const font = (size: number, bold?: boolean, title?: boolean) => { const px = Math.round(p.base * size * big); x.font = `${bold || title ? 700 : 500} ${px}px ${title ? head : body}, ${body}, sans-serif`; return px }
  const room = (h: number) => { if (p.h && y + h > p.h - top) paper(); else if (!p.h && y + h > c.height - 60) { const o = c, n = document.createElement('canvas'); n.width = c.width; n.height = c.height * 2; const nx = n.getContext('2d')!; nx.fillStyle = '#fff'; nx.fillRect(0, 0, n.width, n.height); nx.drawImage(o, 0, 0); pages[pages.length - 1] = c = n; x = nx; x.fillStyle = '#000' } }
  paper()
  for (const q of parts) {
    if (q.kind === 'gap') { y += q.h * p.base; continue }
    if (q.kind === 'break') { if (p.h) paper(); continue }
    if (q.kind === 'line') { room(p.base); y += p.base * 0.35; x.lineWidth = q.thick ?? Math.max(1.5, p.base / 14); x.strokeStyle = '#000'; x.setLineDash(q.dash ? [p.base / 4, p.base / 4] : []); x.beginPath(); x.moveTo(p.pad, y); x.lineTo(p.w - p.pad, y); x.stroke(); y += p.base * 0.45; continue }
    if (q.kind === 'qr') { const m = qrs.get(q)!; room(m.height + p.base * 2.4); x.drawImage(m, (p.w - m.width) / 2, y); y += m.height; if (q.under) { const px = font(0.9); y += px * 1.35; x.fillText(q.under, (p.w - x.measureText(q.under).width) / 2, y) } y += p.base * 0.6; continue }
    if (q.kind === 'image') { const h = q.h * p.base, w = Math.min(inner, (h * q.image.width) / q.image.height), hh = (w * q.image.height) / q.image.width; room(hh); x.drawImage(q.image, (p.w - w) / 2, y, w, hh); y += hh + p.base * 0.3; continue }
    if (q.kind === 'text') {
      const px = font(q.size ?? 1, q.bold, q.head), lh = px * 1.5
      const lines = wrap(x, q.text, inner - (q.white ? p.base : 0))
      if (q.white) { room(lh * lines.length + 8); x.fillRect(p.pad, y, inner, lh * lines.length + 6); x.fillStyle = '#fff' }
      for (const l of lines) { room(lh); font(q.size ?? 1, q.bold, q.head); const w = x.measureText(l).width; x.fillText(l, q.centre || q.white ? (p.w - w) / 2 : q.right ? p.w - p.pad - w : p.pad, y + lh * 0.72); y += lh }
      x.fillStyle = '#000'; if (q.white) y += 10
      y += (q.gap ?? 0) * p.base; continue
    }
    if (q.kind === 'pair') { const px = font(q.size ?? 1, q.bold), lh = px * 1.5, r = x.measureText(q.right).width, lines = wrap(x, q.left, inner - r - p.base * 0.6); room(lh * lines.length); font(q.size ?? 1, q.bold); x.fillText(q.right, p.w - p.pad - r, y + lh * 0.72); for (const l of lines) { x.fillText(l, p.pad, y + lh * 0.72); y += lh } y += (q.gap ?? 0) * p.base; continue }
    const px = font(q.size ?? 1, q.head), lh = px * 1.5, sum = q.cells.reduce((s, k) => s + (k.w ?? 1), 0), gap = p.base * 0.4
    const cut = q.cells.map((k) => { font(q.size ?? 1, q.head || k.bold); return wrap(x, k.text, (inner * (k.w ?? 1)) / sum - gap) }), high = Math.max(...cut.map((k) => k.length)) * lh
    room(high + 6)
    let at = p.pad
    q.cells.forEach((k, i) => { const w = (inner * (k.w ?? 1)) / sum; font(q.size ?? 1, q.head || k.bold); cut[i].forEach((l, n) => x.fillText(l, k.right ? at + w - x.measureText(l).width - (i === q.cells.length - 1 ? 0 : gap) : at, y + lh * n + lh * 0.72)); at += w })
    y += high
    if (q.line || q.head) { x.strokeStyle = q.head ? '#000' : '#bbb'; x.lineWidth = q.head ? 2 : 1; x.setLineDash([]); x.beginPath(); x.moveTo(p.pad, y + 2); x.lineTo(p.w - p.pad, y + 2); x.stroke(); y += 6 }
  }
  if (!p.h) { const n = document.createElement('canvas'); n.width = p.w; n.height = Math.ceil(y + p.base); n.getContext('2d')!.drawImage(c, 0, 0); return [n] }
  return pages
}
/** 58 mm paper has 384 dots, 80 mm paper 576. */
export const slip = async (parts: Part[], width: 58 | 80 = 80) => (await draw(parts, width === 58 ? { w: 384, pad: 6, base: 21 } : { w: 576, pad: 10, base: 25 }))[0]

/** A picture as the commands of ESC/POS: black or white dots, in strips a small printer can keep. */
export const dots = (c: HTMLCanvasElement, cut = true): Uint8Array => {
  const { data } = c.getContext('2d')!.getImageData(0, 0, c.width, c.height), wide = c.width >> 3, out: number[] = [0x1b, 0x40]
  for (let top = 0; top < c.height; top += 200) {
    const h = Math.min(200, c.height - top)
    out.push(0x1d, 0x76, 0x30, 0, wide & 255, wide >> 8, h & 255, h >> 8)
    for (let y = top; y < top + h; y++) for (let b = 0; b < wide; b++) { let v = 0; for (let i = 0; i < 8; i++) { const k = (y * c.width + b * 8 + i) * 4; if (data[k] * 0.3 + data[k + 1] * 0.59 + data[k + 2] * 0.11 < 150) v |= 128 >> i } out.push(v) }
  }
  out.push(0x1b, 0x64, 4)
  if (cut) out.push(0x1d, 0x56, 66, 0)
  return new Uint8Array(out)
}
const blobOf = (c: HTMLCanvasElement, type = 'image/png') => new Promise<Blob>((r) => c.toBlob((b) => r(b!), type, 0.86))
export const picture = (c: HTMLCanvasElement) => blobOf(c)

/** The smallest PDF there is: every page is one picture. */
export const pdf = async (pages: HTMLCanvasElement[], mm?: [number, number]): Promise<Uint8Array> => {
  const enc = new TextEncoder(), bits: Uint8Array[] = [], at: number[] = []
  let size = 0
  const put = (b: Uint8Array | string) => { const u = typeof b === 'string' ? enc.encode(b) : b; bits.push(u); size += u.length }, obj = (n: number, body: () => void) => { at[n] = size; put(`${n} 0 obj\n`); body(); put('\nendobj\n') }
  put('%PDF-1.4\n')
  obj(1, () => put('<</Type/Catalog/Pages 2 0 R>>'))
  obj(2, () => put(`<</Type/Pages/Count ${pages.length}/Kids[${pages.map((_, i) => `${3 + i * 3} 0 R`).join(' ')}]>>`))
  for (const [i, c] of pages.entries()) {
    const n = 3 + i * 3, w = ((mm?.[0] ?? 210) / 25.4) * 72, h = mm ? (mm[1] / 25.4) * 72 : (w * c.height) / c.width, jpg = new Uint8Array(await (await blobOf(c, 'image/jpeg')).arrayBuffer()), draw = `q ${w.toFixed(2)} 0 0 ${h.toFixed(2)} 0 0 cm /I Do Q`
    obj(n, () => put(`<</Type/Page/Parent 2 0 R/MediaBox[0 0 ${w.toFixed(2)} ${h.toFixed(2)}]/Resources<</XObject<</I ${n + 1} 0 R>>>>/Contents ${n + 2} 0 R>>`))
    obj(n + 1, () => { put(`<</Type/XObject/Subtype/Image/Width ${c.width}/Height ${c.height}/ColorSpace/DeviceRGB/BitsPerComponent 8/Filter/DCTDecode/Length ${jpg.length}>>stream\n`); put(jpg); put('\nendstream') })
    obj(n + 2, () => put(`<</Length ${draw.length}>>stream\n${draw}\nendstream`))
  }
  const start = size, count = at.length
  put(`xref\n0 ${count}\n0000000000 65535 f \n${at.slice(1).map((o) => `${String(o).padStart(10, '0')} 00000 n \n`).join('')}trailer<</Size ${count}/Root 1 0 R>>\nstartxref\n${start}\n%%EOF`)
  const all = new Uint8Array(size); let k = 0
  for (const b of bits) { all.set(b, k); k += b.length }
  return all
}
/** An A4 page, 150 dots to an inch. */
export const a4 = (parts: Part[]) => draw(parts, { w: 1240, h: 1754, pad: 90, base: 25, margin: 80 })
export const pdfFile = async (parts: Part[], name: string) => { const p = await pdf(await a4(parts)); await native.give(new Blob([p as BlobPart], { type: 'application/pdf' }), `${name}.pdf`) }

/** The print window: of the phone, or of the browser with the picture on a page of the right width. */
export const windowPrint = async (pages: HTMLCanvasElement[], mm: number, name: string): Promise<void> => {
  if (__APP__) return native.printPdf(name, await pdf(pages, mm === 210 ? undefined : [mm, (mm * pages[0].height) / pages[0].width]))
  const urls = await Promise.all(pages.map(async (c) => URL.createObjectURL(await blobOf(c)))), f = document.createElement('iframe')
  f.style.cssText = 'position:fixed;right:0;bottom:0;width:0;height:0;border:0'
  f.srcdoc = `<!doctype html><title>${name.replace(/[<&]/g, '')}</title><style>@page{size:${mm === 210 ? 'A4' : `${mm}mm ${Math.ceil((mm * pages[0].height) / pages[0].width) + 4}mm`};margin:0}body{margin:0}img{display:block;width:${mm}mm;page-break-after:always}</style>${urls.map((u) => `<img src="${u}">`).join('')}`
  await new Promise<void>((done) => { f.onload = () => done(); document.body.append(f) })
  await Promise.all([...f.contentDocument!.images].map((i) => i.decode().catch(() => {})))
  f.contentWindow!.focus(); f.contentWindow!.print()
  setTimeout(() => { f.remove(); urls.forEach((u) => URL.revokeObjectURL(u)) }, 60000)
}
export const loadImage = (url: string) => new Promise<HTMLImageElement | null>((r) => { const i = new Image(); i.crossOrigin = 'anonymous'; i.onload = () => r(i); i.onerror = () => r(null); i.src = url })
