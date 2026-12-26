import './tokens.css'
import './app.css'
import { Component, useEffect, useRef, type ReactNode } from 'react'
import { createRoot } from 'react-dom/client'
import { BASE } from './lib/api'
import { native } from './lib/native'
import { askedOrders } from './lib/sale'
import { stuck } from './lib/slips'
import { can, choose, branchNow, here, is, leave, me, records, rows, shop, start, state, useStore, waiting } from './lib/store'
import { ago, digits, t } from './lib/words'
import { role } from './lib/names'
import { Icon } from './ui/icons'
import { ask, attempt, Btn, closeTop, go, Host, Item, List, Load, Page, problem, Sec, useRoute, useWide } from './ui/parts'
import { comeBack, Door, enrol, hasLock, Locked, lockNow, Setup } from './pages/door'
import { BillPage, MenuPage, Track, Tv } from './pages/guest'
import { Home, homeOf } from './pages/home'
import { Costs, Recipe } from './pages/costs'
import { Events } from './pages/events'
import { Cooking, Kds } from './pages/kitchen'
import { DishForm, Menu } from './pages/menu'
import { Money } from './pages/money'
import { Branches, Checks, Messages, Papers } from './pages/office'
import { Online } from './pages/online'
import { Order, Orders } from './pages/orders'
import { People, Person } from './pages/people'
import { Platforms } from './pages/platforms'
import { Reports } from './pages/reports'
import { Sell } from './pages/sell'
import { Settings } from './pages/settings'
import { Staff } from './pages/staff'
import { Bazar, Stock } from './pages/stock'
import { Tables } from './pages/tables'

const PAGES: Record<string, (tab?: string) => ReactNode> = { home: () => <Home />, sell: () => <Sell />, orders: (x) => <Orders tab={x} />, order: (x) => <Order id={x ?? ''} />, tables: (x) => <Tables tab={x} />, kitchen: () => <Kds />, cooking: (x) => <Cooking tab={x} />, menu: (x) => <Menu tab={x} />, dish: (x) => <DishForm key={x} id={x ?? 'new'} />, recipe: (x) => <Recipe key={x} id={x ?? ''} />, costs: (x) => <Costs tab={x} />, stock: (x) => <Stock tab={x} />, bazar: (x) => <Bazar tab={x} />, people: (x) => <People tab={x} />, person: (x) => <Person id={x ?? ''} />, platforms: (x) => <Platforms tab={x} />, online: (x) => <Online tab={x} />, events: (x) => <Events tab={x} />, staff: (x) => <Staff tab={x} />, money: (x) => <Money tab={x} />, reports: (x) => <Reports tab={x} />, branches: (x) => <Branches tab={x} />, papers: () => <Papers />, checks: () => <Checks />, messages: () => <Messages />, settings: (x) => <Settings tab={x} />, more: () => <More /> }
type Way = [string, string, string, boolean, number?]
/** Everything a person may open, in the order of the working day. */
const ways = (): [string, Way[]][] => { const front = is('owner', 'manager', 'cashier', 'waiter'), lead = is('owner', 'manager'); return ([
  [t('কাজ', 'Work'), [['home', 'home', t('হোম', 'Home'), true], ['sell', 'receipt', t('বিক্রি', 'Sell'), front], ['tables', 'table', t('টেবিল', 'Tables'), front], ['orders', 'orders', t('অর্ডার ও বিল', 'Orders and bills'), front, askedOrders().length], ['kitchen', 'flame', t('রান্নাঘর', 'Kitchen'), front || is('cook')], ['cooking', 'scale', t('হাঁড়ি ও পরিকল্পনা', 'Pots and plans'), lead || is('cook')]]],
  [t('খাবার ও বাজার', 'Food'), [['menu', 'book', t('মেনু', 'Menu'), front || is('cook')], ['costs', 'chart', t('রেসিপি ও খরচ', 'Recipes and costs'), can('cost')], ['bazar', 'basket', t('বাজার', 'Shopping'), can('stock')], ['stock', 'box', t('স্টক', 'Stock'), can('stock') || is('cook')]]],
  [t('কাস্টমার', 'Guests'), [['people', 'people', t('কাস্টমার ও বাকি', 'Guests and dues'), front], ['events', 'calendar', t('পার্টি, ইফতার, মাসিক', 'Parties and plans'), is('owner', 'manager', 'cashier')], ['platforms', 'bike', t('প্ল্যাটফর্ম', 'Platforms'), can('platforms')], ['online', 'globe', t('নিজের অনলাইন অর্ডার', 'Own online orders'), lead && can('menu')], ['messages', 'send', t('আজকের মেসেজ', 'Messages'), front]]],
  [t('হিসাব', 'Accounts'), [['money', 'money', t('শিফট ও টাকা', 'Shift and money'), can('bill') || can('money')], ['reports', 'chart', t('রিপোর্ট', 'Reports'), can('reports')], ['staff', 'staff', lead ? t('স্টাফ', 'Staff') : t('আমার হাজিরা ও বেতন', 'My hours and pay'), true], ['branches', 'branch', t('শাখা', 'Branches'), is('owner') || (can('stock') && rows('branches').length > 1)], ['papers', 'shield', t('কাগজপত্র', 'Papers'), lead], ['checks', 'thermo', t('ফ্রিজ ও পরিষ্কার', 'Fridges, cleaning'), lead || is('cook')], ['settings', 'gear', t('সেটিংস', 'Settings'), true]]],
] as [string, Way[]][]).map(([n, l]): [string, Way[]] => [n, l.filter((w) => w[3])]).filter(([, l]) => l.length) }

