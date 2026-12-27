// src/pages/superadmin/ServiceRequestsPage.tsx — what companies asked for from their "Services & Pricing" page
import { useEffect, useState, useCallback } from 'react'
import { serviceRequestApi } from '@/api'
import { Badge, Button, Drawer, Input, Select, Textarea, EmptyState, ConfirmModal, Pagination, TableSkeleton } from '@/components/ui'
import { inr } from '@/lib/salesPricing'
import { getError } from '@/utils'
import toast from 'react-hot-toast'

const STATUSES = [
  { value: 'new', label: 'New', variant: 'blue' }, { value: 'contacted', label: 'Contacted', variant: 'yellow' },
  { value: 'won', label: 'Won', variant: 'green' }, { value: 'lost', label: 'Lost', variant: 'red' },
] as const
const variantOf = (s: string) => STATUSES.find((x) => x.value === s)?.variant ?? 'gray'
const labelOf = (s: string) => STATUSES.find((x) => x.value === s)?.label ?? s
const waLink = (phone: string) => `https://wa.me/${phone.replace(/\D/g, '')}`

export default function ServiceRequestsPage() {
  const [rows, setRows] = useState<any[]>([])
  const [meta, setMeta] = useState<any>({ current_page: 1, last_page: 1, total: 0, per_page: 20 })
  const [counts, setCounts] = useState<Record<string, number>>({})
  const [staff, setStaff] = useState<{ id: number; name: string }[]>([])
  const [loading, setLoading] = useState(true)
  const [status, setStatus] = useState('')
  const [search, setSearch] = useState('')
  const [page, setPage] = useState(1)
  const [sel, setSel] = useState<any>(null)
  const [form, setForm] = useState({ status: 'new', assigned_to: '', notes: '' })
  const [saving, setSaving] = useState(false)
  const [del, setDel] = useState<any>(null)

  const load = useCallback(async () => {
    setLoading(true)
    try {
      const { data } = await serviceRequestApi.list({ page, status: status || undefined, search: search || undefined })
      setRows(data.requests.data); setMeta(data.requests); setCounts(data.counts); setStaff(data.staff)
    } catch (e) { toast.error(getError(e)) } finally { setLoading(false) }
  }, [page, status, search])
  useEffect(() => { const t = setTimeout(load, search ? 300 : 0); return () => clearTimeout(t) }, [load, search])

  const open = (r: any) => { setSel(r); setForm({ status: r.status, assigned_to: r.assigned_to ? String(r.assigned_to) : '', notes: r.notes ?? '' }) }
  const save = async () => {
    setSaving(true)
    try { await serviceRequestApi.update(sel.id, { status: form.status, assigned_to: form.assigned_to ? Number(form.assigned_to) : null, notes: form.notes || null }); toast.success('Request updated'); setSel(null); load() }
    catch (e) { toast.error(getError(e)) } finally { setSaving(false) }
  }
  const remove = async () => { try { await serviceRequestApi.remove(del.id); toast.success('Deleted'); setDel(null); setSel(null); load() } catch (e) { toast.error(getError(e)) } }

  return (
    <div className="space-y-5">
      <div>
        <h1 className="text-xl font-bold text-gray-900">Service Requests</h1>
        <p className="text-sm text-gray-500">Companies asking for a service, combo or add-on from their Services & Pricing page.</p>
      </div>

      <div className="grid grid-cols-2 gap-3 sm:grid-cols-4">
        {STATUSES.map((s) => (
          <button key={s.value} onClick={() => { setStatus(status === s.value ? '' : s.value); setPage(1) }} className={`card p-3 text-left transition ${status === s.value ? 'ring-2 ring-brand-500' : 'hover:shadow-md'}`}>
            <p className="text-2xl font-bold text-gray-900">{counts[s.value] ?? 0}</p><p className="text-xs text-gray-500">{s.label}</p>
          </button>))}
      </div>

      <div className="w-72"><Input placeholder="Search company, service or phone" value={search} onChange={(e) => { setSearch(e.target.value); setPage(1) }} /></div>

      {loading ? <TableSkeleton rows={6} cols={5} /> : rows.length === 0 ? <EmptyState title="No requests" desc="When a company presses Request on its Services & Pricing page, it shows up here." /> : (
        <div className="card overflow-x-auto">
          <table className="w-full text-sm">
            <thead><tr className="border-b border-gray-100 text-left text-xs text-gray-500"><th className="p-3">Company</th><th className="p-3">Asked for</th><th className="p-3">Contact</th><th className="p-3">When</th><th className="p-3">Status</th></tr></thead>
            <tbody>
              {rows.map((r) => (
                <tr key={r.id} className="cursor-pointer border-b border-gray-50 hover:bg-gray-50" onClick={() => open(r)}>
                  <td className="p-3"><p className="font-medium text-gray-900">{r.company?.name ?? `#${r.company_id}`}</p><p className="text-xs text-gray-500">{r.requester?.name}</p></td>
                  <td className="p-3"><p className="text-gray-900">{r.item_name}</p><p className="text-xs capitalize text-gray-400">{r.kind}{r.quoted_price != null && ` · ${inr(r.quoted_price)}/mo ${r.billing ?? ''}`}</p></td>
                  <td className="p-3 text-gray-700">{r.phone}<p className="text-xs text-gray-400">{r.preferred_time}</p></td>
                  <td className="p-3 text-xs text-gray-500">{new Date(r.created_at).toLocaleString()}</td>
                  <td className="p-3"><Badge variant={variantOf(r.status)}>{labelOf(r.status)}</Badge></td>
                </tr>))}
            </tbody>
          </table>
        </div>)}
      <Pagination page={meta.current_page} lastPage={meta.last_page} total={meta.total} perPage={meta.per_page} onChange={setPage} />

      <Drawer open={!!sel} onClose={() => setSel(null)} title={sel ? `${sel.item_name} — ${sel.company?.name ?? ''}` : ''}
        footer={<><Button variant="danger" onClick={() => setDel(sel)}>Delete</Button><Button onClick={save} loading={saving}>Save</Button></>}>
        {sel && (
          <div className="space-y-4">
            <div className="rounded-lg bg-gray-50 p-3 text-sm text-gray-700">
              <p><b>{sel.requester?.name}</b> · {sel.requester?.email}</p>
              <p>{sel.phone} {sel.preferred_time && <span className="text-gray-400">· {sel.preferred_time}</span>}</p>
              {sel.quoted_price != null && <p className="mt-1">Saw {inr(sel.quoted_price)}/month on the {sel.billing} plan + GST</p>}
              {sel.message && <p className="mt-2 whitespace-pre-wrap text-gray-600">“{sel.message}”</p>}
              <div className="mt-2 flex gap-2">
                <a className="btn btn-secondary btn-sm" href={waLink(sel.phone)} target="_blank" rel="noreferrer">💬 WhatsApp</a>
                <a className="btn btn-secondary btn-sm" href={`tel:${sel.phone}`}>📞 Call</a>
              </div>
            </div>
            <Select label="Status" value={form.status} onChange={(e) => setForm({ ...form, status: e.target.value })} options={STATUSES.map((s) => ({ value: s.value, label: s.label }))} />
            <Select label="Assigned to" value={form.assigned_to} onChange={(e) => setForm({ ...form, assigned_to: e.target.value })} options={[{ value: '', label: 'Unassigned' }, ...staff.map((s) => ({ value: s.id, label: s.name }))]} />
            <Textarea label="Notes" rows={4} value={form.notes} onChange={(e) => setForm({ ...form, notes: e.target.value })} />
          </div>)}
      </Drawer>
      <ConfirmModal open={!!del} title="Delete request?" message="This removes it for good." confirmLabel="Delete" onConfirm={remove} onCancel={() => setDel(null)} />
    </div>
  )
}
