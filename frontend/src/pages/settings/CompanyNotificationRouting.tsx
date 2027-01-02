import { useCallback, useEffect, useMemo, useState } from 'react'
import toast from 'react-hot-toast'
import api from '@/api/client'
import { getError } from '@/utils'

type NType = { type: string; service: string; label: string; description: string; user_ids: number[]; default: boolean }
type Staff = { id: number; name: string; role: string | null }

/** Settings → Push → "Who gets which notification": per notification type, tick the staff who receive it (push + bell). Test reaches only them. */
export default function CompanyNotificationRouting() {
  const [types, setTypes] = useState<NType[]>([])
  const [staff, setStaff] = useState<Staff[]>([])
  const [ready, setReady] = useState(false)
  const [busy, setBusy] = useState<string | null>(null)

  const load = useCallback(async () => {
    try {
      const { data } = await api.get('/company-notifications')
      setTypes(data?.data?.types ?? [])
      setStaff(data?.data?.staff ?? [])
    } catch (e) { toast.error(getError(e)) } finally { setReady(true) }
  }, [])
  useEffect(() => { void load() }, [load])

  const services = useMemo(() => [...new Set(types.map(t => t.service))], [types])

  const toggle = async (t: NType, id: number) => {
    const next = t.user_ids.includes(id) ? t.user_ids.filter(x => x !== id) : [...t.user_ids, id]
    setTypes(list => list.map(x => x.type === t.type ? { ...x, user_ids: next, default: false } : x))
    try { await api.put(`/company-notifications/${t.type}`, { user_ids: next }) }
    catch (e) { toast.error(getError(e)); void load() }
  }

  const test = async (t: NType) => {
    setBusy(t.type)
    try {
      const { data } = await api.post(`/company-notifications/${t.type}/test`)
      const names: string[] = data?.data?.sent_to ?? []
      names.length ? toast.success(`Test sent to ${names.join(', ')}`) : toast.error('Nobody is set to receive this yet.')
    } catch (e) { toast.error(getError(e)) } finally { setBusy(null) }
  }

  if (!ready) return null
  return (
    <div className="card">
      <div className="card-header"><h3 className="card-title">Who gets which notification</h3></div>
      <div className="card-body space-y-5">
        <p className="text-sm text-gray-500">
          Pick the staff for each notification. Only they get the push and the dashboard bell — nobody else. Until you pick, it goes only to the people who manage company settings.
        </p>
        {services.map(service => (
          <div key={service} className="space-y-3">
            <h4 className="text-xs font-bold uppercase tracking-wide text-gray-400">{service}</h4>
            {types.filter(t => t.service === service).map(t => (
              <div key={t.type} className="rounded-lg border border-gray-200 p-3 space-y-2">
                <div className="flex items-start justify-between gap-3">
                  <div>
                    <p className="font-semibold text-sm">{t.label}</p>
                    <p className="text-xs text-gray-500">{t.description}</p>
                    {t.default ? <p className="text-xs text-amber-600 mt-1">Not set — going to the people who manage settings.</p> : null}
                  </div>
                  <button className="btn btn-secondary text-xs whitespace-nowrap" disabled={busy === t.type} onClick={() => test(t)}>
                    {busy === t.type ? 'Sending…' : 'Send test'}
                  </button>
                </div>
                <div className="flex flex-wrap gap-2">
                  {staff.map(s => {
                    const on = t.user_ids.includes(s.id)
                    return (
                      <button key={s.id} type="button" onClick={() => toggle(t, s.id)}
                        className={`px-2.5 py-1 rounded-full text-xs border ${on ? 'bg-indigo-600 text-white border-indigo-600' : 'bg-white text-gray-600 border-gray-300'}`}>
                        {on ? '✓ ' : ''}{s.name}{s.role ? ` · ${s.role}` : ''}
                      </button>
                    )
                  })}
                </div>
              </div>
            ))}
          </div>
        ))}
      </div>
    </div>
  )
}
