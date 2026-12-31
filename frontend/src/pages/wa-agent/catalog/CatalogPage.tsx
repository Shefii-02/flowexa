// Listings & Product Management — the live catalog the AI agent answers about and matches leads
// against (properties / clinic services / courses / products). Fields adapt to the chosen industry.
import { useEffect, useMemo, useState } from 'react'
import { Button, Input, Textarea, Badge, EmptyState, Modal, ConfirmModal } from '@/components/ui'
import { fmt, getError, downloadBlob } from '@/utils'
import toast from 'react-hot-toast'
import { usePermission } from '@/store'
import { catalogApi, type IndustryTemplate, type Listing, type AttributeField, type DriveFile } from './api'
import { ListSkeleton } from '@/components/ui'

type Draft = {
  id?: number
  type: string
  title: string
  description: string
  status: Listing['status']
  price: string
  price_unit: string
  incentive_percentage: string
  currency: string
  location: string
  attributes: Record<string, unknown>
  media: { url: string }[]
}

const emptyDraft = (type: string): Draft => ({
  type, title: '', description: '', status: 'active',
  price: '', price_unit: '', incentive_percentage: '', currency: 'INR', location: '', attributes: {}, media: [],
})

function AttrInput({ field, value, onChange }: { field: AttributeField; value: unknown; onChange: (v: unknown) => void }) {
  if (field.type === 'boolean') {
    return (
      <label className="flex items-center gap-2 text-sm">
        <input type="checkbox" checked={!!value} onChange={e => onChange(e.target.checked)} />
        {field.label}
      </label>
    )
  }
  if (field.type === 'enum') {
    return (
      <div>
        <label className="label">{field.label}{field.matchable && <span className="text-brand-500"> ·match</span>}</label>
        <select className="select" value={(value as string) ?? ''} onChange={e => onChange(e.target.value || undefined)}>
          <option value="">—</option>
          {(field.options ?? []).map(o => <option key={o} value={o}>{o}</option>)}
        </select>
      </div>
    )
  }
  return (
    <Input
      label={`${field.label}${field.matchable ? ' ·match' : ''}`}
      type={field.type === 'number' ? 'number' : 'text'}
      value={(value as string) ?? ''}
      onChange={e => onChange(field.type === 'number' ? (e.target.value === '' ? undefined : +e.target.value) : e.target.value || undefined)}
    />
  )
}

// Wording per business type — the stored value stays one of product | service | property | course
const WORDS: Record<string, { noun: string; price: string; location: string }> = {
  product:  { noun: 'product',  price: 'Price',        location: 'Location / store' },
  service:  { noun: 'service',  price: 'Fee / charge', location: 'Branch / location' },
  property: { noun: 'property', price: 'Price / rent', location: 'Location / area' },
  course:   { noun: 'course',   price: 'Course fee',   location: 'Centre / branch' },
}