const switchUser = async () => { if (waiting() && !state.online) { problem(new Error(t('নেট এলে সব পাঠানো শেষ হলে স্টাফ বদলানো যাবে।', 'Change the person when everything was sent.'))); return } if (is('owner') && !state.boot!.me.by_pin && !state.boot!.device) { if (!(await ask(t('বের হবেন?', 'Leave?'), t('আবার ঢুকতে লগইন করতে হবে।', 'You have to sign in again.'), t('বের হোন', 'Leave')))) return } await attempt(async () => { const own = !state.boot!.me.by_pin, next = await leave(); location.hash = ''; if (next && own && !__APP__ && !hasDevice) location.href = next }) }
let hasDevice = false
const tv = () => `${BASE}/tv/${shop().tv}${rows('branches').length > 1 ? `?branch=${branchNow()}` : ''}`

const More = () => { useStore(); const wide = useWide(); return <Page title={t('আরও', 'More')} home narrow><div className="stack">{!wide && ways().map(([n, l]) => { const rest = l.filter((w) => w[0] !== 'home'); return rest.length ? <div key={n}><Sec>{n}</Sec><List>{rest.map(([k, icon, name, , c]) => <Item key={k} icon={icon} title={name} to={k} right={c ? <span className="tag wait">{digits(c)}</span> : undefined} />)}</List></div> : null })}{is('owner', 'manager', 'cashier') && <><Sec>{t('আলাদা স্ক্রিন', 'Other screens')}</Sec><List><Item icon="tv" title={t('টোকেন ডিসপ্লে (টিভিতে)', 'Token display (TV)')} sub={t('এই লিংকটি টিভির ব্রাউজারে খুলুন', 'Open this link in the browser of the TV')} onClick={() => native.open(tv())} /></List></>}<Who /></div></Page> }
const Who = () => <div className="paper stack"><div className="row between"><span><b>{me().name}</b><span className="small soft" style={{ display: 'block' }}>{role(me().role)}</span></span><Btn icon="people" onClick={switchUser}>{state.boot!.device ? t('স্টাফ বদল', 'Change person') : t('বের হোন', 'Leave')}</Btn></div>{hasLock() && <Btn kind="quiet" icon="lock" onClick={lockNow}>{t('লক করুন', 'Lock')}</Btn>}</div>

