// App screens drawn in code (sample data only). MOBILE and DESKTOP follow the order of STEPS in content.ts.
import type { ReactNode } from 'react'
import { CalendarDays, Camera, Check, ChevronDown, FolderOpen, Home, Mail, Megaphone, MessageCircle, MessageSquare, Sheet, Users, Wallet, Fingerprint, Zap, type LucideIcon } from 'lucide-react'
import { APPS, FLOW } from './content'
import Zo, { Logo } from './Zo'

export const APP_ICONS: LucideIcon[] = [MessageCircle, Camera, Zap, Sheet, CalendarDays, Mail, Megaphone, FolderOpen]
export type View = 'mobile' | 'desktop'
export interface Scene { part: 'tour' | 'flow' | 'apps'; i: number }

type Tone = 'mint' | 'blue' | 'peach' | 'red' | 'amber' | 'lav' | 'grey' | 'green'
const Chip = ({ children, tone = 'mint' }: { children: ReactNode; tone?: Tone }) => <span className={`tz-chip tz-t-${tone}`}>{children}</span>
const Tile = ({ n, label, tone }: { n: string; label: string; tone: Tone }) => <div className={`tz-tile tz-t-${tone}`}><b>{n}</b>{label}</div>
const Bar = ({ p, dark, color }: { p: number; dark?: boolean; color?: string }) => <div className={`tz-bar${dark ? ' tz-bar-dark' : ''}`}><i style={{ width: `${p}%`, background: color }} /></div>
const Row = ({ i, name, note, tag, tone, color }: { i: string; name: string; note: string; tag?: string; tone?: Tone; color: string }) => (
  <div className="tz-row"><span className="tz-av" style={{ background: color }}>{i}</span><span className="tz-row-t"><b>{name}</b><small>{note}</small></span>{tag && <Chip tone={tone}>{tag}</Chip>}</div>)
const Line = ({ a, b, strong }: { a: string; b: string; strong?: boolean }) => <div className={`tz-line${strong ? ' tz-strong' : ''}`}><span>{a}</span><b>{b}</b></div>
const Msg = ({ children, me }: { children: ReactNode; me?: boolean }) => <span className={`tz-msg${me ? ' tz-me' : ''}`}>{children}</span>
const Head = ({ t, r }: { t: string; r?: string }) => <div className="tz-sh"><b>{t}</b>{r && <span>{r}</span>}</div>
const Table = ({ cols, rows }: { cols: string[]; rows: ReactNode[][] }) => {
  const g = { gridTemplateColumns: `minmax(0,1.5fr) repeat(${cols.length - 1}, minmax(0,1fr))` }
  return <div className="tz-table"><div className="tz-th" style={g}>{cols.map((c) => <span key={c}>{c}</span>)}</div>{rows.map((r, k) => <div className="tz-tr" style={g} key={k}>{r.map((c, j) => <span key={j}>{c}</span>)}</div>)}</div>
}

const INBOX: [string, string, string, string, string][] = [
  ['A', 'Anita', 'WhatsApp', 'is the batch open?', '#8fdcc0'], ['R', 'riya_designs', 'Instagram', 'price pls', '#ffa9c0'], ['S', 'Sam', 'Messenger', 'send fee details', '#9ccbff'], ['F', 'Fathima', 'Website chat', 'do you have EMI?', '#ffe08a'],
]
const SUNDAYS = [6, 13, 20, 27]
const day = (d: number) => (d === 9 ? 'late' : d === 18 ? 'leave' : d === 24 ? 'today' : SUNDAYS.includes(d) || d > 24 ? 'off' : 'in')

