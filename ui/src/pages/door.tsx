import { useEffect, useState } from 'react'
import { BASE, call, keepKey } from '../lib/api'
import type { Any } from '../lib/db'
import { wear, type Brand } from '../lib/look'
import { role, shopType } from '../lib/names'
import { native } from '../lib/native'
import { act, state, sync, touch, useStore } from '../lib/store'
import { setLang, t, isEn } from '../lib/words'
import { Icon } from '../ui/icons'
import { attempt, Btn, Load, PinPad, problem, toast } from '../ui/parts'
import { ReadyMenu } from './menu'

const b64url = (b: ArrayBuffer | Uint8Array) => btoa(String.fromCharCode(...new Uint8Array(b as ArrayBuffer))).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '')
const random = (n: number) => crypto.getRandomValues(new Uint8Array(n))
const sha = async (x: string) => crypto.subtle.digest('SHA-256', new TextEncoder().encode(x))

// ------------------------------------------------------------------ signing in
/** The phone goes to its browser and comes back with a code that only works with the secret kept here. */
export const signIn = async () => { if (!__APP__) { location.href = `${BASE}/login`; return } const secret = b64url(random(48)); await native.secret('enter', secret); await native.open(`${BASE}/login?app=${b64url(await sha(secret))}`) }
export const comeBack = async (url: string) => {
  const q = new URL(url).searchParams, secret = await native.secret('enter')
  void import('@capacitor/browser').then(({ Browser }) => Browser.close()).catch(() => {})
  if (q.get('problem') || !q.get('code') || !secret) { toast(t('লগইন সম্পূর্ণ হয়নি। আবার চেষ্টা করুন।', 'Signing in was not finished. Try again.'), true); return }
  await native.secret('enter', null)
  await attempt(async () => { const a = await call('enter', { code: q.get('code'), secret }); await keepKey({ key: a.key }); await sync() })
}
const nameHere = () => { const u = navigator.userAgent; return __APP__ ? t('মালিকের ফোন', 'Phone of the owner') : /Windows/.test(u) ? 'Windows' : /Mac/.test(u) ? 'Mac' : /Android/.test(u) ? 'Android' : t('ব্রাউজার', 'Browser') }
/** Bills carry the letters of the device that wrote them, so the first thing after signing in is to become one. */
export const enrol = async () => { if (state.boot?.device || !state.boot?.running) return; const a = await call('session/device', { name: nameHere() }); if (a.key) await keepKey({ device: a.key }); await sync() }

