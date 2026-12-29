// "How it starts / how it works" — shown under each transfer page so people know what each kind of move does to the lead, its follow-ups and its owners.
type Guide = { starts: string[]; works: string[]; undo: string[] }

const GUIDES: Record<string, { title: string } & Guide> = {
  permanent: {
    title: 'Transfer for good',
    starts: ['A manager opens the lead → Handover → “Transfer for good”, picks who takes it and a reason.', '“Back to original owner” on any row is also recorded as a transfer for good.'],
    works: ['The lead and all its open follow-ups move to the new person at once; finished work stays where it was done.', 'The original owner never changes — it stays on record on the lead and shows on every row.', 'The new person is notified, the lead’s activity table gets a line (from → to, why, when) and the move is saved in the audit history.'],
    undo: ['Roll back (admin): the lead and its open follow-ups go back to the person who sent it — only if it has not moved again and is still open.', 'Back to original owner (admin): sends it to its original owner, whoever holds it now.'],
  },
  temporary: {
    title: 'Temporary assignments',
    starts: ['A manager covers one lead from its Handover card, or covers everything a person holds while they are away (Follow-up Cover).', 'The system can cover leave automatically when the company has that turned on in Leads Settings.', 'If the company asks for approval, a cover made by anyone but the owner waits in Temporary assignments until the owner approves it.'],
    works: ['The cover takes the lead’s open follow-ups — and the lead itself, unless “follow-ups only” was chosen (then the lead stays with its owner).', 'It runs until the end date. When it ends the work goes back automatically, or waits for a person, or asks an admin — whichever Leads Settings says.', 'Handing a covered lead on again (A → B → C) closes B’s cover and starts C’s.'],
    undo: ['Recall (admin): ends the cover now and hands the lead and its open follow-ups back.', 'Extend the end date from the lead’s Handover card. A lead closed meanwhile (enrolled / lost) is simply left as it is.'],
  },
  assignment: {
    title: 'Assignment transfers',
    starts: ['A staff member (or a manager) transfers a lead that was assigned to them to a colleague, with a reason.', 'This is the transfer behind the “Transferred away” count on each staff member.'],
    works: ['The assignment moves to the new person, who is notified; the sender’s workload goes down.', 'Open follow-ups move with the lead; the original owner stays the same.', 'The transfer and its reason are written to the lead’s timeline and activity table.'],
    undo: ['Roll back (admin): puts the lead back with the person who sent it.', 'Back to original owner (admin) is also available.'],
  },
  reassign: {
    title: 'Reassignments',
    starts: ['A manager assigns or re-assigns a lead by hand, or uses a bulk switch.', 'Handing over all of someone’s leads (leave, left the company, deactivated) and rebalancing people over their lead limit also appear here.'],
    works: ['Only the lead’s holder changes. Its open follow-ups move with it, and the original owner is untouched.', 'New owners respect their lead limit; leads that cannot be placed stay with the previous person.'],
    undo: ['Back to original owner (admin) on the newest row of a lead.', 'There is no separate roll back — reassign it again if it should go to someone else.'],
  },
  switch: {
    title: 'Switch Leads',
    starts: ['A staff member selects some of their leads and asks to switch them to a colleague, with a reason.', 'Whether it needs approval is set in Leads Settings → “Switch leads need approval”.'],
    works: ['Approval required: the request waits (status Waiting) in Review & Approvals → Switch Requests; a manager approves or rejects it with a note, and the requester can withdraw it while it waits.', 'Not required: the leads move at once and the request is listed as auto-approved.', 'On approval only leads still with the requester and still open move, within the new person’s lead limit; follow-ups move too. Each lead gets the reason, from → to and the time in its activity table.'],
    undo: ['A switch is a normal move afterwards: use Transfer Leads → “Back to original owner” (admin) to return it.'],
  },
}

export default function TransferHowItWorks({ kind }: { kind: keyof typeof GUIDES | string }) {
  const g = GUIDES[kind]
  if (!g) return null
  const col = (title: string, icon: string, items: string[]) => (
    <div className="min-w-0">
      <p className="mb-1 text-xs font-semibold uppercase tracking-wide text-gray-500">{icon} {title}</p>
      <ul className="space-y-1 text-sm text-gray-600 list-disc pl-4">{items.map((t) => <li key={t}>{t}</li>)}</ul>
    </div>
  )
  return (
    <section className="card p-4 space-y-3" aria-label={`How ${g.title} works`}>
      <h2 className="text-sm font-semibold text-gray-800">How “{g.title}” works</h2>
      <div className="grid gap-4 md:grid-cols-3">
        {col('How it starts', '▶️', g.starts)}
        {col('What happens', '⚙️', g.works)}
        {col('Undo / roll back', '↩️', g.undo)}
      </div>
    </section>
  )
}