const MOBILE: ReactNode[] = [
  <>
    <div className="tz-hero-card">
      <div className="tz-who"><span className="tz-av">A</span><span>Good morning<b>Anu</b></span><em>Sales</em></div>
      <div className="tz-target"><small>Sales target this month</small><b>₹1,84,000 <i>of ₹2,50,000</i></b><Bar p={74} dark /></div>
    </div>
    <div className="tz-clock">Not clocked in yet<span>Clock in</span></div>
    <div className="tz-g2"><Tile n="6" label="Assigned today" tone="blue" /><Tile n="3" label="Hot leads" tone="peach" /><Tile n="2" label="Missed follow-ups" tone="red" /><Tile n="9" label="New leads" tone="lav" /></div>
    <h6>Next follow-up</h6><Row i="A" name="Anita" note="Share the weekend batch fees" tag="5:00 pm" color="#8fdcc0" />
  </>,
  <>
    <Head t="Attendance" r="December" />
    <div className="tz-selfie"><span><Zo team="sales" /></span><p><b>Clocked in 9:04</b>Selfie taken, inside office radius</p></div>
    <div className="tz-cal"><i />{Array.from({ length: 31 }, (_, k) => <span key={k} className={`tz-d-${day(k + 1)}`}>{k + 1}</span>)}</div>
    <div className="tz-g4"><Tile n="18" label="Present" tone="mint" /><Tile n="0" label="Absent" tone="red" /><Tile n="1" label="Late" tone="amber" /><Tile n="1" label="Leave" tone="blue" /></div>
  </>,
  <>
    <Head t="Inbox" r="5 waiting" />
    <div className="tz-pills"><span className="tz-on">All</span><span>Mine</span><span>Unassigned</span></div>
    {INBOX.map(([i, n, ch, m, c], k) => <Row key={n} i={i} name={n} note={`${ch}: ${m}`} tag={k ? '1' : '2'} tone="green" color={c} />)}
    <Row i="V" name="Vishnu" note="WhatsApp: thank you" color="#bdebdd" />
  </>,
  <>
    <div className="tz-lead"><span className="tz-av" style={{ background: '#8fdcc0' }}>A</span><p><b>Anita</b>Lead from WhatsApp</p><Chip tone="amber">Contacted</Chip></div>
    <div className="tz-g3 tz-acts"><span className="tz-t-green">Call</span><span className="tz-t-mint">Chat</span><span className="tz-t-lav">Note</span></div>
    <h6>Next follow-up</h6><div className="tz-note tz-t-peach"><b>Today, 5:00 pm</b>Share the weekend batch fees</div>
    <h6>Activity</h6>
    <Row i="C" name="Call logged" note="Interested, wants fee details" color="#e6f1fb" /><Row i="M" name="WhatsApp sent" note="Batch timings and location" color="#e1f5ee" /><Row i="L" name="Lead assigned" note="By your assignment rules" color="#eeedfe" />
  </>,
  <>
    <Head t="AI Agents" r="Today" />
    <div className="tz-g2"><Tile n="42" label="Conversations" tone="lav" /><Tile n="34" label="Handled by AI" tone="mint" /><Tile n="8" label="Handed off" tone="peach" /><Tile n="11" label="Leads created" tone="blue" /></div>
    <div className="tz-chat tz-chat-card"><Msg>Do you have an evening batch?</Msg><Msg me>Yes, Monday to Friday at 6:30 pm. Shall I book a visit?</Msg><Msg>I want to talk to someone</Msg><Chip tone="amber">Handed off to Anu</Chip></div>
  </>,
  <>
    <Head t="Instalments" r="Anita" />
    <div className="tz-target tz-paid"><small>Paid so far</small><b>₹4,000 <i>of ₹12,000</i></b><Bar p={33} dark /></div>
    <Row i="1" name="₹4,000" note="Paid on 5 December" tag="Paid" color="#8fdcc0" /><Row i="2" name="₹4,000" note="Due 5 January" tag="Reminder set" tone="amber" color="#ffe08a" /><Row i="3" name="₹4,000" note="Due 5 February" tag="Upcoming" tone="grey" color="#e6ebe9" />
    <div className="tz-act">Record a payment</div>
  </>,
  <>
    <Head t="Payroll" r="December" />
    <div className="tz-net tz-t-mint">Net pay, released<b>₹24,300</b></div>
    <Line a="Base" b="₹22,000" /><Line a="Incentive" b="₹3,500" /><Line a="Deductions" b="₹1,200" /><Line a="Net pay" b="₹24,300" strong />
    <div className="tz-act">Download payslip</div>
    <h6>Past payslips</h6><Line a="November" b="₹23,100" />
  </>,
]