export const Door = () => {
  useStore()
  const [d, setD] = useState<{ brand: Brand; device: Any | null } | null>(null), [who, setWho] = useState<Any | null>(null), [code, setCode] = useState<string | null>(null), [bad, setBad] = useState<string | null>(null), [n, setN] = useState(0), [off, setOff] = useState(false), load = () => call('door').then((x) => { setD(x as Any as typeof d); setOff(false); void wear({ body: x.brand.letters.body, heading: x.brand.letters.heading, size: 'normal' }, x.brand.colours) }, () => setOff(true))
  useEffect(() => { void load(); if (/problem=signin/.test(location.search)) { toast(t('লগইন সম্পূর্ণ হয়নি। আবার চেষ্টা করুন।', 'Signing in was not finished. Try again.'), true); history.replaceState(null, '', location.pathname) } }, [])
  const brand = d?.brand ?? window.__BRAND, open = async (pin: string) => { try { const a = await call('pin', { member: who!.id, pin }); if (a.key) await keepKey({ key: a.key }); await sync() } catch (e) { setBad((e as Error).message); setN((x) => x + 1) } }
  const join = () => attempt(async () => { const a = await call('join', { code }); if (a.key) await keepKey({ device: a.key }); setCode(null); setD((x) => ({ brand: x?.brand ?? window.__BRAND!, device: a.device })); void load() })
  return <main className="door"><div className="plate">{brand?.pictures.logo ? <img src={brand.pictures.logo} alt={brand.name} style={{ maxHeight: 64, maxWidth: 260, alignSelf: 'start', background: '#fff', padding: 8, borderRadius: 6 }} /> : <div className="head" style={{ fontSize: '1.25rem', display: 'flex', gap: 10, alignItems: 'center' }}><Icon n="orders" s={32} />{brand ? (isEn() ? brand.name_en : brand.name) : t('রেস্টুরেন্ট ও ফাস্টফুড', 'Restaurant & Fast Food')}</div>}<h1>{d?.device ? d.device.shop : t('অর্ডার, রান্নাঘর, বাজার আর লাভের হিসাব এক জায়গায়', 'Orders, kitchen, shopping and profit in one place')}</h1></div>
    <div className="ways">{off && !d ? <><p>{t('ইন্টারনেট নেই। প্রথমবার ঢুকতে নেট লাগবে।', 'No internet. The first time needs it.')}</p><Btn icon="sync" onClick={load}>{t('আবার চেষ্টা করুন', 'Try again')}</Btn></> : !d ? <Load /> : who ? <><div className="row between"><h2>{who.name}</h2><Btn kind="bare" icon="back" onClick={() => { setWho(null); setBad(null) }}>{t('অন্য কেউ', 'Somebody else')}</Btn></div><PinPad onDone={open} bad={bad} tick={n} /></>
      : code !== null ? <><h2>{t('মালিকের দেওয়া কোড লিখুন', 'The code from the owner')}</h2><input className="in" autoFocus autoCapitalize="characters" autoComplete="off" aria-label={t('কোড', 'Code')} style={{ fontSize: '1.75rem', letterSpacing: '.15em', textAlign: 'center' }} maxLength={8} value={code} onChange={(e) => setCode(e.target.value.toUpperCase().replace(/[^A-Z0-9]/g, ''))} /><Btn kind="main" tall off={code.length !== 8} onClick={join}>{t('এই ডিভাইস যুক্ত করুন', 'Let this device in')}</Btn><Btn kind="bare" onClick={() => setCode(null)}>{t('ফিরে যান', 'Back')}</Btn></>
      : <>{d.device && <><h2>{t('কে কাজ করবেন?', 'Who is working?')}</h2><div className="stack">{(d.device.people as Any[]).map((p) => <button key={p.id} className="btn quiet tall" style={{ justifyContent: 'space-between' }} onClick={() => setWho(p)}><span>{p.name}</span><span className="soft" style={{ fontWeight: 400, fontSize: '1rem' }}>{role(p.role)}</span></button>)}</div><hr /></>}<Btn kind={d.device ? 'quiet' : 'main'} tall onClick={() => signIn().catch(problem)}>{t('মালিক হিসেবে লগইন', 'Sign in as the owner')}</Btn>{!d.device && <p className="soft small centre">{t('Google, Facebook বা ইমেইল দিয়ে। নতুন হলে সেখানেই অ্যাকাউন্ট খুলে ফ্রি ট্রায়াল নিন।', 'With Google, Facebook or e-mail. New? Open an account there and start the free trial.')}</p>}<Btn kind={d.device ? 'bare' : undefined} icon="key" onClick={() => setCode('')}>{t('কোড দিয়ে ঢুকুন (স্টাফ)', 'Enter with a code (staff)')}</Btn><button className="btn bare" onClick={() => { setLang(isEn() ? 'bn' : 'en'); touch() }}>{isEn() ? 'বাংলা' : 'English'}</button></>}</div></main>
}

