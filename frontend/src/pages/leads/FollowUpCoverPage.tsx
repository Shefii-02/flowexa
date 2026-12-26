import { useCallback, useEffect, useState } from 'react'
import toast from 'react-hot-toast'
import { api } from '@/api/client'
import { Link, useSearchParams } from 'react-router-dom'
import { leadHandoverApi, type ActiveHandover } from '@/api'
import { Button, Spinner } from '@/components/ui'
import { fmt, getError, priorityConfig, stageConfig } from '@/utils'

type Item = { lead_id: number; task_id: number | null; kind: string; due_at: string | null; priority: string | null; note: string | null; name: string; phone: string | null; stage: string }
type Absent = { user_id: number; name: string; on_leave: boolean; items: Item[] }
type Switched = { user_id: number; name: string; on_leave: boolean; covers: { id: number; lead_id: number; lead_name: string; to: { id: number; name: string } | null; starts_at: string | null; ends_at: string | null; due: boolean; status: string; tasks: number }[] }
type Payload = { date: string; mode?: 'date' | 'datetime'; from_time?: string | null; absent: Absent[]; switched?: Switched[]; present: { id: number; name: string }[] }

const nextDay = (iso: string | null) => { const d = iso ? new Date(iso) : new Date(); d.setDate(d.getDate() + 1); return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}` }   // the day after the cover's current end
const today = () => { const d = new Date(); return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}` }

