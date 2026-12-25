import { useState } from 'react'
import { Link } from 'react-router-dom'
import type { Team } from './content'
import Zo from './Zo'

interface Space { id: Team; name: string; tint: string; menu: string[]; title: string; rows: [string, string, string][]; phone: [string, string, string, string] }
const SPACES: Space[] = [
  { id: 'sales', name: 'Sales', tint: '#ffd3b3', menu: ['Leads', 'Inbox', 'Pipeline', 'Follow-ups'], title: 'New leads today', rows: [['Anita', 'WhatsApp: is the weekend batch still open?', 'New'], ['riya_designs', 'Instagram: commented “price” on your post', 'DM sent'], ['Sam', 'Messenger: please send the fee details', 'Contacted']], phone: ['Next follow-up', 'Call Anita at 5\u00a0pm', 'Asked about the weekend batch on WhatsApp', 'Call now'] },
  { id: 'marketing', name: 'Marketing', tint: '#ffd0dc', menu: ['Campaigns', 'Auto DM', 'Meta Ads', 'Templates'], title: 'Running now', rows: [['Weekend batch reminder', 'WhatsApp broadcast to an approved list', 'Sending'], ['Comment “price” to get the link', 'Instagram auto DM on one post', 'Live'], ['Click to WhatsApp ad', 'Conversations land in the sales inbox', 'Live']], phone: ['Auto DM', 'New comment, DM sent', 'riya_designs asked for the price', 'See the chat'] },
  { id: 'hr', name: 'HR', tint: '#ffedb8', menu: ['Attendance', 'Leave', 'Payroll', 'Staff'], title: 'Attendance today', rows: [['Priya', 'Clocked in at 9:02 from the office', 'Present'], ['Fathima', 'Clocked in at 9:10 from the mobile app', 'Present'], ['Jithin', 'Asked for leave on Friday', 'Approve']], phone: ['Good morning, Priya', 'Clock in for today', 'You are inside the office radius', 'Take selfie, clock in'] },
  { id: 'accounts', name: 'Accounts', tint: '#cbe3ff', menu: ['Payments', 'Instalments', 'Incentives', 'Expenses'], title: 'Instalments due', rows: [['Anita', 'Instalment 2 of 3, ₹4,000', 'Due today'], ['Sam', 'Instalment 1 of 3, ₹4,000', 'Paid'], ['Priya', 'Sales incentive for December', 'To approve']], phone: ['Payment received', '₹4,000 from Sam', 'Instalment 1 of 3 is marked paid', 'Send receipt'] },
  { id: 'admin', name: 'Admin', tint: '#d5f3ea', menu: ['Workspaces', 'Roles', 'AI agents', 'Team chat'], title: 'Who can open what', rows: [['Sales team', 'Leads, inbox and follow-ups', '6 people'], ['HR team', 'Attendance, leave and payroll', '2 people'], ['Accounts team', 'Payments and instalments', '2 people']], phone: ['Workspaces', 'Switch team in one tap', 'You can open all five workspaces', 'Open Sales'] },
]

export default function Hero() {
  const [at, setAt] = useState(0)
  const s = SPACES[at]
  return (
    <section className="tz-hero" id="top">
      <h1><span>One <i className="tz-faces" aria-hidden="true"><Zo team="sales" face /><Zo team="accounts" face /><Zo team="marketing" face /></i> team.</span> <span>One app.</span></h1>
      <p className="tz-lead-p">Sales, marketing, HR, accounts and admin share one Teamzo: CRM, WhatsApp and Instagram inbox, attendance, payroll and payments.</p>
      <div className="tz-cta"><Link to="/register" className="tz-btn">Book a demo</Link><a href="#app" className="tz-btn tz-line-btn">See the app</a></div>
      <p className="tz-fine">14-day trial, 1,000 free messages, no card needed</p>
      <div className="tz-window">
        <div className="tz-tabs" role="group" aria-label="Choose a workspace">
          {SPACES.map((t, k) => <button key={t.id} type="button" aria-pressed={k === at} onClick={() => setAt(k)}><Zo team={t.id} /><span>{t.name}</span></button>)}
        </div>
        <div className="tz-window-b" style={{ ['--tint' as string]: s.tint }}>
          <ul className="tz-side">{s.menu.map((m) => <li key={m}>{m}</li>)}</ul>
          <div className="tz-list" key={s.id}><h2>{s.title}<small>Sample data</small></h2>
            {s.rows.map(([n, d, tag]) => <div key={n}><i>{n[0].toUpperCase()}</i><p><b>{n}</b>{d}</p><em>{tag}</em></div>)}
          </div>
          <div className="tz-mini" aria-hidden="true"><div><i />{s.phone[0]}<b>{s.phone[1]}</b><span>{s.phone[2]}</span><em>{s.phone[3]}</em></div></div>
        </div>
      </div>
    </section>)
}
