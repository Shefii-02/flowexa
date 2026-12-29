import { useState } from 'react'
import { Link } from 'react-router-dom'
import { Drawer } from '@/components/ui'
import { usePermission } from '@/store'
// "How it starts / how it works" — shown under each transfer page so people know what each kind of move does to the lead, its follow-ups and its owners.
type GuideLink = { to: string; label: string; hint: string; manager?: boolean }
type Guide = { starts: string[]; works: string[]; undo: string[]; links: GuideLink[] }

const GUIDES: Record<string, { title: string } & Guide> = {
  permanent: {
    title: 'Transfer for good',
    starts: ['A manager opens the lead → Handover → “Transfer for good”, picks who takes it and a reason.', '“Back to original owner” on any row is also recorded as a transfer for good.'],
    works: ['The lead and all its open follow-ups move to the new person at once; finished work stays where it was done.', 'The original owner never changes — it stays on record on the lead and shows on every row.', 'The new person is notified, the lead’s activity table gets a line (from → to, why, when) and the move is saved in the audit history.'],
    undo: ['Roll back (admin): the lead and its open follow-ups go back to the person who sent it — only if it has not moved again and is still open.', 'Back to original owner (admin): sends it to its original owner, whoever holds it now.'],
    links: [{ to: '/crm/leads', label: 'Open a lead to transfer it', hint: 'Lead → Handover card → “Transfer for good”.' }, { to: '/crm/leads/transfers/permanent', label: 'This list', hint: 'Every transfer for good with its roll back button.' }, { to: '/crm/leads/transfer-history', label: 'Transfer History', hint: 'One person’s moves: sent away, received, ordered.' }],
  },
  temporary: {
    title: 'Temporary assignments',
    starts: ['A manager covers one lead from its Handover card, or covers everything a person holds while they are away (Follow-up Cover).', 'The system can cover leave automatically when the company has that turned on in Leads Settings.', 'If the company asks for approval, a cover made by anyone but the owner waits in Temporary assignments until the owner approves it.'],
    works: ['The cover takes the lead’s open follow-ups — and the lead itself, unless “follow-ups only” was chosen (then the lead stays with its owner).', 'It runs until the end date. When it ends the work goes back automatically, or waits for a person, or asks an admin — whichever Leads Settings says.', 'Handing a covered lead on again (A → B → C) closes B’s cover and starts C’s.'],
    undo: ['Recall (admin): ends the cover now and hands the lead and its open follow-ups back.', 'Extend the end date from the lead’s Handover card. A lead closed meanwhile (enrolled / lost) is simply left as it is.'],
    links: [{ to: '/crm/leads/follow-up-cover', label: 'Follow-up Cover', hint: 'Cover everything a person holds while they are away.', manager: true }, { to: '/crm/leads/temporary-assignments', label: 'Temporary assignments (approvals)', hint: 'Covers waiting for the owner, and covers waiting for a decision.', manager: true }, { to: '/crm/leads/settings', label: 'Leads Settings', hint: 'Leave cover, recall time and approval rules.', manager: true }],
  },
  assignment: {
    title: 'Assignment transfers',
    starts: ['A staff member (or a manager) transfers a lead that was assigned to them to a colleague, with a reason.', 'This is the transfer behind the “Transferred away” count on each staff member.'],
    works: ['The assignment moves to the new person, who is notified; the sender’s workload goes down.', 'Open follow-ups move with the lead; the original owner stays the same.', 'The transfer and its reason are written to the lead’s timeline and activity table.'],
    undo: ['Roll back (admin): puts the lead back with the person who sent it.', 'Back to original owner (admin) is also available.'],
    links: [{ to: '/crm/leads', label: 'Leads', hint: 'Open a lead assigned to you and transfer it.' }, { to: '/crm/leads/by-staff', label: 'Leads by Staff', hint: 'See each person’s leads and their transfers.', manager: true }, { to: '/crm/leads/transfer-history', label: 'Transfer History', hint: 'Sent away / received / ordered per person.' }],
  },
  reassign: {
    title: 'Reassignments',
    starts: ['A manager assigns or re-assigns a lead by hand, or uses a bulk switch.', 'Handing over all of someone’s leads (leave, left the company, deactivated) and rebalancing people over their lead limit also appear here.'],
    works: ['Only the lead’s holder changes. Its open follow-ups move with it, and the original owner is untouched.', 'New owners respect their lead limit; leads that cannot be placed stay with the previous person.'],
    undo: ['Back to original owner (admin) on the newest row of a lead.', 'There is no separate roll back — reassign it again if it should go to someone else.'],
    links: [{ to: '/crm/leads/hand-over', label: 'Hand Over Leads', hint: 'Give all of one person’s open leads to the team now.', manager: true }, { to: '/crm/leads/by-staff', label: 'Leads by Staff', hint: 'Pick a person and reassign their leads.', manager: true }, { to: '/crm/leads', label: 'All Leads', hint: 'Assign or re-assign a single lead.' }],
  },
  switch: {
    title: 'Switch Leads',
    starts: ['A staff member selects some of their leads and asks to switch them to a colleague, with a reason.', 'Whether it needs approval is set in Leads Settings → “Switch leads need approval”.'],
    works: ['Approval required: the request waits (status Waiting) in Review & Approvals → Switch Requests; a manager approves or rejects it with a note, and the requester can withdraw it while it waits.', 'Not required: the leads move at once and the request is listed as auto-approved.', 'On approval only leads still with the requester and still open move, within the new person’s lead limit; follow-ups move too. Each lead gets the reason, from → to and the time in its activity table.'],
    undo: ['A switch is a normal move afterwards: use Transfer Leads → “Back to original owner” (admin) to return it.'],
    links: [{ to: '/crm/leads?mine=1', label: 'My Leads', hint: 'Select leads and use “Switch” to ask for a move.' }, { to: '/crm/leads/switch-requests', label: 'Review & Approvals → Switch Requests', hint: 'Approve or reject waiting requests.', manager: true }, { to: '/crm/leads/settings', label: 'Leads Settings', hint: 'Turn “Switch leads need approval” on or off.', manager: true }],
  },
}