interface Desk { ws: string; menu: string[]; on: number; title: string; act?: string; body: ReactNode }
const SALES = ['Home', 'My Day', 'My Leads', 'Inbox', 'Tasks', 'Lead Reports']
const HR = ['HR Home', 'People', 'Attendance', 'Leave', 'Payroll', 'Approvals']
const MKT = ['Dashboard', 'Inbox', 'Campaigns', 'Automations', 'AI Agent', 'Reports']
const Col = ({ t, tone, cards }: { t: string; tone: Tone; cards: [string, string][] }) => <div className={`tz-kol tz-t-${tone}`}><b>{t}</b>{cards.map(([n, s]) => <div key={n}><b>{n}</b>{s}</div>)}</div>

const DESKTOP: Desk[] = [
  { ws: 'Sales', menu: SALES, on: 0, title: 'Leads dashboard', act: 'Add lead', body: <>
    <div className="tz-g4"><Tile n="6" label="Assigned today" tone="blue" /><Tile n="3" label="Hot leads" tone="peach" /><Tile n="2" label="Missed follow-ups" tone="red" /><Tile n="9" label="New leads" tone="lav" /></div>
    <div className="tz-split"><div className="tz-box"><b>Where leads come from</b>{([['WhatsApp', 100, '#1d9e75', 14], ['Instagram', 64, '#f288a5', 9], ['Meta Ads', 50, '#76b0ef', 7], ['Website', 29, '#efc75f', 4]] as [string, number, string, number][]).map(([a, p, c, v]) => <div className="tz-src" key={a}><span>{a}</span><Bar p={p} color={c} /><b>{v}</b></div>)}</div>
      <div className="tz-target"><small>Sales target this month</small><b>₹1,84,000</b><small>of ₹2,50,000, ₹66,000 left</small><Bar p={74} dark /></div></div></> },
  { ws: 'HR', menu: HR, on: 2, title: 'Attendance today', act: 'Export CSV', body: <>
    <div className="tz-g4"><Tile n="14" label="Present" tone="mint" /><Tile n="1" label="Late" tone="amber" /><Tile n="2" label="Leave" tone="blue" /><Tile n="1" label="Absent" tone="red" /></div>
    <Table cols={['Staff', 'Clock in', 'Break', 'Where', 'Status']} rows={[['Anu', '9:04', 'None', 'Office', <Chip>Present</Chip>], ['Priya', '9:02', '15 min', 'Office', <Chip>Present</Chip>], ['Fathima', '9:41', 'None', 'Field visit', <Chip tone="amber">Late</Chip>], ['Jithin', 'None', 'None', 'None', <Chip tone="blue">Leave</Chip>]]} /></> },
  { ws: 'Sales', menu: SALES, on: 3, title: 'Inbox', body: <div className="tz-inbox"><div className="tz-box">{INBOX.map(([i, n, ch, , c], k) => <Row key={n} i={i} name={n} note={ch} tag={k ? '1' : '2'} tone="green" color={c} />)}<Row i="V" name="Vishnu" note="WhatsApp" color="#bdebdd" /></div>
    <div className="tz-chat tz-chat-box"><Msg>Hi, is the weekend batch still open?</Msg><Msg me>Yes, two seats left. Want the fee details?</Msg><Msg>Please send them.</Msg><Msg me>Sent. Anu will call you at 5 pm.</Msg><span className="tz-type">Type a reply</span></div></div> },
  { ws: 'Sales', menu: SALES, on: 2, title: 'Deals pipeline', act: 'Add lead', body: <div className="tz-g4">
    <Col t="New" tone="blue" cards={[['riya_designs', 'Instagram, today'], ['Fathima', 'Website, today']]} /><Col t="Contacted" tone="amber" cards={[['Anita', 'Call at 5:00 pm'], ['Joseph', 'Wants brochure'], ['Meera', 'Call Monday']]} />
    <Col t="Visit booked" tone="lav" cards={[['Arjun', 'Saturday, 11 am']]} /><Col t="Won" tone="mint" cards={[['Sam', '1 of 3 paid'], ['Vishnu', 'Paid in full']]} /></div> },
  { ws: 'Marketing', menu: MKT, on: 4, title: 'AI Agent', body: <>
    <div className="tz-g4"><Tile n="42" label="Conversations" tone="lav" /><Tile n="34" label="Handled by AI" tone="mint" /><Tile n="8" label="Handed off" tone="peach" /><Tile n="11" label="Leads created" tone="blue" /></div>
    <div className="tz-split"><div className="tz-chat tz-chat-box"><Msg>Do you have an evening batch?</Msg><Msg me>Yes, Monday to Friday at 6:30 pm. Shall I book a visit?</Msg><Msg>I want to talk to someone</Msg><Chip tone="amber">Handed off to Anu</Chip></div>
      <div className="tz-box"><b>Knowledge base</b><Line a="Course fees" b="Ready" /><Line a="Batch timings" b="Ready" /><Line a="Location and parking" b="Ready" /><Line a="Refund policy" b="Ready" /></div></div></> },
  { ws: 'Accounts', menu: ['Finance Home', 'Sales', 'Receivable', 'Instalments', 'Banking', 'Payroll'], on: 3, title: 'Instalment follow-ups', act: 'Record a payment', body:
    <Table cols={['Customer', 'Amount', 'Paid', 'Balance', 'Status']} rows={[['Anita', '₹12,000', '₹4,000', '₹8,000', <Chip>1 of 3 paid</Chip>], ['Joseph', '₹18,000', '₹6,000', '₹12,000', <Chip tone="amber">Due today</Chip>], ['Meera', '₹9,000', '₹6,000', '₹3,000', <Chip>2 of 3 paid</Chip>], ['Arjun', '₹12,000', '₹0', '₹12,000', <Chip tone="red">Overdue</Chip>], ['Vishnu', '₹15,000', '₹15,000', '₹0', <Chip>Paid</Chip>]]} /> },
  { ws: 'HR', menu: HR, on: 4, title: 'Payroll, December', act: 'Release payroll', body: <>
    <Table cols={['Person', 'Present', 'Base', 'Incentive', 'Deduct', 'Net']} rows={[['Anu', '25', '₹22,000', '₹3,500', '₹1,200', <b>₹24,300</b>], ['Priya', '26', '₹24,000', '₹0', '₹1,500', <b>₹22,500</b>], ['Fathima', '24', '₹20,000', '₹2,800', '₹1,800', <b>₹21,000</b>], ['Jithin', '23', '₹19,000', '₹1,200', '₹2,200', <b>₹18,000</b>]]} />
    <p className="tz-sum">Total for 4 people: ₹85,800</p></> },
]

