import { useCallback, useEffect, useState } from 'react'
import { confirmDialog } from '@/lib/confirmDialog'
import { api } from '@/api/client'
import toast from 'react-hot-toast'
import { getError } from '@/utils'
import { InfoDrawer, GuideItem } from './HowItWorks'

type Filters = {
  lead_stage?: string
  score_min?: string
  label_id?: string
  label_ids?: number[]
  label_match?: 'any' | 'all'
  source?: string
  created_from?: string
  created_to?: string
  opted_in?: string
  has_leads?: boolean
  last_message_days?: string
}
type Segment = {
  id: number
  name: string
  description: string | null
  filters: Filters
  is_shared: boolean
  contact_count?: number
}
type Label = { id: number; name: string }
type SampleContact = { id: number; name: string | null; phone: string; lead_stage: string | null; lead_score: number | null }

const emptyForm = (): { name: string; description: string; is_shared: boolean; filters: Filters } => ({
  name: '', description: '', is_shared: true, filters: {},
})

export default function SegmentsPage() {
  const [segments, setSegments] = useState<Segment[]>([])
  const [labels, setLabels] = useState<Label[]>([])
  const [loading, setLoading] = useState(true)
  const [modal, setModal] = useState(false)
  const [editId, setEditId] = useState<number | null>(null)
  const [form, setForm] = useState(emptyForm())
  const [preview, setPreview] = useState<{ count: number; sample: SampleContact[] } | null>(null)
  const [viewing, setViewing] = useState<Segment | null>(null)
  const [sampleBusy, setSampleBusy] = useState(false)

  const load = useCallback(() => {
    setLoading(true)
    api.get('/crm/segments').then(r => setSegments(Array.isArray(r.data?.data) ? r.data.data : [])).finally(() => setLoading(false))
  }, [])
  useEffect(() => { load() }, [load])
  useEffect(() => {
    api.get('/labels').then(r => setLabels(Array.isArray(r.data?.labels) ? r.data.labels : Array.isArray(r.data?.data) ? r.data.data : [])).catch(() => {})
  }, [])

  // sample data: a few example smart lists (named "Sample — …"); removing them never touches your own segments
  const hasSample = segments.some(s => s.name.startsWith('Sample — '))
  const sample = async (add: boolean) => {
    if (!add && !(await confirmDialog('Remove the sample segments? Your own segments are not touched.'))) return
    setSampleBusy(true)
    try {
      const r = add ? await api.post('/crm/segments/sample') : await api.delete('/crm/segments/sample')
      toast.success(r.data?.message ?? (add ? 'Sample segments added.' : 'Sample segments removed.'))
      load()
    } catch (e) { toast.error(getError(e)) } finally { setSampleBusy(false) }
  }

  const setFilter = (k: keyof Filters, v: string | boolean | number[]) =>
    setForm(p => ({ ...p, filters: { ...p.filters, [k]: v === '' || v === false || (Array.isArray(v) && v.length === 0) ? undefined : v } }))
  const toggleLabel = (id: number) => setFilter('label_ids', (form.filters.label_ids ?? []).includes(id) ? (form.filters.label_ids ?? []).filter(x => x !== id) : [...(form.filters.label_ids ?? []), id])
  const [sources, setSources] = useState<Record<string, { label: string; icon: string }>>({})
  useEffect(() => { api.get('/leads/sources').then(r => setSources(r.data.sources ?? {})).catch(() => undefined) }, [])

  const openCreate = () => { setEditId(null); setForm(emptyForm()); setPreview(null); setModal(true) }
  const openEdit = (s: Segment) => {
    setEditId(s.id)
    setForm({ name: s.name, description: s.description ?? '', is_shared: s.is_shared,
      // an older segment with the single "label" filter opens as that one label in the new multi-label picker
      filters: { ...(s.filters ?? {}), label_id: undefined, label_ids: s.filters?.label_ids ?? (s.filters?.label_id ? [Number(s.filters.label_id)] : undefined) } })
    setPreview(null); setModal(true)
  }

  const runPreview = async () => {
    try { const r = await api.post('/crm/segments/preview', { filters: form.filters }); setPreview(r.data) }
    catch (e) { toast.error(getError(e)) }
  }

  const save = async () => {
    if (!form.name.trim()) { toast.error('Name is required.'); return }
    try {
      const payload = { name: form.name.trim(), description: form.description || null, is_shared: form.is_shared, filters: form.filters }
      if (editId) await api.patch(`/crm/segments/${editId}`, payload)
      else await api.post('/crm/segments', payload)
      setModal(false); load()
      toast.success(editId ? 'Segment updated.' : 'Segment created.')
    } catch (e) { toast.error(getError(e)) }
  }

  const remove = async (id: number) => {
    if (!(await confirmDialog('Delete this segment?'))) return
    try { await api.delete(`/crm/segments/${id}`); load() } catch (e) { toast.error(getError(e)) }
  }

  const viewContacts = async (s: Segment) => {
    setViewing(s); setPreview(null)
    try { const r = await api.post('/crm/segments/preview', { filters: s.filters }); setPreview(r.data) }
    catch (e) { toast.error(getError(e)); setViewing(null) }
  }

  const inp = 'w-full border border-gray-300 rounded-lg px-3 py-2 text-sm'

  return (
    <div className="p-6 space-y-5 ">
      <div className="flex items-end justify-between flex-wrap gap-3">
        <div>
          <div className="flex items-center gap-2"><h1 className="page-title">🧩 Segments</h1><InfoDrawer title="How segments work">
        <div className="rounded-lg bg-indigo-50 px-3 py-2 text-indigo-900"><b>What is this page for?</b><br />Use segments to find the right group of contacts in one click — and to send a campaign or follow up with exactly those people — without filtering every time.</div>
        <p>A <b>segment</b> is a saved filter over your contacts — a smart list that updates itself. You describe who you want once (for example “opted-in contacts who messaged in the last 7 days”) and the segment always shows the people who match <i>right now</i>. The big number on each card is that live count.</p>
        <div className="space-y-1.5">
          <GuideItem label="Lead stage">Only contacts at this stage (new, contacted, interested, qualified, converted, lost).</GuideItem>
          <GuideItem label="Min lead score">Only contacts whose score is at least this number.</GuideItem>
          <GuideItem label="Label">Only contacts with this label.</GuideItem>
          <GuideItem label="Opted in">Yes = contacts who agreed to receive your messages; No = those who have not.</GuideItem>
          <GuideItem label="Has leads">Tick it to keep only contacts who already have at least one lead.</GuideItem>
          <GuideItem label="Messaged in last (days)">Only contacts who wrote to you recently.</GuideItem>
        </div>
        <ul className="list-disc space-y-1 pl-5 text-gray-600">
          <li>Filters you fill in are combined — a contact must match <b>all</b> of them. Leave a filter empty to ignore it.</li>
          <li>Use <b>Preview</b> while building a segment to see how many contacts match and a sample of them before you save.</li>
          <li>Press <b>View contacts</b> on a segment to see up to 20 of the people in it. <b>Edit</b> changes its filters or name; <b>Delete</b> removes the segment only — never the contacts.</li>
          <li>Tick <b>Shared with team</b> so everyone in your company can see and edit it; leave it unticked to keep it private to you.</li>
          <li>New here? <b>Add sample data</b> creates a few ready-made segments to look at; <b>Remove sample data</b> clears only those.</li>
        </ul>
        </InfoDrawer></div>
          <p className="page-sub">Saved smart lists — reusable dynamic contact filters</p>
        </div>
        <div className="flex items-center gap-2">
          {hasSample
            ? <button data-testid="sample-remove" disabled={sampleBusy} onClick={() => sample(false)} className="px-3 py-2 border border-gray-300 text-gray-600 rounded-lg text-sm hover:bg-gray-50 disabled:opacity-50">Remove sample data</button>
            : <button data-testid="sample-add" disabled={sampleBusy} onClick={() => sample(true)} className="px-3 py-2 border border-indigo-300 text-indigo-700 rounded-lg text-sm hover:bg-indigo-50 disabled:opacity-50">{sampleBusy ? 'Adding…' : '✨ Add sample data'}</button>}
          <button onClick={openCreate} className="px-4 py-2 bg-indigo-600 text-white rounded-lg text-sm font-medium hover:bg-indigo-700">+ New Segment</button>
        </div>
      </div>


      {loading ? (
        <div className="text-center py-16 text-gray-400">Loading…</div>
      ) : segments.length === 0 ? (
        <div data-testid="sample-hint" className="text-center py-16 text-gray-400"><div className="text-4xl mb-3">🧩</div>No segments yet.<div className="text-sm mt-1">Click <b className="text-indigo-600">Add sample data</b> above to see a few example smart lists.</div></div>
      ) : (
        <div className="grid sm:grid-cols-2 gap-3">
          {segments.map(s => (
            <div key={s.id} className="bg-white border border-gray-200 rounded-xl p-4">
              <div className="flex items-start justify-between">
                <div>
                  <div className="font-medium text-gray-900">{s.name}</div>
                  {s.description && <div className="text-xs text-gray-500 mt-0.5">{s.description}</div>}
                </div>
                <span className="text-lg font-bold text-indigo-600 tabular-nums">{s.contact_count ?? '—'}</span>
              </div>
              <div className="flex gap-2 mt-3 text-xs">
                <button onClick={() => viewContacts(s)} className="text-indigo-600 hover:underline">View contacts</button>
                <button onClick={() => openEdit(s)} className="text-gray-500 hover:underline">Edit</button>
                <button onClick={() => remove(s.id)} className="text-gray-300 hover:text-red-500">Delete</button>
              </div>
            </div>
          ))}
        </div>
      )}

      {/* View contacts modal */}
      {viewing && (
        <div className="fixed inset-0 z-50 flex items-center justify-center bg-black/40" onClick={e => e.target === e.currentTarget && (setViewing(null), setPreview(null))}>
          <div className="bg-white rounded-2xl shadow-xl w-full max-w-md mx-4 max-h-[80vh] overflow-y-auto">
            <div className="p-5 border-b flex items-center justify-between">
              <h2 className="font-semibold text-gray-900">{viewing.name} · {preview?.count ?? '…'} contacts</h2>
              <button onClick={() => { setViewing(null); setPreview(null) }} className="text-gray-400 hover:text-gray-600 text-xl">&times;</button>
            </div>
            <div className="p-4">
              <p className="text-xs text-gray-400 mb-2">Showing up to 20</p>
              <div className="space-y-1">
                {(preview?.sample ?? []).map(c => (
                  <div key={c.id} className="flex justify-between text-sm border-b border-gray-50 py-1.5">
                    <span>{c.name || c.phone}</span>
                    <span className="text-xs text-gray-400">{c.lead_stage ?? '—'}{c.lead_score != null ? ` · ${c.lead_score}` : ''}</span>
                  </div>
                ))}
              </div>
            </div>
          </div>
        </div>
      )}

      {/* Create / edit modal */}
      {modal && (
        <div className="fixed inset-0 z-50 flex items-center justify-center bg-black/40">
          <div className="bg-white rounded-2xl shadow-xl w-full max-w-md mx-4 max-h-[90vh] overflow-y-auto">
            <div className="p-5 border-b flex items-center justify-between">
              <h2 className="font-semibold text-gray-900">{editId ? 'Edit Segment' : 'New Segment'}</h2>
              <button onClick={() => setModal(false)} className="text-gray-400 hover:text-gray-600 text-xl">&times;</button>
            </div>
            <div className="p-5 space-y-3">
              <input value={form.name} onChange={e => setForm(p => ({ ...p, name: e.target.value }))} placeholder="Segment name *" className={inp} />
              <input value={form.description} onChange={e => setForm(p => ({ ...p, description: e.target.value }))} placeholder="Description" className={inp} />

              <div className="text-xs font-semibold text-gray-500 pt-1">Filters</div>
              <div className="grid grid-cols-2 gap-3">
                <label className="text-xs text-gray-500">Lead stage
                  <input list="seg-stages" value={form.filters.lead_stage ?? ''} onChange={e => setFilter('lead_stage', e.target.value)} placeholder="any" className={`mt-1 ${inp}`} />
                  <datalist id="seg-stages">{['new', 'converted'].map(x => <option key={x} value={x} />)}</datalist>
                </label>
                <label className="text-xs text-gray-500">Min lead score
                  <input type="number" value={form.filters.score_min ?? ''} onChange={e => setFilter('score_min', e.target.value)} placeholder="any" className={`mt-1 ${inp}`} />
                </label>
                <div className="text-xs text-gray-500 col-span-2">
                  <div className="flex items-center justify-between">
                    <span>Labels</span>
                    <select value={form.filters.label_match ?? 'any'} onChange={e => setFilter('label_match', e.target.value)} className="border border-gray-200 rounded px-1.5 py-0.5 text-[11px]">
                      <option value="any">has any of these</option><option value="all">has all of these</option>
                    </select>
                  </div>
                  <div className="mt-1 flex flex-wrap gap-1.5 max-h-24 overflow-y-auto">
                    {labels.length === 0 && <span className="text-gray-400">No labels yet.</span>}
                    {labels.map(l => { const on = (form.filters.label_ids ?? []).includes(l.id); return (
                      <button key={l.id} type="button" onClick={() => toggleLabel(l.id)} className={`rounded-full border px-2.5 py-0.5 ${on ? 'border-indigo-500 bg-indigo-50 text-indigo-700' : 'border-gray-200 text-gray-500 hover:bg-gray-50'}`}>{l.name}</button>) })}
                  </div>
                </div>
                <label className="text-xs text-gray-500">Lead source
                  <select value={form.filters.source ?? ''} onChange={e => setFilter('source', e.target.value)} className={`mt-1 ${inp}`}>
                    <option value="">any</option>
                    {Object.entries(sources).map(([k, s]) => <option key={k} value={k}>{s.icon} {s.label}</option>)}
                  </select>
                </label>
                <div />
                <label className="text-xs text-gray-500">Added from
                  <input type="date" value={form.filters.created_from ?? ''} onChange={e => setFilter('created_from', e.target.value)} className={`mt-1 ${inp}`} />
                </label>
                <label className="text-xs text-gray-500">Added to
                  <input type="date" value={form.filters.created_to ?? ''} onChange={e => setFilter('created_to', e.target.value)} className={`mt-1 ${inp}`} />
                </label>
                <label className="text-xs text-gray-500">Messaging consent
                  <select value={form.filters.opted_in ?? ''} onChange={e => setFilter('opted_in', e.target.value)} className={`mt-1 ${inp}`}>
                    <option value="">any</option><option value="1">Opted in</option><option value="0">Opted out</option>
                  </select>
                </label>
                <label className="text-xs text-gray-500">Messaged in last (days)
                  <input type="number" value={form.filters.last_message_days ?? ''} onChange={e => setFilter('last_message_days', e.target.value)} placeholder="any" className={`mt-1 ${inp}`} />
                </label>
                <label className="text-xs text-gray-500 flex items-center gap-1.5 pt-5">
                  <input type="checkbox" checked={!!form.filters.has_leads} onChange={e => setFilter('has_leads', e.target.checked)} /> Has leads
                </label>
              </div>

              <label className="text-xs text-gray-500 flex items-center gap-1.5">
                <input type="checkbox" checked={form.is_shared} onChange={e => setForm(p => ({ ...p, is_shared: e.target.checked }))} /> Shared with team
              </label>

              <button onClick={runPreview} className="text-sm border border-indigo-200 text-indigo-700 rounded-lg px-3 py-1.5">Preview</button>
              {preview && <div className="text-sm text-gray-600">{preview.count} contacts match.</div>}
            </div>
            <div className="p-5 border-t flex justify-end gap-3">
              <button onClick={() => setModal(false)} className="px-4 py-2 border border-gray-300 rounded-lg text-sm">Cancel</button>
              <button onClick={save} className="px-4 py-2 bg-indigo-600 text-white rounded-lg text-sm font-medium">Save</button>
            </div>
          </div>
        </div>
      )}
    </div>
  )
}