/** An ℹ️ button: opens a side drawer that explains how this kind of move starts and works, with links that jump to the pages where it is done. */
export default function TransferHowItWorks({ kind }: { kind: keyof typeof GUIDES | string }) {
  const [open, setOpen] = useState(false)
  const isManager = usePermission('leads.manage')
  const g = GUIDES[kind]
  if (!g) return null
  const list = (title: string, icon: string, items: string[]) => (
    <div>
      <p className="mb-1 text-xs font-semibold uppercase tracking-wide text-gray-500">{icon} {title}</p>
      <ul className="space-y-1.5 text-sm text-gray-600 list-disc pl-4">{items.map((t) => <li key={t}>{t}</li>)}</ul>
    </div>
  )
  return (
    <>
      <button type="button" onClick={() => setOpen(true)} aria-label={`How ${g.title} works`} title="How it works"
        className="inline-flex h-7 w-7 items-center justify-center rounded-full border border-gray-200 text-sm text-brand-600 hover:bg-brand-50">ℹ️</button>
      <Drawer open={open} onClose={() => setOpen(false)} title={`How “${g.title}” works`} size="lg">
        <div className="space-y-5">
          {list('How it starts', '▶️', g.starts)}
          {list('What happens', '⚙️', g.works)}
          {list('Undo / roll back', '↩️', g.undo)}
          <div>
            <p className="mb-1 text-xs font-semibold uppercase tracking-wide text-gray-500">🔗 Go to</p>
            <div className="space-y-1.5">
              {g.links.filter((l) => !l.manager || isManager).map((l) => (
                <Link key={l.to} to={l.to} onClick={() => setOpen(false)} className="block rounded-lg border border-gray-100 px-3 py-2 hover:bg-brand-50">
                  <span className="block text-sm font-medium text-brand-700">{l.label} →</span><span className="block text-xs text-gray-500">{l.hint}</span>
                </Link>
              ))}
            </div>
          </div>
        </div>
      </Drawer>
    </>
  )
}