/** Staff who are not present on a day, and the follow-ups / call-backs they were due to make — switch them to someone who is in. */
export default function FollowUpCoverPage() {
  const [params] = useSearchParams()   // linked from an approved leave: ?date=…&until=…
  const [date, setDate] = useState(params.get('date') || today())
  const [until, setUntil] = useState(params.get('until') || '')   // set = cover until that day (comes back by itself), empty = switch for good
  const [running, setRunning] = useState<ActiveHandover[]>([])
  const [extendId, setExtendId] = useState<number | null>(null)
  const [extendOn, setExtendOn] = useState('')
  const forUser = Number(params.get('user')) || 0   // from an approved leave: cover everything this person holds
  const [staff, setStaff] = useState<{ id: number; name: string }[]>([])
  const [whole, setWhole] = useState({ to: '', move: true })
  const [wholeBusy, setWholeBusy] = useState(false)
  const [fromTime, setFromTime] = useState('')   // date + time mode: only follow-ups from this time of day on
  const [mode, setMode] = useState<'date' | 'datetime'>('datetime')
  const [data, setData] = useState<Payload | null>(null)
  const [loading, setLoading] = useState(true)
  const [pick, setPick] = useState<Record<number, Set<number>>>({})   // absent user → selected lead ids
  const [to, setTo] = useState<Record<number, string>>({})
  const [moveLead, setMoveLead] = useState<Record<number, boolean>>({})
  const [busy, setBusy] = useState<number | null>(null)

  const load = useCallback(() => {
    setLoading(true)
    api.get('/leads/follow-up-cover', { params: { date, from_time: fromTime || undefined } }).then((r) => { setData(r.data); setMode(r.data.mode ?? 'datetime'); setPick({}) }).catch((e) => toast.error(getError(e))).finally(() => setLoading(false))
  }, [date, fromTime])
  useEffect(() => { if (forUser) api.get('/staff').then((r) => setStaff(r.data?.data ?? r.data ?? [])).catch(() => undefined) }, [forUser])
  const loadRunning = useCallback(() => leadHandoverApi.active().then((r) => setRunning(r.data.handovers)).catch(() => undefined), [])
  useEffect(() => { load(); void loadRunning() }, [load, loadRunning])

  const recall = async (id: number) => { try { toast.success((await leadHandoverApi.recall(id)).data.message); void loadRunning(); load() } catch (e) { toast.error(getError(e)) } }
  const coverWhole = async () => {
    if (!whole.to || !until) { toast.error('Choose who covers and the last day of the leave.'); return }
    setWholeBusy(true)
    try {
      const r = await leadHandoverApi.coverUser({ from_user_id: forUser, to_user_id: Number(whole.to), until, reason: 'staff_on_leave', move_lead: whole.move })
      toast.success(r.data.message); if (r.data.skipped.length) toast.error(`Not covered: ${r.data.skipped.map((x) => x.why).slice(0, 2).join(' · ')}`); void loadRunning(); load()
    } catch (e) { toast.error(getError(e)) } finally { setWholeBusy(false) }
  }
  const recallAll = async (g: Switched) => {
    if (!window.confirm(`Hand back all ${g.covers.length} lead(s) to ${g.name} now?`)) return
    let ok = 0
    for (const c of g.covers) { try { await leadHandoverApi.recall(c.id); ok++ } catch (e) { toast.error(`${c.lead_name}: ${getError(e)}`) } }
    if (ok) toast.success(`Handed back ${ok} lead(s)`); void loadRunning(); load()
  }
  const doExtend = async () => { if (!extendId || !extendOn) return; try { toast.success((await leadHandoverApi.extend(extendId, extendOn)).data.message); setExtendId(null); void loadRunning() } catch (e) { toast.error(getError(e)) } }

  const toggle = (u: number, id: number) => setPick((p) => { const s = new Set(p[u] ?? []); s.has(id) ? s.delete(id) : s.add(id); return { ...p, [u]: s } })
  const all = (a: Absent) => setPick((p) => ({ ...p, [a.user_id]: (p[a.user_id]?.size ?? 0) === a.items.length ? new Set() : new Set(a.items.map((i) => i.lead_id)) }))

  const doSwitch = async (a: Absent) => {
    const chosen = [...(pick[a.user_id] ?? [])]
    if (!to[a.user_id]) return toast.error('Choose who takes over.')
    setBusy(a.user_id)
    try {
      const r = await api.post('/leads/follow-up-cover/switch', { date, from_time: mode === 'datetime' ? fromTime || undefined : undefined, from_user_id: a.user_id, to_user_id: Number(to[a.user_id]), until: until || undefined, lead_ids: chosen.length ? chosen : undefined, move_lead: until ? moveLead[a.user_id] !== false : !!moveLead[a.user_id] })
      toast.success(r.data.message); if (r.data.skipped?.length) toast.error(`Not covered: ${r.data.skipped.map((x: { why: string }) => x.why).slice(0, 2).join(' · ')}`); load(); void loadRunning()
    } catch (e) { toast.error(getError(e)) } finally { setBusy(null) }
  }

  return (
    <div className="p-6 space-y-5 max-w-4xl">
      <div className="flex items-end justify-between flex-wrap gap-3">
        <div>
          <h1 className="page-title">🔄 Follow-up cover</h1>
          <p className="page-sub">Staff who are not in on this day, and the leads they had to follow up or contact. Switch them to someone who is present — for good, or "cover until" a day, after which the open follow-ups come back to them by themselves.</p>
        </div>
        <div className="flex items-end gap-2">
          <input type="date" className="input !w-auto" value={date} onChange={(e) => setDate(e.target.value)} />
          <label className="text-xs text-gray-500" title="Leave empty to switch for good">Cover until<input type="date" className="input !w-auto block mt-0.5" min={today()} value={until} onChange={(e) => setUntil(e.target.value)} /></label>
          {mode === 'datetime' && <label className="text-xs text-gray-500">From time<input type="time" className="input !w-auto block mt-0.5" value={fromTime} onChange={(e) => setFromTime(e.target.value)} /></label>}
        </div>
      </div>

      {forUser > 0 && (
        <div className="card" data-testid="cover-whole-leave">
          <div className="card-header"><h3 className="card-title">Cover all of {staff.find((x) => x.id === forUser)?.name ?? 'this person'}'s open leads</h3></div>
          <div className="card-body flex flex-wrap items-end gap-3">
            <label className="text-xs text-gray-500">Who covers<select className="input !w-auto block mt-0.5" value={whole.to} onChange={(e) => setWhole({ ...whole, to: e.target.value })}>
              <option value="">Choose staff…</option>{staff.filter((x) => x.id !== forUser).map((x) => <option key={x.id} value={x.id}>{x.name}</option>)}</select></label>
            <label className="text-xs text-gray-500">Until (last day)<input type="date" className="input !w-auto block mt-0.5" min={today()} value={until} onChange={(e) => setUntil(e.target.value)} /></label>
            <label className="flex items-center gap-1.5 text-xs text-gray-600"><input type="checkbox" checked={whole.move} onChange={(e) => setWhole({ ...whole, move: e.target.checked })} /> Move the leads too (so they can open them)</label>
            <Button loading={wholeBusy} onClick={coverWhole}>Cover everything</Button>
          </div>
          <p className="px-5 pb-3 text-xs text-gray-400">Every open lead they hold, not only today's follow-ups. Open follow-ups come back to them when the cover ends; leads already won or lost are left alone.</p>
        </div>
      )}

      {loading ? <div className="flex justify-center py-16"><Spinner size="lg" /></div> : !data || data.absent.length === 0 ? (
        <div className="card p-8 text-center text-sm text-gray-500">✅ Nobody who is absent has follow-ups left to switch on {fmt.date(date)}{mode === 'datetime' && fromTime ? ` from ${fromTime}` : ''}.</div>
      ) : data.absent.map((a) => {
        const chosen = pick[a.user_id]?.size ?? 0
        return (
          <div key={a.user_id} className="card" data-testid="cover-card">
            <div className="card-header flex items-center justify-between">
              <h3 className="card-title">{a.name} <span className={`badge ${a.on_leave ? 'badge-yellow' : 'badge-red'} ml-2`}>{a.on_leave ? 'On leave' : 'Not clocked in'}</span></h3>
              <button className="text-xs text-brand-600 hover:underline" onClick={() => all(a)}>{chosen === a.items.length ? 'Clear' : 'Select all'}</button>
            </div>
            <ul className="divide-y divide-gray-100">
              {a.items.map((i) => (
                <li key={`${i.lead_id}-${i.task_id ?? 'c'}`} className="flex items-start gap-3 px-5 py-2.5">
                  <input type="checkbox" className="mt-1" checked={pick[a.user_id]?.has(i.lead_id) ?? false} onChange={() => toggle(a.user_id, i.lead_id)} />
                  <div className="flex-1 min-w-0">
                    <p className="text-sm font-medium text-gray-900">{i.name} <span className="text-xs text-gray-400 font-normal">{i.phone}</span></p>
                    <p className="text-xs text-gray-500">{i.kind}{i.due_at && mode === 'datetime' ? ` · ${new Date(i.due_at).toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' })}` : ''} · {stageConfig[i.stage].label}
                      {i.priority && <> · <span className={`badge ${priorityConfig[i.priority].badge}`}>{priorityConfig[i.priority].label}</span></>}</p>
                    {i.note && <p className="text-xs text-gray-600 mt-0.5">“{i.note}”</p>}
                  </div>
                </li>
              ))}
            </ul>
            <div className="card-body border-t border-gray-100 flex flex-wrap items-center gap-3">
              <select className="input !w-auto" value={to[a.user_id] ?? ''} onChange={(e) => setTo({ ...to, [a.user_id]: e.target.value })}>
                <option value="">Switch to… (present staff)</option>
                {(data.present ?? []).filter((p) => p.id !== a.user_id).map((p) => <option key={p.id} value={p.id}>{p.name}</option>)}
              </select>
              <label className="flex items-center gap-1.5 text-xs text-gray-600">
                <input type="checkbox" checked={until ? moveLead[a.user_id] !== false : !!moveLead[a.user_id]} onChange={(e) => setMoveLead({ ...moveLead, [a.user_id]: e.target.checked })} /> {until ? 'Move the lead too (so they can open it)' : 'Also move the lead to them'}
              </label>
              <Button className="ml-auto" loading={busy === a.user_id} onClick={() => doSwitch(a)}>{chosen ? `Switch ${chosen} lead${chosen === 1 ? '' : 's'}` : 'Switch all'}</Button>
            </div>
          </div>
        )
      })}
      {(data?.switched ?? []).length > 0 && (
        <div className="space-y-3" data-testid="switched-covers">
          <h3 className="text-sm font-semibold text-gray-800">Already switched</h3>
          {(data?.switched ?? []).map((g) => (
            <div key={g.user_id} className="card">
              <div className="card-header flex items-center justify-between">
                <h3 className="card-title">{g.name} <span className={`badge ${g.on_leave ? 'badge-yellow' : 'badge-red'} ml-2`}>{g.on_leave ? 'On leave' : 'Not clocked in'}</span> <span className="badge badge-gray ml-1">{g.covers.length}</span></h3>
                <button className="text-xs text-brand-600 hover:underline" onClick={() => void recallAll(g)}>Hand all back</button>
              </div>
              <ul className="divide-y divide-gray-100">
                {g.covers.map((h) => (
                  <li key={h.id} className="flex flex-wrap items-center gap-3 px-5 py-2.5">
                    <div className="flex-1 min-w-0">
                      <p className="text-sm font-medium text-gray-900"><Link to={`/crm/leads/${h.lead_id}`} className="hover:underline">{h.lead_name}</Link></p>
                      <p className="text-xs text-gray-500">{g.name} → <b>{h.to?.name ?? '—'}</b> · until {h.ends_at ? fmt.date(h.ends_at as any) : '—'}{h.tasks ? ` · ${h.tasks} follow-up(s) moved` : ''}{h.status === 'to_decide' && <span className="badge badge-yellow ml-2">Waiting for a decision</span>}{h.due && <span className="badge badge-red ml-2">Ended — hand back</span>}</p>
                    </div>
                    {extendId === h.id ? (
                      <span className="flex items-center gap-2"><input type="date" className="input !w-auto" min={today()} value={extendOn} onChange={(e) => setExtendOn(e.target.value)} /><Button size="sm" onClick={async () => { await doExtend(); load() }}>Save</Button><button className="text-xs text-gray-500" onClick={() => setExtendId(null)}>Cancel</button></span>
                    ) : (
                      <span className="flex gap-2"><Button size="sm" variant="secondary" onClick={() => recall(h.id)}>Hand back now</Button><Button size="sm" variant="secondary" onClick={() => { setExtendId(h.id); setExtendOn(nextDay(h.ends_at)) }}>Extend</Button></span>
                    )}
                  </li>
                ))}
              </ul>
            </div>
          ))}
        </div>
      )}
      {running.length > 0 && (
        <div className="card" data-testid="running-covers">
          <div className="card-header"><h3 className="card-title">Cover in progress <span className="badge badge-gray ml-2">{running.length}</span></h3></div>
          <ul className="divide-y divide-gray-100">
            {running.map((h) => (
              <li key={h.id} className="flex flex-wrap items-center gap-3 px-5 py-2.5">
                <div className="flex-1 min-w-0">
                  <p className="text-sm font-medium text-gray-900"><Link to={`/crm/leads/${h.lead_id}`} className="hover:underline">{h.lead_name}</Link></p>
                  <p className="text-xs text-gray-500">{h.original_owner?.name ?? '—'} → <b>{h.to?.name}</b> · until {h.ends_at ? fmt.date(h.ends_at as any) : '—'}{h.due && <span className="badge badge-red ml-2">Ended — hand back</span>}</p>
                </div>
                {extendId === h.id ? (
                  <span className="flex items-center gap-2"><input type="date" className="input !w-auto" min={today()} value={extendOn} onChange={(e) => setExtendOn(e.target.value)} /><Button size="sm" onClick={doExtend}>Save</Button><button className="text-xs text-gray-400" onClick={() => setExtendId(null)}>Cancel</button></span>
                ) : (
                  <span className="flex gap-2"><Button size="sm" variant="secondary" onClick={() => recall(h.id)}>Hand back now</Button><Button size="sm" variant="secondary" onClick={() => { setExtendId(h.id); setExtendOn(nextDay(h.ends_at)) }}>Extend</Button></span>
                )}
              </li>
            ))}
          </ul>
        </div>
      )}
      {data && data.present.length === 0 && !loading && <p className="text-xs text-amber-700">Nobody has clocked in on this day yet, so there is no one to switch to.</p>}
    </div>
  )
}