/** The workflow told on one phone: the post, then the chat growing message by message, then the lead. */
function FlowScreen({ i }: { i: number }) {
  if (i < 2) return <>
    <div className="tz-ig"><span className="tz-av" style={{ background: '#ffa9c0' }}>B</span><p><b>your_brand</b>Your Instagram post</p></div>
    <div className="tz-post"><b>Weekend batch<br />starts Saturday</b><Zo team="marketing" /></div>
    <h6>Comments</h6>
    <div className={`tz-comment${i ? ' tz-hit' : ''}`}><b>riya_designs</b><span>{i ? <mark>price</mark> : 'price'} pls</span></div>
    {i === 1 && <div className="tz-match"><Check size={18} strokeWidth={3} />Keyword “price” matched on this post</div>}
  </>
  if (i === 5) return <>
    <div className="tz-push"><Logo /><p><b>New lead for you</b>riya_designs, from Instagram</p></div>
    <div className="tz-lead"><span className="tz-av" style={{ background: '#ffa9c0' }}>R</span><p><b>riya_designs</b>Lead from Instagram</p><Chip tone="blue">New</Chip></div>
    <div className="tz-g3 tz-acts"><span className="tz-t-green">Call</span><span className="tz-t-mint">Chat</span><span className="tz-t-lav">Note</span></div>
    <Line a="Source" b="Instagram comment" /><Line a="Keyword" b="price" /><Line a="Email" b="riya@example.com" /><Line a="Assigned to" b="Anu" />
  </>
  return <>
    <div className="tz-ig"><span className="tz-av" style={{ background: '#ffa9c0' }}>R</span><p><b>riya_designs</b>Instagram chat</p></div>
    <div className="tz-chat tz-chat-fill">
      <Chip tone="mint">Replied to the comment in public</Chip>
      <Msg me>Hey! Tap below and I’ll send it over</Msg><Msg>Send me the link</Msg>
      {i >= 3 && <><Msg me>Follow us first, then tap again</Msg><Msg>I’m following</Msg></>}
      {i >= 4 && <><Msg me>Where should we email the details?</Msg><Msg>riya@example.com</Msg></>}
      {i >= 6 && <><Chip tone="grey">Next day</Chip><Msg me>Still thinking about the weekend batch? Two seats are left.</Msg></>}
    </div>
  </>
}