// ------------------------------------------------------------------ the lock of the app
type Lock = { salt: string; hash: string; finger?: boolean }
const lock = (): Lock | null => JSON.parse(localStorage.getItem('lock') ?? 'null')
const slow = async (pin: string, salt: string) => { const k = await crypto.subtle.importKey('raw', new TextEncoder().encode(pin), 'PBKDF2', false, ['deriveBits']); return b64url(await crypto.subtle.deriveBits({ name: 'PBKDF2', hash: 'SHA-256', salt: new TextEncoder().encode(salt), iterations: 210000 }, k, 256)) }
export const hasLock = () => !!lock()
export const usesFinger = () => !!lock()?.finger
export const useFinger = (on: boolean) => { const l = lock(); if (l) localStorage.setItem('lock', JSON.stringify({ ...l, finger: on })) }
export const setLock = async (pin: string | null) => { if (!pin) { localStorage.removeItem('lock'); return } const salt = b64url(random(16)); localStorage.setItem('lock', JSON.stringify({ salt, hash: await slow(pin, salt), finger: lock()?.finger ?? false })) }
export const lockNow = () => { state.locked = true; touch() }
let hiddenAt = 0
document.addEventListener('visibilitychange', () => { if (document.hidden) hiddenAt = Date.now(); else if (hasLock() && hiddenAt && Date.now() - hiddenAt > 120000) lockNow() })
export const Locked = () => {
  const [bad, setBad] = useState<string | null>(null), [n, setN] = useState(0), [until, setUntil] = useState(Number(localStorage.getItem('lock-wait') ?? 0)), free = () => { localStorage.removeItem('lock-miss'); localStorage.removeItem('lock-wait'); state.locked = false; touch() }, finger = async () => { if (usesFinger() && (await native.finger(t('অ্যাপ খুলুন', 'Open the app')))) free() }
  useEffect(() => { void finger() }, [])
  const open = async (pin: string) => { const l = lock(); if (!l) return free(); if (Date.now() < until) { setBad(t('একটু পরে আবার চেষ্টা করুন।', 'Try again in a moment.')); setN((x) => x + 1); return } if ((await slow(pin, l.salt)) === l.hash) return free(); const miss = Number(localStorage.getItem('lock-miss') ?? 0) + 1; localStorage.setItem('lock-miss', String(miss)); if (miss >= 5) { const w = Date.now() + 60000 * (miss - 4); localStorage.setItem('lock-wait', String(w)); setUntil(w) } setBad(t('পিন ঠিক নেই।', 'The PIN is not right.')); setN((x) => x + 1) }
  return <main className="door"><div className="plate"><Icon n="lock" s={48} /><h1>{state.boot?.shop.name}</h1></div><div className="ways"><PinPad onDone={open} bad={bad} tick={n} />{usesFinger() && <Btn icon="finger" onClick={finger}>{t('ফিঙ্গারপ্রিন্ট', 'Fingerprint')}</Btn>}</div></main>
}

// ------------------------------------------------------------------ the first day
/** Kind of shop, a ready menu, a PIN: three steps, and the first bill can be made. */
export const Setup = () => {
  useStore()
  const s = state.boot!.shop, [step, setStep] = useState(0), [type, setType] = useState<string>(s.settings.type), [v, set] = useState<Any>({ name: s.name, phone: s.phone, address: s.address }), finish = () => attempt(() => act('shop.save', { settings: { ready: true } }))
  return <main style={{ maxWidth: step === 1 ? 1100 : 620, margin: '0 auto', padding: '32px 16px 80px' }}><p className="soft">{t(`ধাপ ${['১', '২'][step]} / ২`, `Step ${step + 1} of 2`)}</p>{step === 0 ? <div className="stack wide"><h1>{t('আপনার দোকান কেমন?', 'What kind of shop is it?')}</h1><div className="choice">{['restaurant', 'fastfood', 'cafe', 'biryani', 'hotel', 'cart', 'cloud'].map((k) => <button key={k} className="chip" style={{ minHeight: 60, fontSize: '1.125rem' }} aria-pressed={type === k} onClick={() => setType(k)}>{shopType(k)}</button>)}</div><div className="form"><label className="field"><span>{t('দোকানের নাম', 'Name of the shop')}</span><input className="in" value={v.name ?? ''} onChange={(e) => set({ ...v, name: e.target.value })} /></label><label className="field half"><span>{t('ফোন (বিলে থাকবে)', 'Phone (on bills)')}</span><input className="in" type="tel" value={v.phone ?? ''} onChange={(e) => set({ ...v, phone: e.target.value })} /></label><label className="field"><span>{t('ঠিকানা', 'Address')}</span><input className="in" value={v.address ?? ''} onChange={(e) => set({ ...v, address: e.target.value })} /></label></div><Btn kind="main" tall off={!v.name} onClick={() => attempt(async () => { await act('shop.save', { ...v, settings: { type } }); setStep(1) })}>{t('পরের ধাপ', 'Next')}</Btn></div>
    : <div className="stack wide"><div><h1>{t('রেডি মেনু', 'A ready menu')}</h1><p className="soft">{t('যেগুলো বিক্রি করেন না সেগুলো বাদ দিন, নিজের দাম বসান। রেসিপিও সাথে আসবে।', 'Take out what you do not sell and set your prices. Recipes come along.')}</p></div><ReadyMenu type={type} pick={setType} done={() => void finish()} /><Btn kind="bare" onClick={() => void finish()}>{t('আমি নিজে মেনু লিখব', 'I will write my own menu')}</Btn></div>}</main>
}
