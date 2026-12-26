import { strFromU8, strToU8, unzipSync, zipSync } from 'fflate'
import { native } from './native'

/** Excel files, read and written here on the device. */
export type Grid = (string | number | null)[][]
const esc = (s: string) => s.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;').replace(/[\u0000-\u0008\u000b\u000c\u000e-\u001f]/g, '')
const col = (n: number): string => (n < 26 ? '' : col(Math.floor(n / 26) - 1)) + String.fromCharCode(65 + (n % 26))
export const xlsx = (sheets: { name: string; rows: Grid }[]): Uint8Array => {
  const one = (rows: Grid) => `<?xml version="1.0" encoding="UTF-8" standalone="yes"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><cols>${(rows[0] ?? ['']).map((_, i) => `<col min="${i + 1}" max="${i + 1}" width="${Math.min(46, 6 + Math.max(...rows.slice(0, 200).map((r) => String(r[i] ?? '').length)) * 1.2)}" customWidth="1"/>`).join('')}</cols><sheetData>${rows.map((r, y) => `<row r="${y + 1}">${r.map((v, x) => (v === null || v === undefined || v === '' ? '' : typeof v === 'number' ? `<c r="${col(x)}${y + 1}"><v>${v}</v></c>` : `<c r="${col(x)}${y + 1}" t="inlineStr"${y === 0 ? ' s="1"' : ''}><is><t xml:space="preserve">${esc(v)}</t></is></c>`)).join('')}</row>`).join('')}</sheetData></worksheet>`
  const names = sheets.map((s, i) => esc(s.name.replace(/[\\/?*[\]:]/g, ' ').slice(0, 28)) || `Sheet${i + 1}`), x = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>', R = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships', S = 'application/vnd.openxmlformats-officedocument.spreadsheetml'
  const f: Record<string, Uint8Array> = {
    '[Content_Types].xml': strToU8(`${x}<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="${S}.sheet.main+xml"/><Override PartName="/xl/styles.xml" ContentType="${S}.styles+xml"/>${sheets.map((_, i) => `<Override PartName="/xl/worksheets/sheet${i + 1}.xml" ContentType="${S}.worksheet+xml"/>`).join('')}</Types>`),
    '_rels/.rels': strToU8(`${x}<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="r1" Type="${R}/officeDocument" Target="xl/workbook.xml"/></Relationships>`),
    'xl/workbook.xml': strToU8(`${x}<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="${R}"><sheets>${names.map((n, i) => `<sheet name="${n}" sheetId="${i + 1}" r:id="r${i + 1}"/>`).join('')}</sheets></workbook>`),
    'xl/_rels/workbook.xml.rels': strToU8(`${x}<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">${sheets.map((_, i) => `<Relationship Id="r${i + 1}" Type="${R}/worksheet" Target="worksheets/sheet${i + 1}.xml"/>`).join('')}<Relationship Id="r${sheets.length + 1}" Type="${R}/styles" Target="styles.xml"/></Relationships>`),
    'xl/styles.xml': strToU8(`${x}<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><fonts count="2"><font><sz val="11"/><name val="Calibri"/></font><font><b/><sz val="11"/><name val="Calibri"/></font></fonts><fills count="1"><fill><patternFill patternType="none"/></fill></fills><borders count="1"><border/></borders><cellStyleXfs count="1"><xf/></cellStyleXfs><cellXfs count="2"><xf fontId="0"/><xf fontId="1" applyFont="1"/></cellXfs></styleSheet>`),
  }
  sheets.forEach((s, i) => { f[`xl/worksheets/sheet${i + 1}.xml`] = strToU8(one(s.rows)) })
  return zipSync(f)
}
export const giveXlsx = (name: string, sheets: { name: string; rows: Grid }[]) => native.give(new Blob([xlsx(sheets) as BlobPart], { type: 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' }), `${name}.xlsx`)

export const csv = (text: string): Grid => {
  const out: string[][] = [[]], first = text.split('\n')[0], sep = [',', ';', '\t'].reduce((a, b) => (first.split(b).length > first.split(a).length ? b : a))
  let cell = '', q = false
  const s = text.replace(/^\ufeff/, '')
  for (let i = 0; i < s.length; i++) { const c = s[i]; if (q) { if (c === '"' && s[i + 1] === '"') { cell += '"'; i++ } else if (c === '"') q = false; else cell += c } else if (c === '"') q = true; else if (c === sep) { out.at(-1)!.push(cell); cell = '' } else if (c === '\n') { out.at(-1)!.push(cell.replace(/\r$/, '')); cell = ''; out.push([]) } else cell += c }
  out.at(-1)!.push(cell.replace(/\r$/, ''))
  return out.filter((r) => r.some((c) => c.trim()))
}
/** The first sheet of an Excel or CSV file as rows of cells. */
export const readGrid = async (file: File): Promise<Grid> => {
  const b = new Uint8Array(await file.arrayBuffer())
  if (b[0] !== 0x50 || b[1] !== 0x4b) return csv(new TextDecoder().decode(b))
  // Only what is needed is unpacked, and nothing that would fill the memory.
  const f = unzipSync(b, { filter: (x) => /^xl\/(worksheets\/sheet\d+\.xml|sharedStrings\.xml|workbook\.xml|_rels\/workbook\.xml\.rels)$/.test(x.name) && x.originalSize < 80_000_000 }), xml = (n: string) => new DOMParser().parseFromString(strFromU8(f[n]), 'application/xml')
  const shared = f['xl/sharedStrings.xml'] ? [...xml('xl/sharedStrings.xml').getElementsByTagName('si')].map((s) => [...s.getElementsByTagName('t')].filter((x) => x.parentElement?.tagName !== 'rPh').map((x) => x.textContent).join('')) : []
  const id = xml('xl/workbook.xml').getElementsByTagName('sheet')[0]?.getAttribute('r:id'), rel = [...xml('xl/_rels/workbook.xml.rels').getElementsByTagName('Relationship')].find((r) => r.getAttribute('Id') === id)?.getAttribute('Target')?.replace(/^\/?(xl\/)?/, '')
  const sheet = xml(`xl/${rel ?? 'worksheets/sheet1.xml'}`)
  return [...sheet.getElementsByTagName('row')].map((r) => {
    const out: Grid[number] = []
    for (const c of r.getElementsByTagName('c')) {
      const at = [...(c.getAttribute('r') ?? '').replace(/\d/g, '')].reduce((n, ch) => n * 26 + ch.charCodeAt(0) - 64, 0) - 1, kind = c.getAttribute('t'), v = c.getElementsByTagName('v')[0]?.textContent ?? ''
      out[at < 0 ? out.length : at] = kind === 's' ? shared[+v] : kind === 'inlineStr' ? [...c.getElementsByTagName('t')].map((x) => x.textContent).join('') : kind === 'str' || kind === 'b' || kind === 'e' ? v : v === '' ? '' : Number(v)
    }
    return Array.from(out, (x) => x ?? '')
  }).filter((r) => r.some((c) => String(c).trim()))
}