/** What everybody has to know at this moment, above the page. */
const Notices = () => { const b = state.boot!, p = b.package, out: ReactNode[] = []
  if (!state.online) out.push(<div key="o" className="notice" role="status"><Icon n="nowifi" s={20} />{t('নেট নেই, কাজ চলবে।', 'No internet, work goes on.')} {waiting() > 0 && t(`${digits(waiting())}টি পাঠানো বাকি`, `${waiting()} waiting`)}</div>)
  if (stuck.length) out.push(<button key="p" className="notice" onClick={() => go('settings/print')}><Icon n="printer" s={20} />{t(`${digits(stuck.length)}টি কাগজ প্রিন্ট হয়নি`, `${stuck.length} papers did not print`)}<u>{t('আবার প্রিন্ট', 'Print again')}</u></button>)
  const c = rows('conflicts').filter((x) => here(x) && x.state === 'open').length
  if (c) out.push(<button key="c" className="notice wait" onClick={() => go('settings/sync')}><Icon n="alert" s={20} />{t(`${digits(c)}টি কাজ সিঙ্কে আটকে আছে`, `${c} things could not be synced`)}<u>{t('দেখুন', 'See')}</u></button>)
  if (b.suspended) out.push(<div key="s" className="notice"><Icon n="alert" s={20} />{t('অ্যাকাউন্ট সাময়িক বন্ধ আছে। সাহায্য নিন।', 'The account is on hold. Please ask for help.')}</div>)
  else if (!b.running) out.push(<button key="e" className="notice" disabled={!is('owner')} onClick={() => native.open(p.url)}><Icon n="clock" s={20} />{p.finishing ? t('মেয়াদ শেষ। খোলা শিফট শেষ করতে পারবেন।', 'The package ended. You can finish the open shift.') : t('মেয়াদ শেষ। পুরোনো হিসাব দেখা ও নামানো যাবে, নতুন অর্ডার বন্ধ।', 'The package ended. Old accounts can be seen and downloaded; new orders are off.')}{is('owner') && <u>{t('মেয়াদ বাড়ান', 'Renew')}</u>}</button>)
  else if (p.warn && is('owner')) out.push(<button key="w" className="notice wait" onClick={() => native.open(p.url)}><Icon n="clock" s={20} />{p.trial ? t(`ফ্রি ট্রায়াল আর ${digits(Math.max(0, p.left))} দিন`, `${Math.max(0, p.left)} days of trial left`) : t(`প্যাকেজের মেয়াদ আর ${digits(Math.max(0, p.left))} দিন`, `${Math.max(0, p.left)} days left`)}<u>{t('প্যাকেজ নিন', 'Choose a package')}</u></button>)
  if (b.delete_at && is('owner')) out.push(<button key="d" className="notice" onClick={() => go('settings/delete')}><Icon n="trash" s={20} />{t('অ্যাকাউন্ট মুছে যাবে', 'The account will be deleted')}<u>{t('রাখুন', 'Keep it')}</u></button>)
  return <>{out}</> }

