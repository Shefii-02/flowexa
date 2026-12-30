// HR Administration → Attendance Approvals — correction requests, overtime waiting for a decision, and days with a missed clock-out.
import { useCallback, useEffect, useState } from 'react'
import { api } from '@/api/client'
import toast from 'react-hot-toast'
import { PageHeader, Modal, err, hm, inp, forInput } from './hrShared'
import { todayLocal, fmt } from '@/utils'

type Tab = 'corrections' | 'overtime' | 'missed'
const when = (iso?: string | null) => (iso ? new Date(iso).toLocaleTimeString('en-IN', { hour: '2-digit', minute: '2-digit' }) : '—')

export default function HrAttendanceApprovalsPage() {
  const [tab, setTab] = useState<Tab>(() => { const t = new URLSearchParams(window.location.search).get('tab'); return t === 'overtime' || t === 'missed' ? t : 'corrections' })   // HR Home links straight to a tab
  const [regs, setRegs] = useState<any[]>([])
  const [ot, setOt] = useState<any[]>([])
  const [otStatus, setOtStatus] = useState<'pending' | 'approved' | 'rejected'>('pending')
  const [missed, setMissed] = useState<any[]>([])
  const [sel, setSel] = useState<Set<number>>(new Set())
  const [fixing, setFixing] = useState<any | null>(null)   // the missed-clock-out day being corrected
  const [saving, setSaving] = useState(false)

  const load = useCallback(() => {
    api.get('/hr/attendance/regularizations', { params: { scope: 'team', status: 'pending' } }).then(r => setRegs(r.data?.data ?? [])).catch(() => {})
    api.get('/hr/attendance/overtime', { params: { status: otStatus } }).then(r => { setOt(r.data?.data ?? []); setSel(new Set()) }).catch(() => {})
    const to = todayLocal(-1), from = todayLocal(-31)
    api.get('/hr/attendance', { params: { from, to, per_page: 1000 } }).then(r => setMissed((r.data?.data ?? []).filter((x: any) => x.missing_punch))).catch(() => {})
  }, [otStatus])
  useEffect(() => { load() }, [load])

  const reviewReg = async (id: number, decision: 'approved' | 'rejected') => {
    const note = decision === 'rejected' ? (prompt('Reason?') ?? '') : ''
    try { await api.post(`/hr/attendance/regularizations/${id}/review`, { decision, note }); toast.success(decision === 'approved' ? 'Attendance corrected.' : 'Rejected.'); load() } catch (e) { toast.error(err(e)) }
  }
  const bulk = async (decision: 'approved' | 'rejected') => {
    if (sel.size === 0) return
    try { const r = await api.post('/hr/attendance/overtime/bulk', { ids: [...sel], decision }); toast.success(r.data.message); load() } catch (e) { toast.error(err(e)) }
  }
  // set the real clock-in / clock-out (and a note) for a day with a missed clock-out; the server re-checks the times and clears the "auto-closed" mark
  const saveFix = async () => {
    const f = fixing
    if (!f.clock_in_at) { toast.error('Add the clock-in time.'); return }
    if (!f.clock_out_at) { toast.error('Add the clock-out time — that is what this day is missing.'); return }
    if (new Date(f.clock_out_at) <= new Date(f.clock_in_at)) { toast.error('Clock-out must be after clock-in.'); return }
    if (new Date(f.clock_out_at) > new Date()) { toast.error('The clock-out time is in the future.'); return }
    setSaving(true)
    try {
      await api.patch(`/hr/attendance/${f.id}`, { clock_in_at: f.clock_in_at, clock_out_at: f.clock_out_at, note_message: f.note_message || null })
      toast.success('Clock-out saved.'); setFixing(null); load()
    } catch (e) { toast.error(err(e)) } finally { setSaving(false) }
  }
  const toggle = (id: number) => setSel(s => { const n = new Set(s); n.has(id) ? n.delete(id) : n.add(id); return n })
  const allOn = ot.length > 0 && sel.size === ot.length

  const tabs: [Tab, string, number][] = [['corrections', '🛠️ Correction requests', regs.length], ['overtime', '⏱️ Overtime', otStatus === 'pending' ? ot.length : 0], ['missed', '⚠️ Missed clock-outs', missed.length]]
  return (
    <div className="p-6 mx-auto space-y-4">
      <PageHeader icon="✅" title="Attendance Approvals" sub="Corrections to approve, overtime to sign off, and days that need a clock-out fixed" />
      <div className="flex flex-wrap gap-2">
        {tabs.map(([k, label, n]) => (
          <button key={k} onClick={() => setTab(k)} className={`rounded-full border px-3.5 py-1.5 text-sm ${tab === k ? 'border-indigo-500 font-semibold text-gray-900' : 'border-gray-200 text-gray-500 hover:bg-gray-50'}`}>
            {label}{n > 0 && <span className="ml-1.5 rounded-full bg-amber-100 px-1.5 text-[11px] text-amber-700">{n}</span>}
          </button>))}
      </div>

      {tab === 'corrections' && (
        <div className="space-y-2">
          {regs.map(r => (
            <div key={r.id} className="bg-white border border-gray-200 rounded-xl p-3 flex items-center justify-between gap-3">
              <div>
                <div className="text-sm font-medium">{r.user?.name} · {fmt.date(String(r.work_date).slice(0, 10))}</div>
                <div className="text-xs text-gray-500">{[r.clock_in_time && `Clock-in ${r.clock_in_time.slice(0, 5)}`, r.clock_out_time && `Clock-out ${r.clock_out_time.slice(0, 5)}`].filter(Boolean).join(' · ')}</div>
                <div className="text-xs text-gray-400">“{r.reason}”</div>
              </div>
              <div className="flex gap-1.5">
                <button onClick={() => reviewReg(r.id, 'approved')} className="text-xs px-2.5 py-1 bg-green-600 text-white rounded">Approve</button>
                <button onClick={() => reviewReg(r.id, 'rejected')} className="text-xs px-2.5 py-1 bg-red-50 text-red-600 rounded">Reject</button>
              </div>
            </div>))}
          {regs.length === 0 && <p className="text-sm text-gray-400 text-center py-8">No corrections waiting.</p>}
        </div>
      )}

      {tab === 'overtime' && (
        <div className="space-y-3">
          <div className="flex flex-wrap items-center gap-2">
            {(['pending', 'approved', 'rejected'] as const).map(s => (
              <button key={s} onClick={() => setOtStatus(s)} className={`rounded-full border px-3 py-1 text-xs capitalize ${otStatus === s ? 'border-indigo-500 font-semibold' : 'border-gray-200 text-gray-500'}`}>{s}</button>))}
            {otStatus === 'pending' && ot.length > 0 && (
              <span className="ml-auto flex items-center gap-2">
                <span className="text-xs text-gray-500">{sel.size} selected</span>
                <button onClick={() => bulk('approved')} disabled={sel.size === 0} className="text-xs px-3 py-1 bg-green-600 text-white rounded disabled:opacity-40">Approve</button>
                <button onClick={() => bulk('rejected')} disabled={sel.size === 0} className="text-xs px-3 py-1 bg-red-50 text-red-600 rounded disabled:opacity-40">Reject</button>
              </span>)}
          </div>
          <div className="bg-white border border-gray-200 rounded-xl overflow-x-auto">
            <table className="w-full text-sm">
              <thead><tr className="text-left text-gray-400 border-b border-gray-100">
                {otStatus === 'pending' && <th className="p-2 w-8"><input type="checkbox" checked={allOn} onChange={() => setSel(allOn ? new Set() : new Set(ot.map(x => x.id)))} /></th>}
                <th className="p-2">Staff</th><th className="p-2">Date</th><th className="p-2">In → Out</th><th className="p-2">Overtime</th><th className="p-2">Note</th></tr></thead>
              <tbody>
                {ot.map(r => (
                  <tr key={r.id} className="border-b border-gray-50">
                    {otStatus === 'pending' && <td className="p-2"><input type="checkbox" checked={sel.has(r.id)} onChange={() => toggle(r.id)} /></td>}
                    <td className="p-2">{r.user?.name}</td><td className="p-2 text-gray-500">{fmt.date(String(r.work_date).slice(0, 10))}</td>
                    <td className="p-2 text-xs">{when(r.clock_in_at)} → {when(r.clock_out_at)}</td><td className="p-2 font-medium">{hm(r.overtime_minutes)}</td>
                    <td className="p-2 text-xs text-gray-400 max-w-[260px] truncate">{r.overtime_note}</td>
                  </tr>))}
                {ot.length === 0 && <tr><td colSpan={6} className="p-6 text-center text-gray-400">No {otStatus} overtime.</td></tr>}
              </tbody>
            </table>
          </div>
        </div>
      )}

      {tab === 'missed' && (
        <div className="space-y-2">
          <p className="text-xs text-gray-500">Days in the last 31 with a clock-in but no clock-out (or closed automatically). Staff can request a correction themselves, or you can set the times here with <b>Edit</b>.</p>
          {missed.map(r => (
            <div key={r.id} className="bg-white border border-gray-200 rounded-xl p-3 flex items-center justify-between">
              <div><div className="text-sm font-medium">{r.user?.name} · {fmt.date(String(r.work_date).slice(0, 10))}</div>
                <div className="text-xs text-gray-500">In {when(r.clock_in_at)} · {r.clock_out_auto ? `auto clock-out ${when(r.clock_out_at)}` : 'no clock-out'}</div></div>
              <div className="flex items-center gap-3">
                <span className="text-[11px] px-2 py-0.5 rounded-full bg-amber-100 text-amber-700">{r.clock_out_auto ? 'auto-closed' : 'open'}</span>
                <button onClick={() => setFixing({ ...r, clock_in_at: forInput(r.clock_in_at), clock_out_at: forInput(r.clock_out_at), note_message: r.note_message ?? '' })} className="text-xs bg-indigo-600 text-white rounded-lg px-3 py-1.5 hover:bg-indigo-700">✏️ Edit</button>
              </div>
            </div>))}
          {missed.length === 0 && <p className="text-sm text-gray-400 text-center py-8">No missed clock-outs. 🎉</p>}
        </div>
      )}

      {fixing && (
        <Modal title={`Fix clock-out — ${fixing.user?.name} · ${fmt.date(String(fixing.work_date).slice(0, 10))}`} onClose={() => !saving && setFixing(null)}>
          <div className="space-y-3 p-1">
            <p className="text-xs text-gray-500">{fixing.clock_out_auto ? 'This day was closed automatically at the end of the shift.' : 'No clock-out was recorded.'} Enter the real times, then save.</p>
            <label className="block text-xs text-gray-500">Clock in<input type="datetime-local" value={fixing.clock_in_at} onChange={e => setFixing((p: any) => ({ ...p, clock_in_at: e.target.value }))} className={`block mt-1 w-full ${inp}`} /></label>
            <label className="block text-xs text-gray-500">Clock out<input type="datetime-local" autoFocus value={fixing.clock_out_at} onChange={e => setFixing((p: any) => ({ ...p, clock_out_at: e.target.value }))} className={`block mt-1 w-full ${inp}`} /></label>
            <label className="block text-xs text-gray-500">Note (optional)<input value={fixing.note_message} maxLength={255} placeholder="Why it was missed, who confirmed…" onChange={e => setFixing((p: any) => ({ ...p, note_message: e.target.value }))} className={`block mt-1 w-full ${inp}`} /></label>
            <div className="flex justify-end gap-2 pt-1">
              <button onClick={() => setFixing(null)} disabled={saving} className="text-sm border border-gray-200 rounded-lg px-3 py-2 hover:bg-gray-50">Cancel</button>
              <button onClick={saveFix} disabled={saving} className="text-sm bg-indigo-600 text-white rounded-lg px-4 py-2 disabled:opacity-50">{saving ? 'Saving…' : 'Save'}</button>
            </div>
          </div>
        </Modal>
      )}
    </div>
  )
}