const flowDesk = (i: number): Desk => ({ ws: i < 5 ? 'Marketing' : 'Sales', menu: i < 5 ? MKT : SALES, on: i < 5 ? 3 : 2, title: i < 5 ? 'Automation: price' : 'My Leads', body:
  <div className="tz-auto"><ol>{FLOW.map((f, k) => <li key={f.name} className={k < i ? 'tz-done' : k === i ? 'tz-now' : ''}><i>{k < i && <Check size={13} strokeWidth={4} />}</i>{f.name}</li>)}</ol><div className="tz-box tz-auto-view" key={i < 2 ? 'post' : i === 5 ? 'lead' : 'chat'}><FlowScreen i={i} /></div></div> })

const AppList = ({ i }: { i: number }) => <div className="tz-apps">{APPS.map((a, k) => {
  const Icon = APP_ICONS[k]
  return <div key={a.name} className={k <= i ? 'tz-linked' : ''}><span className="tz-app-i" style={{ background: a.color }}><Icon size={19} strokeWidth={2.2} /></span><p><b>{a.name}</b>{a.does}</p><span className="tz-switch"><i /></span></div>
})}</div>

const NAV: [string, LucideIcon][] = [['Home', Home], ['Leads', Users], ['Chats', MessageSquare], ['Attendance', Fingerprint], ['Payroll', Wallet]]
const TOUR_NAV = [0, 3, 2, 1, 2, 1, 4]

export function Phone({ scene }: { scene: Scene }) {
  const { part, i } = scene
  const customer = part === 'flow' && i !== 5
  const nav = part === 'tour' ? TOUR_NAV[i] : part === 'flow' ? 1 : -1
  // A new key replays the entrance; the chat and the app list keep theirs so they grow in place.
  const key = part === 'tour' ? `t${i}` : part === 'apps' ? 'apps' : i < 2 ? 'post' : i === 5 ? 'lead' : 'chat'
  return (
    <div className="tz-phone"><div className={part === 'tour' && i === 0 ? 'tz-dark-top' : ''}>
      <div className="tz-screen" key={key}>
        {part === 'tour' ? MOBILE[i] : part === 'flow' ? <FlowScreen i={i} /> : <><Head t="Integrations" r={`${i + 1} of ${APPS.length}`} /><AppList i={i} /></>}
      </div>
      <span className="tz-time">9:41</span><span className="tz-cam" />
      {!customer && <div className="tz-nav">{NAV.map(([n, Icon], k) => <span key={n} className={k === nav ? 'tz-on' : ''}><Icon size={21} />{n}</span>)}</div>}
    </div></div>)
}

export function Desktop({ scene }: { scene: Scene }) {
  const { part, i } = scene
  const d: Desk = part === 'tour' ? DESKTOP[i] : part === 'flow' ? flowDesk(i)
    : { ws: 'Admin', menu: ['Workspaces', 'Staff', 'Roles', 'Integrations', 'Billing', 'Settings'], on: 3, title: 'Integrations', body: <AppList i={i} /> }
  return (
    <div className="tz-desk">
      <aside><b>Teamzo</b><span className="tz-ws">{d.ws}<ChevronDown size={16} /></span>{d.menu.map((m, k) => <span key={m} className={k === d.on ? 'tz-on' : ''}>{m}</span>)}</aside>
      <div className="tz-desk-b" key={part === 'tour' ? i : part === 'flow' ? (i < 5 ? 'a' : 'b') : 'apps'}><div className="tz-desk-h"><b>{d.title}</b>{d.act && <span>{d.act}</span>}</div>{d.body}</div>
    </div>)
}