const same = (k: string, at: string) => k === at || ({ order: 'orders', person: 'people', dish: 'menu', recipe: 'costs' } as Record<string, string>)[at] === k
const Side = ({ at }: { at: string }) => { const slim = localStorage.getItem('slim') === '1'; return <aside className="side"><div className="shop">{shop().logo ? <img src={shop().logo} alt="" /> : <Icon n="orders" s={34} />}<b>{shop().name}</b></div>{is('owner') && rows('branches').filter((b) => b.is_active).length > 1 && !slim && <div style={{ padding: '0 16px 12px' }}><select className="in" aria-label={t('শাখা', 'Branch')} value={branchNow()} onChange={(e) => void choose(e.target.value)}>{rows('branches').filter((b) => b.is_active).map((b) => <option key={b.id} value={b.id}>{b.name}</option>)}</select></div>}
  <nav aria-label={t('মেনু', 'Menu')}>{ways().map(([n, l]) => <div key={n}><p>{n}</p>{l.map(([k, icon, name, , c]) => <a key={k} href={`#/${k}`} title={slim ? name : undefined} aria-label={name} aria-current={same(k, at) ? 'page' : undefined}><Icon n={icon} s={22} /><span>{name}</span>{c ? <i className="n" style={{ fontStyle: 'normal' }}>{digits(c)}</i> : null}</a>)}</div>)}</nav>
  <button className="fold" aria-label={slim ? t('মেনু বড় করুন', 'Open the menu') : t('মেনু ছোট করুন', 'Make the menu small')} title={slim ? t('মেনু বড় করুন', 'Open the menu') : t('মেনু ছোট করুন', 'Make the menu small')} onClick={() => { localStorage.setItem('slim', slim ? '0' : '1'); dispatchEvent(new Event('hashchange')) }}><Icon n={slim ? 'next' : 'back'} s={18} /></button>
  <button className="who" onClick={() => go('more')}><Icon n="staff" s={24} /><span><b>{me().name}</b><span className="small" style={{ display: 'block' }}>{state.online ? t(`সিঙ্ক ${ago(state.syncedAt)}`, `Synced ${ago(state.syncedAt)}`) : t('নেট নেই', 'Offline')}</span></span></button></aside> }
const Foot = ({ at }: { at: string }) => { const front = is('owner', 'manager'), asked = askedOrders().length, l: [string, string, string, number?][] = front ? [['home', 'home', t('হোম', 'Home')], ['orders', 'orders', t('অর্ডার', 'Orders'), asked], ['sell', 'plus', t('নতুন অর্ডার', 'New order')], ['bazar', 'basket', t('বাজার', 'Shopping')], ['more', 'more', t('আরও', 'More')]] : ({ cashier: [['tables', 'table', t('টেবিল', 'Tables')], ['orders', 'orders', t('অর্ডার', 'Orders'), asked], ['sell', 'plus', t('বিক্রি', 'Sell')], ['money', 'money', t('শিফট', 'Shift')], ['more', 'more', t('আরও', 'More')]], waiter: [['tables', 'table', t('টেবিল', 'Tables')], ['orders', 'orders', t('অর্ডার', 'Orders'), asked], ['sell', 'plus', t('নতুন অর্ডার', 'New order')], ['kitchen', 'flame', t('রান্নাঘর', 'Kitchen')], ['more', 'more', t('আরও', 'More')]], cook: [['kitchen', 'flame', t('রান্না', 'Cooking')], ['cooking', 'scale', t('হাঁড়ি', 'Pots')], ['stock', 'box', t('স্টক', 'Stock')], ['more', 'more', t('আরও', 'More')]], buyer: [['bazar', 'basket', t('বাজার', 'Shopping')], ['stock', 'box', t('স্টক', 'Stock')], ['more', 'more', t('আরও', 'More')]], rider: [['home', 'bike', t('ডেলিভারি', 'Deliveries')], ['more', 'more', t('আরও', 'More')]] } as Record<string, [string, string, string, number?][]>)[me().role]
  return <nav className="foot" aria-label={t('মেনু', 'Menu')}>{l.map(([k, icon, n, c]) => <a key={k} href={`#/${k}`} className={k === 'sell' ? 'new' : ''} aria-current={same(k, at) ? 'page' : undefined}>{k === 'sell' ? <i><Icon n="plus" s={30} /></i> : <Icon n={icon} />}{n}{c ? <span className="count">{digits(c)}</span> : null}</a>)}</nav> }

