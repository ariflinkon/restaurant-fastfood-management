import { useEffect, useId, useReducer, useRef, useState, useSyncExternalStore, type ReactNode } from 'react'
import { Offline } from '../lib/api'
import type { Any } from '../lib/db'
import { act, fresh, photo as keepPhoto, shop, state } from '../lib/store'
import { headers, photoUrl, BASE } from '../lib/api'
import { digits, plain, t, taka, today, toNum, toPaisa } from '../lib/words'
import { Icon } from './icons'

// ------------------------------------------------------------------ where we are
const read = () => (location.hash.replace(/^#\/?/, '') || 'home')
const hear = (f: () => void) => { addEventListener('hashchange', f); return () => removeEventListener('hashchange', f) }
export const useRoute = () => { const p = useSyncExternalStore(hear, read), [path, q] = p.split('?'); return { path: path.split('/'), q: new URLSearchParams(q) } }
export const go = (to: string, instead = false) => { if (instead) location.replace(`#/${to}`); else location.hash = `/${to}`; scrollTo(0, 0) }
export const back = () => { if (history.length > 1) history.back(); else go('home') }
const media = matchMedia('(min-width: 900px)')
export const useWide = () => useSyncExternalStore((f) => { media.addEventListener('change', f); return () => media.removeEventListener('change', f) }, () => media.matches)

// ------------------------------------------------------------------ sheets and short words, from anywhere
type Up = { id: number; node: ReactNode; close: () => void }
let ups: Up[] = [], words: { id: number; text: string; bad: boolean }[] = [], next = 1
const ears = new Set<() => void>()
const tell = () => { ears.forEach((e) => e()) }
export const toast = (text: string, bad = false) => { const id = next++; words = [...words.slice(-2), { id, text, bad }]; tell(); setTimeout(() => { words = words.filter((w) => w.id !== id); tell() }, bad ? 6000 : 2800) }
export const openSheet = (title: string, body: (close: () => void) => ReactNode, o: { broad?: boolean; onClose?: () => void } = {}) => {
  const id = next++, close = () => { if (!ups.some((u) => u.id === id)) return; ups = ups.filter((u) => u.id !== id); tell(); o.onClose?.() }
  ups = [...ups, { id, close, node: <Sheet key={id} title={title} close={close} broad={o.broad}>{body(close)}</Sheet> }]; tell()
  return close
}
/** The button of the phone closes what lies on top first. */
export const closeTop = () => { const u = ups.at(-1); u?.close(); return !!u }
export const Host = () => {
  const [, f] = useReducer((x: number) => x + 1, 0)
  useEffect(() => { ears.add(f); return () => { ears.delete(f) } }, [])
  return <>{ups.map((u) => u.node)}<div className="toasts" role="status">{words.map((w) => <div key={w.id} className={`toast${w.bad ? ' bad' : ''}`}><Icon n={w.bad ? 'alert' : 'check'} s={20} />{w.text}</div>)}</div></>
}
export const Sheet = ({ title, close, broad, children }: { title: string; close: () => void; broad?: boolean; children: ReactNode }) => {
  const box = useRef<HTMLDivElement>(null)
  useEffect(() => { const old = document.activeElement as HTMLElement | null; box.current?.focus(); const k = (e: KeyboardEvent) => { if (e.key === 'Escape' && ups.at(-1)?.close === close) { e.stopPropagation(); close() } }; addEventListener('keydown', k); return () => { removeEventListener('keydown', k); old?.focus?.() } }, [close])
  return <div className="veil" onPointerDown={(e) => { if (e.target === e.currentTarget) close() }}><div className={`sheet${broad ? ' broad' : ''}`} role="dialog" aria-modal="true" aria-label={title} tabIndex={-1} ref={box} style={{ outline: 0 }}><header><h2>{title}</h2><button className="ib" onClick={close} aria-label={t('বন্ধ করুন', 'Close')}><Icon n="close" /></button></header>{children}</div></div>
}
export const Body = ({ children, foot }: { children: ReactNode; foot?: ReactNode }) => <><div className="in-side">{children}</div>{foot && <footer>{foot}</footer>}</>
export const ask = (title: string, text: string, yes: string, bad = false): Promise<boolean> => new Promise((r) => { let said = false; openSheet(title, (close) => <Body foot={<div className="acts"><Btn kind="quiet" onClick={close}>{t('না, থাক', 'No')}</Btn><Btn kind={bad ? 'main' : 'dark'} onClick={() => { said = true; close() }}>{yes}</Btn></div>}><p>{text}</p></Body>, { onClose: () => r(said) }) })

// ------------------------------------------------------------------ doing something
export const problem = (e: unknown) => toast((e as Error).message, true)
/** Runs something that can fail and says so; true when it went well. */
export const attempt = async (work: () => Promise<unknown>, done?: string): Promise<boolean> => { try { await work(); if (done) toast(done); return true } catch (e) { problem(e); return false } }
export const uid = () => crypto.randomUUID()
type Ok = { approve?: { member: string; pin: string } }
/** Whoever may not allow it alone fetches somebody who may. `null`: nobody came. */
export const allow = (may: boolean, right: 'void' | number, why: string): Promise<Ok | null> => (may ? Promise.resolve({}) : new Promise((r) => {
  const people = (state.boot!.allow as Any[]).filter((p) => (right === 'void' ? p.void : p.discount >= right))
  let got: Ok | null = null
  openSheet(t('অনুমতির পিন', 'PIN to allow it'), (close) => <Allow people={people} why={why} done={(a) => { got = { approve: a }; close() }} />, { onClose: () => r(got) })
}))
const Allow = ({ people, why, done }: { people: Any[]; why: string; done: (a: { member: string; pin: string }) => void }) => {
  const [who, setWho] = useState(people[0]?.id as string | undefined)
  return <Body>{people.length ? <div className="stack"><p>{why}</p><div className="choice">{people.map((p) => <button key={p.id} className="chip" aria-pressed={p.id === who} onClick={() => setWho(p.id)}>{p.name}</button>)}</div><PinPad key={who} onDone={(pin) => done({ member: who!, pin })} /></div> : <p>{t('অনুমতি দেওয়ার মতো কারও পিন সেট করা নেই। মালিক "স্টাফ" থেকে নিজের পিন ঠিক করবেন।', 'Nobody who may allow this has a PIN. The owner sets one under Staff.')}</p>}</Body>
}
/** An act with everything around it: the wait, the words, and the PIN when the server asks for one. */
export const does = async (type: string, data: Any, done?: string): Promise<Any | null> => {
  try {
    const r = await act(type, data)
    if (r.conflict) toast(t('কাজটি আটকে আছে। "আটকে যাওয়া কাজ" দেখুন।', 'This one is stuck. See "Stuck work".'), true)
    else if (r.queued) toast(t('নেট নেই। ফোনে জমা থাকল, নেট এলে চলে যাবে।', 'No internet. Kept here and sent later.')); else if (done) toast(done)
    return r
  } catch (e) {
    const code = (e as Any).code
    if (code === 'APPROVE' || code === 'PIN') { if (code === 'PIN') problem(e); const a = await allow(false, 'void', t('কাজটির জন্য অনুমতি লাগবে।', 'Somebody has to allow this.')); return a ? does(type, { ...data, ...a }, done) : null }
    problem(e); return null
  }
}

// ------------------------------------------------------------------ small parts
type BtnP = { kind?: string; icon?: string; onClick?: () => unknown; children?: ReactNode; full?: boolean; tall?: boolean; off?: boolean; type?: 'submit' | 'button'; label?: string }
/** While its work runs a button cannot be pressed a second time. */
export const Btn = ({ kind = '', icon, onClick, children, full, tall, off, type = 'button', label }: BtnP) => {
  const [busy, setBusy] = useState(false), alive = useRef(true)
  useEffect(() => { alive.current = true; return () => { alive.current = false } }, [])
  return <button type={type} aria-label={label} className={`btn ${kind}${full ? ' full' : ''}${tall ? ' tall' : ''}`} disabled={off || busy} onClick={onClick && (() => { const r = onClick(); if (r instanceof Promise) { setBusy(true); void r.finally(() => { if (alive.current) setBusy(false) }) } })}>{icon && <Icon n={icon} s={22} />}{busy ? t('একটু অপেক্ষা…', 'One moment…') : children}</button>
}
export const Page = ({ title, children, right, home, narrow }: { title: string; children: ReactNode; right?: ReactNode; home?: boolean; narrow?: boolean }) => { const wide = useWide(); useEffect(() => { document.title = `${title} · ${state.boot?.shop.name ?? ''}` }, [title]); return <div className={`page${narrow ? ' narrow' : ''}`}><div className="bar">{!home && !wide && <button className="ib" onClick={back} aria-label={t('পেছনে', 'Back')}><Icon n="back" /></button>}<h1 className="cut">{title}</h1>{right}</div>{children}</div> }
export const Sec = ({ children, right }: { children: ReactNode; right?: ReactNode }) => <div className="sec"><h2>{children}</h2>{right}</div>
export const Empty = ({ icon = 'box', text, children }: { icon?: string; text: string; children?: ReactNode }) => <div className="empty"><Icon n={icon} s={56} /><p>{text}</p>{children}</div>
export const Load = () => <div className="load" role="status" aria-label={t('আসছে', 'Loading')}><i /><i /><i /></div>
export const Fail = ({ error, again }: { error: Error; again: () => void }) => <Empty icon={error instanceof Offline ? 'nowifi' : 'alert'} text={error.message}><Btn icon="sync" onClick={again}>{t('আবার চেষ্টা করুন', 'Try again')}</Btn></Empty>
/** Something only the server knows, with its waiting and its failure. */
export function useAsk<T = Any>(work: () => Promise<T>, deps: unknown[]) {
  const [s, set] = useState<{ data?: T; error?: Error }>({}), [n, again] = useReducer((x: number) => x + 1, 0)
  // eslint-disable-next-line react-hooks/exhaustive-deps
  useEffect(() => { let on = true; set((x) => ({ data: x.data })); work().then((data) => { if (on) set({ data }) }, (error) => { if (on) set((x) => ({ data: x.data, error })) }); return () => { on = false } }, [...deps, n])
  return { ...s, again, show: (f: (d: T) => ReactNode): ReactNode => (s.data !== undefined ? f(s.data) : s.error ? <Fail error={s.error} again={again} /> : <Load />) }
}
export const Tag = ({ kind = '', children }: { kind?: string; children: ReactNode }) => <span className={`tag ${kind}`}>{children}</span>
export const Lead = ({ a, b, total, kind = '', onClick }: { a: ReactNode; b: ReactNode; total?: boolean; kind?: string; onClick?: () => void }) => (onClick ? <button className={`lead${total ? ' total' : ''}`} onClick={onClick}><span>{a}</span><span className={kind}>{b}</span></button> : <div className={`lead${total ? ' total' : ''}`}><span>{a}</span><span className={kind}>{b}</span></div>)
export const Item = ({ to, onClick, title, sub, right, icon, pic }: { to?: string; onClick?: () => void; title: ReactNode; sub?: ReactNode; right?: ReactNode; icon?: string; pic?: ReactNode }) => { const x = <>{pic ?? (icon && <Icon n={icon} />)}<span className="grow"><b>{title}</b>{sub && <span className="small soft" style={{ display: 'block' }}>{sub}</span>}</span>{right}</>; return to ? <a className="item" href={`#/${to}`}>{x}<Icon n="next" s={18} /></a> : onClick ? <button className="item" onClick={onClick}>{x}</button> : <div className="item">{x}</div> }
export const List = ({ children }: { children: ReactNode }) => <div className="list">{children}</div>
export const Pick = ({ value, options, onPick, label }: { value: string; options: [string, string][]; onPick: (v: string) => void; label?: string }) => <div className="scroll-x" role="group" aria-label={label}>{options.map(([k, n]) => <button key={k} type="button" className="chip" aria-pressed={k === value} onClick={() => onPick(k)}>{n}</button>)}</div>
export const Find = ({ value, onText, hint }: { value: string; onText: (v: string) => void; hint: string }) => <div className="look"><Icon n="search" /><input className="in" type="search" value={value} placeholder={hint} aria-label={hint} onChange={(e) => onText(e.target.value)} /></div>
export const Switch = ({ on, set, children, hint }: { on: boolean; set: (v: boolean) => void; children: ReactNode; hint?: string }) => <button type="button" role="switch" aria-checked={on} className="switch" onClick={() => set(!on)}><span><span style={{ fontWeight: 500 }}>{children}</span>{hint && <span className="small soft" style={{ display: 'block' }}>{hint}</span>}</span><i /></button>
export const Stepper = ({ value, set, min = 0, step = 1, free }: { value: number; set: (n: number) => void; min?: number; step?: number; free?: boolean }) => <span className="step"><button type="button" aria-label={t('কমান', 'Less')} onClick={() => set(Math.max(min, Math.round((value - step) * 1000) / 1000))}><Icon n="minus" s={20} /></button>{free ? <NumIn value={value} set={(n) => set(n ?? min)} bare /> : <output>{digits(value)}</output>}<button type="button" aria-label={t('বাড়ান', 'More')} onClick={() => set(Math.round((value + step) * 1000) / 1000)}><Icon n="plus" s={20} /></button></span>

const Typed = ({ value, set, show, read: parse, bare, label, auto }: { value: number | null | undefined; set: (n: number | null) => void; show: (n: number) => string; read: (s: string) => number; bare?: boolean; label?: string; auto?: boolean }) => {
  const [text, setText] = useState(value === null || value === undefined ? '' : show(value)), last = useRef(value)
  useEffect(() => { if (value !== last.current) { last.current = value; setText(value === null || value === undefined ? '' : show(value)) } })
  return <input className={bare ? '' : 'in'} inputMode="decimal" autoComplete="off" aria-label={label} autoFocus={auto} value={text} onFocus={(e) => e.target.select()} onChange={(e) => { const s = e.target.value.replace(/[^0-9০-৯.,-]/g, ''); setText(s); const v = plain(s).trim() === '' ? null : parse(s); last.current = v; set(v) }} />
}
export const NumIn = (p: { value: number | null | undefined; set: (n: number | null) => void; bare?: boolean; label?: string }) => <Typed {...p} show={(n) => digits(n)} read={toNum} />
export const MoneyIn = (p: { value: number | null | undefined; set: (n: number | null) => void; label?: string; auto?: boolean }) => <div className="money"><Typed {...p} show={(n) => digits(n / 100)} read={toPaisa} /></div>
export const Field = ({ label, hint, wrong, half, children }: { label: string; hint?: ReactNode; wrong?: string; half?: boolean; children: ReactNode }) => <label className={`field${half ? ' half' : ''}`}><span>{label}</span>{children}{wrong ? <small className="wrong">{wrong}</small> : hint && <small>{hint}</small>}</label>

export const PinPad = ({ onDone, bad, tick }: { onDone: (pin: string) => void; bad?: string | null; tick?: number }) => {
  const [pin, setPin] = useState('')
  useEffect(() => { setPin('') }, [bad, tick])
  const press = (d: string) => setPin((p) => (p.length < 6 ? p + d : p))
  useEffect(() => { const k = (e: KeyboardEvent) => { const d = plain(e.key); if (/^\d$/.test(d)) press(d); else if (e.key === 'Backspace') setPin((p) => p.slice(0, -1)); else if (e.key === 'Enter') setPin((p) => { if (p.length >= 4) setTimeout(() => onDone(p)); return p }) }; addEventListener('keydown', k); return () => removeEventListener('keydown', k) })
  return <div className="stack"><div className="dots" aria-label={t(`${digits(pin.length)} সংখ্যা`, `${pin.length} digits`)}>{Array.from({ length: Math.max(4, pin.length) }, (_, i) => <i key={i} className={i < pin.length ? 'on' : ''} />)}</div>{bad && <p className="wrong centre" role="alert">{bad}</p>}
    <div className="pad">{['1', '2', '3', '4', '5', '6', '7', '8', '9'].map((d) => <button key={d} type="button" onClick={() => press(d)}>{digits(d)}</button>)}<button type="button" aria-label={t('মুছুন', 'Delete')} onClick={() => setPin((p) => p.slice(0, -1))}><Icon n="back" /></button><button type="button" onClick={() => press('0')}>{digits(0)}</button><button type="button" disabled={pin.length < 4} style={{ background: 'var(--good)', color: '#fff' }} aria-label={t('ঠিক আছে', 'OK')} onClick={() => onDone(pin)}><Icon n="check" /></button></div></div>
}

// ------------------------------------------------------------------ pictures
export const usePhoto = (uuid: string | null | undefined, open = false): string | null => {
  const [url, set] = useState<string | null>(null)
  useEffect(() => {
    if (!uuid) { set(null); return }
    if (fresh.has(uuid)) { set(fresh.get(uuid)!); return }
    if (open) { set(photoUrl(shop().id, uuid)); return }
    let on = true
    fetch(`${BASE}/api/files/${uuid}`, { headers: headers(), credentials: __APP__ ? 'omit' : 'same-origin' }).then((r) => (r.ok ? r.blob() : Promise.reject())).then((b) => { const u = URL.createObjectURL(b); fresh.set(uuid, u); if (on) set(u) }).catch(() => {})
    return () => { on = false }
  }, [uuid, open])
  return url
}
export const PhotoIn = ({ value, set, subject, of, label, stamp }: { value: string | null | undefined; set: (v: string | null) => void; subject: string; of: string; label?: string; stamp?: string }) => {
  const url = usePhoto(value, subject === 'item' || subject === 'pay'), id = useId()
  return <div className="row">{url && <img src={url} alt="" style={{ width: 76, height: 76, objectFit: 'cover', borderRadius: 6 }} />}<label htmlFor={id} className="btn quiet"><Icon n="camera" s={22} />{url ? t('অন্য ছবি', 'Another picture') : (label ?? t('ছবি দিন', 'Add a picture'))}</label><input id={id} className="hide" type="file" accept="image/*" onChange={async (e) => { const f = e.target.files?.[0]; e.target.value = ''; if (f) await attempt(async () => set(await keepPhoto(f, subject, of, stamp))) }} />{url && <button type="button" className="ib" aria-label={t('ছবি বাদ', 'Remove picture')} onClick={() => set(null)}><Icon n="trash" /></button>}</div>
}

// ------------------------------------------------------------------ forms, told by a list of fields
export type F = { k: string; l: string; t?: 'text' | 'area' | 'money' | 'num' | 'phone' | 'date' | 'time' | 'datetime' | 'select' | 'choice' | 'switch' | 'multi' | 'color' | 'pin'; o?: [string, string][]; need?: boolean; half?: boolean; hint?: string; when?: (v: Any) => boolean; render?: (v: Any, set: (x: Any) => void) => ReactNode }
export const Fields = ({ fields, v, set, wrong = {} }: { fields: F[]; v: Any; set: (x: Any) => void; wrong?: Record<string, string> }) => <>{fields.filter((f) => !f.when || f.when(v)).map((f) => {
  if (f.render) return <div key={f.k} className={f.half ? 'half' : ''}>{f.l && <div style={{ fontWeight: 500, fontSize: 'var(--t-small)', marginBottom: 4 }}>{f.l}</div>}{f.render(v, set)}{wrong[f.k] && <small className="wrong">{wrong[f.k]}</small>}</div>
  const one = (x: unknown) => set({ [f.k]: x }), x = v[f.k]
  if (f.t === 'switch') return <Switch key={f.k} on={!!x} set={one} hint={f.hint}>{f.l}</Switch>
  if (f.t === 'choice' || f.t === 'multi') return <fieldset key={f.k} className={`field${f.half ? ' half' : ''}`}><legend style={{ marginBottom: 4 }}>{f.l}</legend><div className="choice">{f.o!.map(([k, n]) => { const on = f.t === 'multi' ? ((x ?? []) as string[]).map(String).includes(k) : String(x ?? '') === k; return <button type="button" key={k} className="chip" aria-pressed={on} onClick={() => one(f.t === 'multi' ? (on ? (x as string[]).filter((y) => String(y) !== k) : [...(x ?? []), k]) : on && !f.need ? null : k)}>{n}</button> })}</div>{wrong[f.k] ? <small className="wrong">{wrong[f.k]}</small> : f.hint && <small className="soft">{f.hint}</small>}</fieldset>
  return <Field key={f.k} label={f.l} hint={f.hint} wrong={wrong[f.k]} half={f.half}>{f.t === 'money' ? <MoneyIn value={x} set={one} /> : f.t === 'num' ? <NumIn value={x} set={one} /> : f.t === 'area' ? <textarea className="in" value={x ?? ''} onChange={(e) => one(e.target.value)} /> : f.t === 'select' ? <select className="in" value={x ?? ''} onChange={(e) => one(e.target.value || null)}>{!f.need && <option value="">{t('বাছুন', 'Choose')}</option>}{f.need && !x && <option value="" disabled>{t('বাছুন', 'Choose')}</option>}{f.o!.map(([k, n]) => <option key={k} value={k}>{n}</option>)}</select>
    : <input className="in" type={{ date: 'date', time: 'time', datetime: 'datetime-local', phone: 'tel' }[f.t as string] ?? 'text'} inputMode={f.t === 'pin' ? 'numeric' : undefined} maxLength={f.t === 'pin' ? 6 : undefined} autoComplete="off" value={x ?? ''} onChange={(e) => one(f.t === 'pin' ? plain(e.target.value).replace(/\D/g, '') : e.target.value || null)} />}</Field>
})}</>
const lacks = (fields: F[], v: Any) => Object.fromEntries(fields.filter((f) => f.need && (!f.when || f.when(v)) && (v[f.k] === null || v[f.k] === undefined || v[f.k] === '' || (Array.isArray(v[f.k]) && !v[f.k].length))).map((f) => [f.k, t('এই ঘরটি পূরণ করুন', 'Please fill this in')]))
type Edit = { fields: F[]; start?: Any; save: (v: Any) => Promise<unknown>; yes?: string; remove?: () => Promise<unknown>; note?: (v: Any) => ReactNode; broad?: boolean }
/** A form in a sheet. It stays open until `save` gave something back. */
export const edit = (title: string, e: Edit) => openSheet(title, (close) => <EditForm e={e} close={close} />, { broad: e.broad })
const EditForm = ({ e, close }: { e: Edit; close: () => void }) => {
  const [v, setV] = useState<Any>(e.start ?? {}), [wrong, setWrong] = useState<Record<string, string>>({}), set = (x: Any) => setV((o) => ({ ...o, ...x }))
  const save = async () => { const w = lacks(e.fields, v); setWrong(w); if (Object.keys(w).length) return; const r = await e.save(v); if (r !== null && r !== false) close() }
  return <Body foot={<div className="acts">{e.remove && <Btn kind="quiet" icon="trash" onClick={async () => { if (await ask(t('মুছে ফেলবেন?', 'Remove it?'), t('তালিকা থেকে সরে যাবে। পুরোনো বিল ও রিপোর্ট ঠিক থাকবে।', 'It leaves the lists. Old bills and reports stay as they are.'), t('মুছুন', 'Remove'), true)) { const r = await e.remove!(); if (r !== null && r !== false) close() } }}>{t('মুছুন', 'Remove')}</Btn>}<Btn kind="main" onClick={save}>{e.yes ?? t('সেভ করুন', 'Save')}</Btn></div>}><form className="form" onSubmit={(x) => { x.preventDefault(); void save() }}><Fields fields={e.fields} v={v} set={set} wrong={wrong} />{e.note?.(v)}<button hidden /></form></Body>
}
/** The same for a record of the shop. */
export const editRecord = (title: string, kind: string, fields: F[], r?: Any | null, o: { start?: Any; more?: Any; clean?: (v: Any) => Any; top?: string[]; broad?: boolean; note?: (v: Any) => ReactNode; after?: (id: string, v: Any) => void } = {}) => {
  const id = r?.id ?? uid(), top = o.top ?? []
  const split = (v: Any) => { const x = o.clean ? o.clean(v) : v; return { uuid: id, kind, ...o.more, ...Object.fromEntries(top.filter((k) => k in x).map((k) => [k, x[k]])), data: Object.fromEntries(Object.entries(x).filter(([k]) => !top.includes(k)).map(([k, y]) => [k, y === '' ? null : y])) } }
  return edit(title, { fields, broad: o.broad, note: o.note, start: { ...o.start, ...(r ? { ...r.data, ...Object.fromEntries(top.map((k) => [k, r[k]])) } : {}) }, save: async (v) => { const x = await does('record.save', split(v), t('সেভ হয়েছে', 'Saved')); if (x) o.after?.(id, v); return x }, remove: r ? () => does('record.save', { uuid: id, kind, off: true, data: {} }, t('মুছে গেছে', 'Removed')) : undefined })
}

// ------------------------------------------------------------------ money in, from where
export const Pays = ({ value, set, accounts, total, name }: { value: Any[]; set: (p: Any[]) => void; accounts: [string, string][]; total?: number; name?: string }) => {
  const left = total === undefined ? 0 : total - value.reduce((s, p) => s + p.amount, 0)
  return <div className="stack">{name && <div className="bold small">{name}</div>}{value.map((p, i) => <div key={i} className="row"><select className="in" style={{ maxWidth: 170 }} aria-label={t('কোন খাত', 'Account')} value={p.account} onChange={(e) => set(value.map((x, n) => (n === i ? { ...x, account: e.target.value } : x)))}>{accounts.map(([k, n]) => <option key={k} value={k}>{n}</option>)}</select><div className="grow"><MoneyIn value={p.amount || null} label={t('টাকা', 'Amount')} set={(n) => set(value.map((x, k) => (k === i ? { ...x, amount: n ?? 0 } : x)))} /></div>{value.length > 1 && <button type="button" className="ib" aria-label={t('বাদ', 'Remove')} onClick={() => set(value.filter((_, n) => n !== i))}><Icon n="close" /></button>}</div>)}
    <div className="row between"><button type="button" className="btn bare" onClick={() => set([...value, { account: accounts.find(([k]) => !value.some((p) => p.account === k))?.[0] ?? accounts[0][0], amount: Math.max(0, left) }])}><Icon n="plus" s={20} />{t('আরেক মাধ্যমে', 'Another way')}</button>{total !== undefined && left !== 0 && <span className={left > 0 ? 'soft' : 'bad'}>{left > 0 ? t('বাকি থাকবে', 'Left') : t('বেশি', 'Too much')} {taka(Math.abs(left))}</span>}</div></div>
}
export const goodPays = (p: Any[]) => p.filter((x) => x.amount > 0)

// ------------------------------------------------------------------ from day to day
export type Span = { from: string; to: string }
export const useSpan = (start: 'day' | 'week' | 'month' = 'day'): [Span, ReactNode] => {
  const d = (n: number) => { const x = new Date(); x.setDate(x.getDate() - n); return `${x.getFullYear()}-${String(x.getMonth() + 1).padStart(2, '0')}-${String(x.getDate()).padStart(2, '0')}` }, m = today().slice(0, 8) + '01'
  const lastEnd = (() => { const x = new Date(`${m}T12:00`); x.setDate(0); return `${x.getFullYear()}-${String(x.getMonth() + 1).padStart(2, '0')}-${String(x.getDate()).padStart(2, '0')}` })()
  const all: [string, string, Span][] = [['day', t('আজ', 'Today'), { from: d(0), to: d(0) }], ['yesterday', t('গতকাল', 'Yesterday'), { from: d(1), to: d(1) }], ['week', t('৭ দিন', '7 days'), { from: d(6), to: d(0) }], ['month', t('এই মাস', 'This month'), { from: m, to: d(0) }], ['last', t('গত মাস', 'Last month'), { from: lastEnd.slice(0, 8) + '01', to: lastEnd }]]
  const [pick, setPick] = useState<string>(start), [own, setOwn] = useState<Span>({ from: d(6), to: d(0) }), span = all.find((a) => a[0] === pick)?.[2] ?? own
  return [span, <div className="stack" key="span"><Pick label={t('সময়', 'Time')} value={pick} options={[...all.map(([k, n]) => [k, n] as [string, string]), ['own', t('তারিখ বাছুন', 'Choose dates')]]} onPick={setPick} />{pick === 'own' && <div className="row"><input className="in" type="date" aria-label={t('থেকে', 'From')} value={own.from} max={own.to} onChange={(e) => e.target.value && setOwn({ ...own, from: e.target.value })} /><input className="in" type="date" aria-label={t('পর্যন্ত', 'To')} value={own.to} min={own.from} onChange={(e) => e.target.value && setOwn({ ...own, to: e.target.value })} /></div>}</div>]
}