export default function CatalogPage() {
  const [templates, setTemplates] = useState<Record<string, IndustryTemplate>>({})
  const [activeKey, setActiveKey] = useState('generic')
  const [listings, setListings] = useState<Listing[]>([])
  const [loading, setLoading] = useState(true)
  const [editor, setEditor] = useState<Draft | null>(null)
  const [customRows, setCustomRows] = useState<{ key: string; value: string }[]>([])
  const [saving, setSaving] = useState(false)
  const [deleteId, setDeleteId] = useState<number | null>(null)
  const [mediaUrl, setMediaUrl] = useState('')
  const [driveOn, setDriveOn] = useState(false)
  const [uploading, setUploading] = useState(false)
  const [drivePicker, setDrivePicker] = useState<DriveFile[] | null>(null)

  const [showImport, setShowImport] = useState(false)
  const [csvFile, setCsvFile] = useState<File | null>(null)
  const [importing, setImporting] = useState(false)
  const [onDuplicate, setOnDuplicate] = useState<'skip' | 'update'>('skip')
  const [importCols, setImportCols] = useState<{ column: string; label: string; required: boolean; help: string; example: string }[]>([])
  const [importResult, setImportResult] = useState<{ message: string; errors: string[]; warnings: string[] } | null>(null)
  const [exporting, setExporting] = useState(false)

  const template = templates[activeKey]
  const listingType = template?.listing_type ?? 'product'
  const words = WORDS[listingType] ?? WORDS.product
  const noun = words.noun

  const load = async () => {
    setLoading(true)
    try {
      const [t, l] = await Promise.all([catalogApi.templates(), catalogApi.list()])
      setTemplates(t.data.templates)
      setActiveKey(t.data.active)
      setListings(l.data.data ?? l.data ?? [])
    } catch (e) { toast.error(getError(e)) }
    finally { setLoading(false) }
  }
  useEffect(() => { void load() }, [])
  const canSeeGoogle = usePermission('integrations.view')   // the Drive picker needs it — without it the request is refused, so it is not made
  useEffect(() => {
    if (!canSeeGoogle) return
    catalogApi.googleStatus().then(r => setDriveOn(!!r.data.integration)).catch(() => setDriveOn(false))
  }, [canSeeGoogle])

  const addMedia = (url: string) => {
    if (url.trim() && editor) setEditor({ ...editor, media: [...editor.media, { url: url.trim() }] })
  }

  const uploadToDrive = async (file: File) => {
    setUploading(true)
    try {
      const r = await catalogApi.driveUpload(file)
      addMedia(r.data.file.download_url)
      toast.success('Uploaded to your Drive.')
    } catch (e) { toast.error(getError(e)) }
    finally { setUploading(false) }
  }

  const openDrivePicker = async () => {
    try { setDrivePicker((await catalogApi.driveFiles()).data.files) }
    catch (e) { toast.error(getError(e)) }
  }


  const save = async () => {
    if (!editor) return
    if (!editor.title.trim()) { toast.error('Give the listing a title.'); return }
    setSaving(true)
    try {
      const custom_fields = customRows
        .map(({ key, value }) => ({ key: key.trim(), value }))
        .filter(f => f.key)

      const payload = {
        ...editor,
        custom_fields,
        price: editor.price === '' ? null : +editor.price,
        price_unit: editor.price_unit || null,
        incentive_percentage: editor.incentive_percentage === '' ? null : +editor.incentive_percentage,
        media: editor.media.filter(m => m.url.trim()),
      }
      if (editor.id) { await catalogApi.update(editor.id, payload); toast.success('Updated.') }
      else { await catalogApi.create(payload); toast.success('Added.') }
      setEditor(null); void load()
    } catch (e) { toast.error(getError(e)) }
    finally { setSaving(false) }
  }

  const remove = async () => {
    if (!deleteId) return
    try { await catalogApi.remove(deleteId); toast.success('Deleted.'); setDeleteId(null); void load() }
    catch (e) { toast.error(getError(e)) }
  }

  const handleExport = async () => {
    setExporting(true)
    try {
      const { data } = await catalogApi.export({ type: listingType })
      downloadBlob(new Blob([data]), `${listingType}s.csv`)
      toast.success('Export downloaded.')
    } catch (e) { toast.error(getError(e)) }
    finally { setExporting(false) }
  }

  const openImport = () => {
    setShowImport(true); setImportResult(null); setCsvFile(null)
    catalogApi.importColumns().then(r => setImportCols(r.data.columns)).catch(() => setImportCols([]))
  }

  const handleImport = async () => {
    if (!csvFile) return
    setImporting(true)
    try {
      const { data } = await catalogApi.import(csvFile, onDuplicate)
      toast.success(data.message ?? 'Imported.')
      void load()
      // stay open when something needs the user's attention, so they can read what to fix
      if (data.errors?.length || data.warnings?.length) setImportResult({ message: data.message, errors: data.errors ?? [], warnings: data.warnings ?? [] })
      else { setShowImport(false); setCsvFile(null) }
    } catch (e) { toast.error(getError(e)) }
    finally { setImporting(false) }
  }

  // Built on the server from this company's business type, so the columns match what the importer reads.
  const downloadSampleCsv = async () => {
    try {
      const { data } = await catalogApi.importTemplate()
      downloadBlob(data, `${listingType}_import_sample.csv`)
    } catch (e) { toast.error(getError(e)) }
  }

  const toDraft = (l: Listing): Draft => ({
    id: l.id, type: l.type, title: l.title, description: l.description ?? '', status: l.status,
    price: l.price ?? '', price_unit: l.price_unit ?? '', incentive_percentage: (l as any).incentive_percentage ?? '', currency: l.currency, location: l.location ?? '',
    attributes: l.attributes ?? {}, media: (l.media ?? []).map(m => ({ url: m.url })),
  })

  const setAttr = (k: string, v: unknown) => setEditor(d => d && ({ ...d, attributes: { ...d.attributes, [k]: v } }))

  // Extra key/value pairs beyond the industry's fixed attribute_schema — e.g. a one-off spec a
  // particular listing needs that the shared schema doesn't cover. Stored in their own table
  // (listing_custom_fields) rather than inside `attributes`, so kept as a separate row list here
  // too and sent to the API as its own `custom_fields` field.
  const openEditor = (d: Draft, source?: Listing) => {
    setCustomRows((source?.custom_fields ?? []).map(f => ({ key: f.key, value: f.value ?? '' })))
    setEditor(d)
  }
  const addCustomRow = () => setCustomRows(rows => [...rows, { key: '', value: '' }])
  const updateCustomRow = (i: number, patch: Partial<{ key: string; value: string }>) =>
    setCustomRows(rows => rows.map((r, idx) => (idx === i ? { ...r, ...patch } : r)))
  const removeCustomRow = (i: number) => setCustomRows(rows => rows.filter((_, idx) => idx !== i))

  const shown = listings   // every item of the company, whatever its type — the catalog page used to hide items not matching the active industry template

  return (
    <div className="space-y-5">
      <div className="flex items-center gap-3">
        <div className="flex-1">
          <h1 className="page-title">Listings & Products</h1>
          <p className="page-sub">The live catalog your AI agent uses to answer queries and match leads</p>
        </div>
        {template && (
          <span className="text-xs px-3 py-1.5 rounded-lg bg-gray-100 text-gray-600" title="Set at signup — contact support to change">
            {template.name}
          </span>
        )}
        <Button variant="secondary" loading={exporting} onClick={handleExport}>↓ Export</Button>
        <Button variant="secondary" onClick={openImport}>↑ Import CSV</Button>
        <Button onClick={() => openEditor(emptyDraft(listingType))}>+ Add {noun}</Button>
      </div>

      {template && (
        <div className="card p-3 text-xs text-gray-500">
          <b className="text-gray-700">{template.name} template.</b> The agent asks: {template.question_flow.slice(0, 3).join(' → ')}…
          {' '}Qualifies a lead once it has: {template.qualification_fields.filter(f => f.required).map(f => f.label).join(', ')}.
        </div>
      )}

      {loading ? (
        <ListSkeleton rows={4} />
      ) : shown.length === 0 ? (
        <EmptyState icon="📦" title={`No ${noun}s yet`}
          desc="Add your catalog so the AI can answer accurately and match customer requirements"
          action={<Button onClick={() => openEditor(emptyDraft(listingType))}>Add {noun}</Button>} />
      ) : (
        <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
          {shown.map(l => (
            <div key={l.id} className="card p-4 flex flex-col">
              {l.media?.[0]?.url && <img src={l.media[0].url} alt="" className="w-full h-32 object-cover rounded-lg mb-2" />}
              <div className="flex items-start justify-between gap-2">
                <p className="font-medium text-sm text-gray-900">{l.title}</p>
                {l.type !== listingType && <Badge variant="gray">{l.type}</Badge>}
                <Badge variant={l.status === 'active' ? 'green' : l.status === 'sold' ? 'red' : 'gray'}>{l.status}</Badge>
              </div>
              {l.location && <p className="text-xs text-gray-400 mt-0.5">{l.location}</p>}
              {l.price && <p className="text-sm text-brand-600 mt-1">{fmt.number(+l.price)} {l.currency}{l.price_unit ? ` · ${l.price_unit}` : ''}</p>}
              <div className="flex flex-wrap gap-1 mt-2">
                {Object.entries(l.attributes ?? {}).slice(0, 4).map(([k, v]) => (
                  <span key={k} className="text-[11px] bg-gray-100 text-gray-500 rounded px-1.5 py-0.5">{k}: {String(v)}</span>
                ))}
                {(l.custom_fields ?? []).slice(0, 4).map(f => (
                  <span key={f.key} className="text-[11px] bg-brand-50 text-brand-600 rounded px-1.5 py-0.5">{f.key}: {f.value}</span>
                ))}
              </div>
              <div className="flex-1" />
              <div className="flex gap-3 mt-3 pt-2 border-t border-gray-100 text-xs">
                <button onClick={() => openEditor(toDraft(l), l)} className="text-brand-600 hover:underline">Edit</button>
                <button onClick={() => setDeleteId(l.id)} className="text-red-500 hover:underline ml-auto">Delete</button>
              </div>
            </div>
          ))}
        </div>
      )}

      {/* Editor */}
      <Modal open={editor !== null} onClose={() => setEditor(null)} size="lg"
        title={editor?.id ? 'Edit listing' : `New ${noun}`}
        footer={
          <div className="flex justify-end gap-2">
            <Button variant="secondary" onClick={() => setEditor(null)}>Cancel</Button>
            <Button onClick={save} loading={saving}>Save</Button>
          </div>
        }>
        {editor && (
          <div className="space-y-3">
            <Input label="Title *" value={editor.title} onChange={e => setEditor({ ...editor, title: e.target.value })} />
            <Textarea label="Description" rows={2} value={editor.description} onChange={e => setEditor({ ...editor, description: e.target.value })} />
            <div className="grid grid-cols-2 gap-3">
              <Input label={words.price} type="number" value={editor.price} onChange={e => setEditor({ ...editor, price: e.target.value })} />
              <Input label="Unit" value={editor.price_unit} onChange={e => setEditor({ ...editor, price_unit: e.target.value })} placeholder="total / per_month" />
              <Input label="Staff incentive %" type="number" value={editor.incentive_percentage} onChange={e => setEditor({ ...editor, incentive_percentage: e.target.value })} placeholder="e.g. 5 — overrides the rule" />
              <div>
                <label className="label">Status</label>
                <select className="select" value={editor.status} onChange={e => setEditor({ ...editor, status: e.target.value as Listing['status'] })}>
                  <option value="active">Active</option><option value="draft">Draft</option>
                  <option value="inactive">Inactive</option><option value="sold">Sold / filled</option>
                </select>
              </div>
            </div>
            <Input label={words.location} value={editor.location} onChange={e => setEditor({ ...editor, location: e.target.value })} />

            {template && template.attribute_schema.length > 0 && (
              <div className="rounded-lg border border-gray-200 p-3">
                <p className="text-xs font-medium text-gray-600 mb-2">{template.name} details</p>
                <div className="grid grid-cols-2 gap-3">
                  {template.attribute_schema.map(f => (
                    <AttrInput key={f.key} field={f} value={editor.attributes[f.key]} onChange={v => setAttr(f.key, v)} />
                  ))}
                </div>
              </div>
            )}

            <div className="rounded-lg border border-gray-200 p-3">
              <div className="flex items-center justify-between mb-2">
                <p className="text-xs font-medium text-gray-600">Custom fields</p>
                <button type="button" onClick={addCustomRow} className="text-xs text-brand-600 hover:underline">+ Add custom field</button>
              </div>
              {customRows.length === 0 ? (
                <p className="text-xs text-gray-400">Anything this listing needs that isn't already covered above — add your own name and value.</p>
              ) : (
                <div className="space-y-2">
                  {customRows.map((row, i) => (
                    <div key={i} className="flex gap-2 items-start">
                      <Input placeholder="Field name" value={row.key} onChange={e => updateCustomRow(i, { key: e.target.value })} className="flex-1" />
                      <Input placeholder="Value" value={row.value} onChange={e => updateCustomRow(i, { value: e.target.value })} className="flex-1" />
                      <button type="button" onClick={() => removeCustomRow(i)} className="text-red-500 text-xs hover:underline shrink-0 mt-2.5">Remove</button>
                    </div>
                  ))}
                </div>
              )}
            </div>

            <div>
              <label className="label">Photos / videos</label>
              <div className="flex flex-wrap gap-1.5 mb-1.5">
                {editor.media.map((m, i) => (
                  <span key={i} className="inline-flex items-center gap-1 bg-gray-100 text-xs rounded px-2 py-1">
                    {m.url.slice(0, 34)}…
                    <button onClick={() => setEditor({ ...editor, media: editor.media.filter((_, x) => x !== i) })}>×</button>
                  </span>
                ))}
                {editor.media.length === 0 && <span className="text-xs text-gray-400">None</span>}
              </div>
              <div className="flex gap-2">
                <Input value={mediaUrl} onChange={e => setMediaUrl(e.target.value)} placeholder="Paste an image/video URL" className="flex-1" />
                <Button variant="secondary" onClick={() => { addMedia(mediaUrl); setMediaUrl('') }}>Add URL</Button>
              </div>
              {driveOn && (
                <div className="flex items-center gap-3 mt-2 text-xs">
                  <label className="text-brand-600 hover:underline cursor-pointer">
                    {uploading ? 'Uploading…' : '⬆ Upload to Google Drive'}
                    <input type="file" accept="image/*,video/*" className="hidden" disabled={uploading}
                      onChange={e => { const f = e.target.files?.[0]; if (f) void uploadToDrive(f); e.target.value = '' }} />
                  </label>
                  <button onClick={openDrivePicker} className="text-gray-500 hover:underline">Pick from Drive</button>
                  <span className="text-gray-400">files stored in your Drive, not on our servers</span>
                </div>
              )}
            </div>
          </div>
        )}
      </Modal>

      <ConfirmModal open={deleteId !== null} title="Delete listing?" message="The AI will no longer surface it."
        onConfirm={remove} onCancel={() => setDeleteId(null)} />

      <Modal open={drivePicker !== null} onClose={() => setDrivePicker(null)} size="lg" title="Pick from Google Drive">
        {drivePicker && drivePicker.length === 0 ? (
          <p className="text-sm text-gray-400">No files in your Drive folder yet.</p>
        ) : (
          <div className="grid grid-cols-4 gap-2 max-h-[400px] overflow-y-auto">
            {(drivePicker ?? []).map(f => (
              <button key={f.id} type="button"
                onClick={() => { addMedia(f.download_url); setDrivePicker(null); toast.success('Added.') }}
                className="border border-gray-200 rounded-lg overflow-hidden hover:border-brand-400 text-left">
                {f.thumbnail
                  ? <img src={f.thumbnail} alt="" className="w-full h-20 object-cover" />
                  : <div className="w-full h-20 bg-gray-100 flex items-center justify-center text-xs text-gray-400">{f.mime?.split('/')[0]}</div>}
                <p className="text-[10px] p-1 truncate text-gray-500">{f.name}</p>
              </button>
            ))}
          </div>
        )}
      </Modal>

      {/* Import */}
      <Modal open={showImport} onClose={() => setShowImport(false)} title={`Import ${noun}s (CSV)`} size="md"
        footer={
          <>
            <Button variant="secondary" onClick={() => setShowImport(false)}>Cancel</Button>
            <Button onClick={handleImport} loading={importing} disabled={!csvFile}>Import</Button>
          </>
        }>
        <div className="space-y-4">
          <div className="flex items-center justify-between gap-3 bg-brand-50 border border-brand-100 rounded-lg px-3 py-2">
            <p className="text-xs text-gray-700">
              <b>1.</b> Download the sample for your business type (<b>{template?.name ?? 'your business'}</b>), <b>2.</b> fill in your {noun}s in Excel, <b>3.</b> save as CSV and upload it here.
            </p>
            <Button size="sm" variant="secondary" onClick={downloadSampleCsv}>↓ Sample CSV</Button>
          </div>

          <div className="bg-gray-50 border-2 border-dashed border-gray-200 rounded-xl p-5 text-center">
            <input type="file" accept=".csv,.txt" onChange={e => { setCsvFile(e.target.files?.[0] || null); setImportResult(null) }} className="hidden" id="listing-csv-input" />
            <label htmlFor="listing-csv-input" className="cursor-pointer">
              <p className="text-2xl mb-1">📂</p>
              <p className="text-sm font-medium text-gray-700">{csvFile ? csvFile.name : 'Click to select your filled CSV file'}</p>
              <p className="text-xs text-gray-400 mt-1">Only the <strong>title</strong> column is required.</p>
            </label>
          </div>

          <label className="text-xs text-gray-600 flex items-center gap-2">
            If a {noun} with the same title already exists:
            <select className="input !py-1 !text-xs w-44" value={onDuplicate} onChange={e => setOnDuplicate(e.target.value as 'skip' | 'update')}>
              <option value="skip">Skip it</option>
              <option value="update">Update it with the new values</option>
            </select>
          </label>

          {importResult && (
            <div className="border border-amber-200 bg-amber-50 rounded-lg p-3 text-xs space-y-1 max-h-40 overflow-y-auto">
              <p className="font-semibold text-amber-800">{importResult.message}</p>
              {importResult.errors.map((m, i) => <p key={`e${i}`} className="text-red-600">✗ {m}</p>)}
              {importResult.warnings.map((m, i) => <p key={`w${i}`} className="text-amber-700">! {m}</p>)}
            </div>
          )}

          {importCols.length > 0 && (
            <details className="text-xs">
              <summary className="cursor-pointer text-gray-600 font-medium">Columns for {template?.name ?? 'your business type'} ({importCols.length})</summary>
              <table className="w-full mt-2 text-[11px]">
                <thead><tr className="text-left text-gray-400"><th className="py-1 pr-2 font-medium">Column</th><th className="py-1 pr-2 font-medium">What to enter</th></tr></thead>
                <tbody>
                  {importCols.map(c => (
                    <tr key={c.column} className="border-t border-gray-100 align-top">
                      <td className="py-1 pr-2 font-mono text-gray-700 whitespace-nowrap">{c.column}{c.required && <span className="text-red-500"> *</span>}</td>
                      <td className="py-1 text-gray-500">{c.label}{c.help ? ` — ${c.help}` : ''}</td>
                    </tr>
                  ))}
                </tbody>
              </table>
              <p className="text-gray-400 mt-2">Need an extra field? Add a column named <code>custom:Field name</code>. Photo links go in <code>media_urls</code>, separated by <code>|</code>.</p>
            </details>
          )}
        </div>
      </Modal>
    </div>
  )
}
