/** Bangla first, English beside it: t('হোম', 'Home'). The words stand where they are used, so nobody has to look a key up. */
export type Lang = 'bn' | 'en'
let lang: Lang = 'bn'
export const setLang = (l: Lang) => { lang = l; if (typeof document === 'undefined') return; document.documentElement.lang = l; document.cookie = `resto_lang=${l};path=/;max-age=31536000;samesite=lax` }
export const isEn = () => lang === 'en'
export const t = (bn: string, en: string) => (lang === 'en' ? en : bn)

const BN = '০১২৩৪৫৬৭৮৯'
export const digits = (x: string | number) => (lang === 'en' ? String(x) : String(x).replace(/\d/g, (d) => BN[+d]))
/** What somebody typed in either kind of digits. */
export const plain = (x: string) => x.replace(/[০-৯]/g, (d) => String(BN.indexOf(d)))
const group = (n: string) => (n.length <= 3 ? n : n.slice(0, -3).replace(/\B(?=(\d{2})+$)/g, ',') + ',' + n.slice(-3))
/** ৳১,২৩,৪৫৬ from paisa */
export const taka = (paisa: number | null | undefined, sign = true) => {
  const p = Math.round(paisa ?? 0), a = Math.abs(p), rest = a % 100
  return digits(`${p < 0 ? '-' : ''}${sign ? '৳' : ''}${group(String(Math.floor(a / 100)))}${rest ? '.' + String(rest).padStart(2, '0') : ''}`)
}
export const num = (n: number | null | undefined, most = 2) => { const v = Number((n ?? 0).toFixed(most)); const [w, f] = String(Math.abs(v)).split('.'); return digits(`${v < 0 ? '-' : ''}${group(w)}${f ? '.' + f : ''}`) }
export const toPaisa = (text: string) => { const n = Number(plain(text).replace(/[, ৳]/g, '')); return Number.isFinite(n) ? Math.round(n * 100) : 0 }
export const toNum = (text: string) => { const n = Number(plain(text).replace(/[, ]/g, '')); return Number.isFinite(n) ? n : 0 }

const MONTHS = [['জানু', 'Jan'], ['ফেব্রু', 'Feb'], ['মার্চ', 'Mar'], ['এপ্রিল', 'Apr'], ['মে', 'May'], ['জুন', 'Jun'], ['জুলাই', 'Jul'], ['আগস্ট', 'Aug'], ['সেপ্টে', 'Sep'], ['অক্টো', 'Oct'], ['নভে', 'Nov'], ['ডিসে', 'Dec']]
const DAYS = [['রবি', 'Sun'], ['সোম', 'Mon'], ['মঙ্গল', 'Tue'], ['বুধ', 'Wed'], ['বৃহস্পতি', 'Thu'], ['শুক্র', 'Fri'], ['শনি', 'Sat']]
const pick = (w: string[]) => w[lang === 'en' ? 1 : 0]
export const weekday = (n: number) => pick(DAYS[n])
export const monthName = (m: string) => `${pick(MONTHS[+m.slice(5, 7) - 1])} ${digits(m.slice(0, 4))}`
const p2 = (n: number) => String(n).padStart(2, '0')
export const ymd = (d: Date = new Date()) => `${d.getFullYear()}-${p2(d.getMonth() + 1)}-${p2(d.getDate())}`
export const today = () => ymd()
export const plusDays = (day: string, n: number) => { const d = new Date(`${day}T12:00:00`); d.setDate(d.getDate() + n); return ymd(d) }
export const daysTo = (day: string) => Math.round((new Date(`${day}T12:00:00`).getTime() - new Date(`${today()}T12:00:00`).getTime()) / 86400000)
/** ২৬ ডিসে */
export const day = (d: string | Date, year = false) => { const x = typeof d === 'string' && d.length === 10 ? new Date(`${d}T12:00:00`) : new Date(d); return digits(`${x.getDate()} ${pick(MONTHS[x.getMonth()])}${year ? ` ${x.getFullYear()}` : ''}`) }
/** ৭:৩০ PM */
export const clock = (d: string | Date | number) => { const x = new Date(d), h = x.getHours(); return digits(`${h % 12 || 12}:${p2(x.getMinutes())} ${h < 12 ? 'AM' : 'PM'}`) }
export const hm = (text: string) => { const [h, m] = text.split(':').map(Number); return digits(`${h % 12 || 12}${m ? ':' + p2(m) : ''} ${h < 12 || h === 24 ? 'AM' : 'PM'}`) }
export const when = (d: string) => (ymd(new Date(d)) === today() ? clock(d) : `${day(d)}, ${clock(d)}`)
export const minutes = (from: string | null | undefined, to: number = Date.now()) => (from ? Math.max(0, Math.floor((to - new Date(from).getTime()) / 60000)) : 0)
export const ago = (d: string | null | undefined) => { if (!d) return t('কখনো না', 'never'); const m = minutes(d); return m < 1 ? t('এইমাত্র', 'just now') : m < 60 ? t(`${digits(m)} মিনিট আগে`, `${m} min ago`) : m < 1440 ? t(`${digits(Math.floor(m / 60))} ঘণ্টা আগে`, `${Math.floor(m / 60)} h ago`) : t(`${digits(Math.floor(m / 1440))} দিন আগে`, `${Math.floor(m / 1440)} days ago`) }
export const localInput = (d: string | Date) => { const x = new Date(d); return `${ymd(x)}T${p2(x.getHours())}:${p2(x.getMinutes())}` }
export const percent = (n: number) => `${num(n, 1)}%`
export const cleanPhone = (text: string) => { const n = plain(text).replace(/\D/g, '').replace(/^88(?=01)/, ''); return /^01[3-9]\d{8}$/.test(n) ? n : null }