const Shell = () => {
  useStore()
  const { path } = useRoute(), wide = useWide(), first = homeOf(me().role), at = PAGES[path[0]] ? path[0] : first, before = useRef(false)
  useEffect(() => { if (!before.current) { before.current = true; if (!PAGES[path[0]] || (path[0] === 'home' && first !== 'home')) go(first, true); void enrol().catch(problem) } }, [])
  useEffect(() => { hasDevice = !!state.boot?.device })
  // The bell for orders from a table or the order page rings wherever the person is.
  const asked = askedOrders().length + records('call').filter((c) => here(c) && !c.data.done).length, was = useRef(asked)
  useEffect(() => { if (asked > was.current && is('owner', 'manager', 'cashier', 'waiter')) navigator.vibrate?.([200, 100, 200]); was.current = asked }, [asked])
  if (is('owner') && !state.boot!.shop.settings.ready && state.boot!.running) return <Setup />
  const page = <Safe key={at}>{PAGES[at]?.(path[1]) ?? <Home />}</Safe>
  if (at === 'kitchen') return page
  if (!wide) return <><Notices />{page}{!['sell', 'order', 'dish'].includes(at) && <Foot at={at} />}</>
  return <div className={`shell${localStorage.getItem('slim') === '1' ? ' slim' : ''}`}><Side at={at} /><div className="work"><Notices />{page}</div></div>
}
/** A page that breaks does not take the others with it. */
class Safe extends Component<{ children: ReactNode }, { bad: boolean }> { state = { bad: false }; static getDerivedStateFromError() { return { bad: true } } componentDidCatch(e: unknown) { console.error(e) } render() { return this.state.bad ? <div className="empty"><Icon n="alert" s={56} /><p>{t('এই পাতাটি দেখানো গেল না। আপনার ডেটা ঠিক আছে।', 'This page could not be shown. Your data is safe.')}</p><Btn onClick={() => location.reload()}>{t('আবার খুলুন', 'Open again')}</Btn></div> : this.props.children } }
const App = () => { useStore(); if (state.stage === 'loading') return <Load />; if (state.stage === 'out' || !state.boot) return <Door />; if (state.locked) return <Locked />; if (!state.boot.running && !state.boot.web && !state.boot.app && !state.boot.package.name) return <Shell />; return <Shell /> }

const guest = (): ReactNode => { if (__APP__) return null; const p = decodeURIComponent(location.pathname).slice(new URL(BASE).pathname.replace(/\/$/, '').length).split('/').filter(Boolean); return p.length < 2 ? null : p[0] === 'o' ? <MenuPage slug={p[1]} /> : p[0] === 't' ? <MenuPage token={p[1]} /> : p[0] === 'track' ? <Track token={p[1]} /> : p[0] === 'b' ? <BillPage token={p[1]} /> : p[0] === 'f' ? <BillPage token={p[1]} ask /> : p[0] === 'tv' ? <Tv token={p[1]} /> : null }
const root = createRoot(document.getElementById('root')!), outside = guest()
if (outside) root.render(<><Safe>{outside}</Safe><Host /></>)
else {
  state.locked = hasLock()
  root.render(<><App /><Host /></>)
  void start().catch(problem)
  if (!__APP__ && 'serviceWorker' in navigator && import.meta.env.PROD) void navigator.serviceWorker.register(`${BASE}/sw.js`).catch(() => {})
}
if (__APP__) void (async () => {
  const [{ App: Phone }, { SplashScreen }] = await Promise.all([import('@capacitor/app'), import('@capacitor/splash-screen')])
  void Phone.addListener('appUrlOpen', ({ url }) => void comeBack(url))
  void Phone.addListener('backButton', () => { if (closeTop()) return; const at = location.hash.replace(/^#\//, '').split('/')[0]; if (state.stage !== 'in' || at === '' || at === homeOf(state.boot?.me.role ?? '')) void Phone.minimizeApp(); else history.back() })
  const cold = await Phone.getLaunchUrl(); if (cold?.url.includes('://in?') && sessionStorage.getItem('cold') !== cold.url) { sessionStorage.setItem('cold', cold.url); void comeBack(cold.url) }
  setTimeout(() => void SplashScreen.hide(), 250)
})()
