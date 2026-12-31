// Website Chat Widget — configure the branded AI chat, grab the one-line embed, watch leads land.
import { useLimit } from '@/lib/planUsage'
import LimitBadge from '@/components/plan/LimitBadge'
import { useEffect, useState } from 'react'
import { Button, Input, Textarea, Badge, EmptyState, Modal, ConfirmModal } from '@/components/ui'
import { getError } from '@/utils'
import toast from 'react-hot-toast'
import api from '@/api/client'
import { useModule } from '@/store'
import { Link } from 'react-router-dom'
import { flowBuilderApi } from '@/api'
import { FlowImportExportModal } from '../../flow/components/FlowImportExportModal'
import { PermissionGate } from '@/components/ui/PermissionGate'
import { widgetApi, type ChatWidget } from './api'
import { widgetSlug } from './chats/util'
import { pid } from '@/lib/publicId'
import { ListSkeleton } from '@/components/ui'

type WaSession = { id: number; session_name: string; status: string }

type Draft = {
  id?: number
  name: string
  live_chat_enabled: boolean
  live_wait_seconds: string
  ai_fallback_enabled: boolean
  live_max_per_staff: string
  is_active: boolean
  agent_name: string
  greeting: string
  url_mode: 'all' | 'only' | 'hide'
  url_patterns: string
  primary_color: string
  text_color: string
  chat_bg: string
  chat_text_color: string
  position: 'right' | 'left' | 'right-center' | 'left-center'
  bottom_offset: string
  center_top: string
  center_bottom: string
  side_offset: string
  launcher_text: string
  launcher_style: 'button' | 'image' | 'image_text'
  launcher_image_url: string
  launcher_image_width: string
  launcher_image_meta: string   // e.g. "480×480 · 312 KB" — display only, not saved
  allowed_origins: string
  notify_emails: string
  notify_whatsapp: string
  wa_session_id: string
  flow_builder_id: string
}

const emptyDraft = (): Draft => ({
  name: 'Website chat', is_active: true, live_chat_enabled: false, live_wait_seconds: '90', ai_fallback_enabled: true, live_max_per_staff: '5', agent_name: 'Assistant',
  greeting: 'Hi! 👋 How can I help you today?', url_mode: 'all', url_patterns: '', primary_color: '#4f46e5', text_color: '#ffffff', chat_bg: '#f6f7f9', chat_text_color: '#1f2937', position: 'right', bottom_offset: '20', center_top: '20', center_bottom: '20', side_offset: '20',
  launcher_text: 'Chat with us', launcher_style: 'button', launcher_image_url: '', launcher_image_width: '64', launcher_image_meta: '', allowed_origins: '', notify_emails: '', notify_whatsapp: '', wa_session_id: '', flow_builder_id: '',
})

const MAX_LAUNCHER_KB = 2048
const kb = (b: number) => (b >= 1048576 ? `${(b / 1048576).toFixed(1)} MB` : `${Math.round(b / 1024)} KB`)

/** Launcher look: text button, GIF / image only, or both together — with the upload area and a live preview. */
function LauncherLook({ editor, setEditor }: { editor: Draft; setEditor: (d: Draft) => void }) {
  const [uploading, setUploading] = useState(false)
  const hasImg = !!editor.launcher_image_url
  const width = Math.min(240, Math.max(32, Number(editor.launcher_image_width) || 64))

  const upload = async (file: File | undefined) => {
    if (!file) return
    if (!/^image\/(gif|png|jpe?g|webp)$/.test(file.type)) return toast.error('Use a GIF, PNG, JPG or WebP image.')
    if (file.size > MAX_LAUNCHER_KB * 1024) return toast.error(`Image is ${kb(file.size)} — the limit is ${kb(MAX_LAUNCHER_KB * 1024)}.`)
    setUploading(true)
    try {
      const fd = new FormData(); fd.append('image', file)
      const { data } = await api.post('/widgets/launcher-image', fd, { headers: { 'Content-Type': 'multipart/form-data' } })
      setEditor({ ...editor, launcher_image_url: data.url, launcher_image_meta: `${data.width ?? '?'}×${data.height ?? '?'} px · ${kb(data.bytes ?? file.size)}`, launcher_style: editor.launcher_style === 'button' ? 'image' : editor.launcher_style })
      toast.success('Image uploaded — save the widget to apply it.')
    } catch (e) { toast.error(getError(e)) } finally { setUploading(false) }
  }

  const STYLES: { id: Draft['launcher_style']; label: string; hint: string }[] = [
    { id: 'button', label: 'Text button', hint: 'Icon + text' },
    { id: 'image', label: 'GIF / image', hint: 'Image only' },
    { id: 'image_text', label: 'Image + text', hint: 'Both together' },
  ]
  const style = hasImg ? editor.launcher_style : 'button'
  const textShown = style !== 'image'

  return (
    <div className="rounded-lg border border-gray-200 p-3 space-y-3">
      <label className="label">Launcher look (the button visitors click)</label>
      <div className="grid grid-cols-3 gap-2">
        {STYLES.map((o) => {
          const disabled = o.id !== 'button' && !hasImg
          return (
            <button key={o.id} type="button" disabled={disabled} onClick={() => setEditor({ ...editor, launcher_style: o.id })}
              className={`rounded-lg border px-2 py-2 text-left text-xs transition-colors ${style === o.id ? 'border-brand-600 bg-brand-50' : 'border-gray-200 hover:bg-gray-50'} ${disabled ? 'opacity-40 cursor-not-allowed' : ''}`}>
              <span className="block font-semibold text-gray-800">{o.label}</span><span className="text-gray-500">{o.hint}</span>
            </button>
          )
        })}
      </div>

      <div className="rounded-lg border border-dashed border-gray-300 bg-gray-50 p-3">
        <div className="flex items-start gap-3">
          {hasImg ? <img src={editor.launcher_image_url} alt="" className="h-14 w-14 shrink-0 rounded-lg border border-gray-200 bg-white object-contain" /> : <div className="flex h-14 w-14 shrink-0 items-center justify-center rounded-lg border border-gray-200 bg-white text-xl">🖼️</div>}
          <div className="min-w-0 flex-1 text-xs text-gray-600">
            <p className="font-medium text-gray-800">{hasImg ? 'GIF / image uploaded' : 'Upload a GIF or image'}</p>
            {hasImg && editor.launcher_image_meta && <p className="text-gray-500">{editor.launcher_image_meta}</p>}
            <p className="mt-1 text-[11px] text-gray-500">Recommended: square or wide, about <b>200×200 px</b> (up to 480 px). GIF, PNG, JPG or WebP · max <b>2 MB</b>. A transparent background looks best.</p>
          </div>
        </div>
        <div className="mt-2 flex items-center gap-3">
          <label className="btn-secondary cursor-pointer !px-3 !py-1.5 text-xs">
            {uploading ? 'Uploading…' : hasImg ? 'Replace' : 'Choose file'}
            <input type="file" accept="image/gif,image/png,image/jpeg,image/webp" className="hidden" disabled={uploading} onChange={(e) => { upload(e.target.files?.[0]); e.target.value = '' }} />
          </label>
          {hasImg && <button type="button" className="text-xs text-red-600 hover:underline" onClick={() => setEditor({ ...editor, launcher_image_url: '', launcher_image_meta: '', launcher_style: 'button' })}>Remove</button>}
        </div>
      </div>

      {hasImg && style !== 'button' && (
        <div>
          <label className="label">Image display width: {width}px</label>
          <input type="range" min={32} max={240} step={4} value={width} className="w-full" onChange={(e) => setEditor({ ...editor, launcher_image_width: e.target.value })} />
          <p className="text-[11px] text-gray-400">Height follows the image's own proportions.</p>
        </div>
      )}

      <div>
        <p className="text-[11px] text-gray-500 mb-1">Preview</p>
        <div className="flex min-h-[88px] items-center justify-end rounded-lg bg-gray-100 p-4">
          {style === 'image' ? (
            <img src={editor.launcher_image_url} alt="" style={{ width, height: 'auto' }} className="rounded-xl drop-shadow-lg" />
          ) : (
            <span className="inline-flex items-center gap-2 rounded-full font-semibold shadow-lg" style={{ background: editor.primary_color, color: editor.text_color, padding: style === 'image_text' ? '8px 18px 8px 10px' : '14px 18px', fontSize: 15 }}>
              {style === 'image_text' ? <img src={editor.launcher_image_url} alt="" style={{ width, height: 'auto' }} className="rounded-xl" /> : <svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" strokeWidth="2"><path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z" /></svg>}
              {textShown && editor.launcher_text}
            </span>
          )}
        </div>
      </div>
    </div>
  )
}

export default function WidgetPage() {
  const planLim = useLimit('website_widgets')
  const hasWaChat = useModule('wa_chat')   // WhatsApp numbers are only an optional extra for a widget — never ask for them without WA Chat
  const [widgets, setWidgets] = useState<ChatWidget[]>([])
  const [sessions, setSessions] = useState<WaSession[]>([])
  const [loading, setLoading] = useState(true)
  const [editor, setEditor] = useState<Draft | null>(null)
  const [saving, setSaving] = useState(false)
  const [aiConfigured, setAiConfigured] = useState(true)
  const [deleteId, setDeleteId] = useState<number | null>(null)
  const [flows, setFlows] = useState<{ id: number; name: string }[]>([])
  const [importOpen, setImportOpen] = useState(false)

  const loadFlows = async () => {
    try {
      const r = await flowBuilderApi.list()
      const rows = r.data?.builders ?? []
      setFlows(Array.isArray(rows) ? rows : [])
    } catch { /* flow list is optional here */ }
  }
  useEffect(() => { void loadFlows() }, [])

  const load = async () => {
    setLoading(true)
    try {
      const [r, sessRes] = await Promise.all([
        widgetApi.list(),
        hasWaChat ? api.get('/waha/sessions', { _quiet403: true } as any).catch(() => ({ data: { data: [] } })) : Promise.resolve({ data: { data: [] } }),
      ])
      setWidgets(r.data.widgets ?? [])
      setAiConfigured(r.data.ai_configured !== false)
      setSessions(sessRes.data?.data ?? [])
    } catch (e) { toast.error(getError(e)) }
    finally { setLoading(false) }
  }
  useEffect(() => { void load() }, [hasWaChat])

  const toDraft = (w: ChatWidget): Draft => ({
    id: w.id, name: w.name, is_active: w.is_active,
    live_chat_enabled: !!w.live_chat_enabled, live_wait_seconds: String(w.live_wait_seconds ?? 90), ai_fallback_enabled: w.ai_fallback_enabled !== false, live_max_per_staff: String(w.live_max_per_staff ?? 5),
    agent_name: w.agent_name, greeting: w.greeting,
    url_mode: w.branding?.url_mode ?? 'all',
    url_patterns: (w.branding?.url_patterns ?? []).join('\n'),
    primary_color: w.branding?.primary_color ?? '#4f46e5',
    text_color: w.branding?.text_color ?? '#ffffff',
    chat_bg: w.branding?.chat_bg ?? '#f6f7f9',
    chat_text_color: w.branding?.chat_text_color ?? '#1f2937',
    position: w.branding?.position ?? 'right',
    bottom_offset: String(w.branding?.bottom_offset ?? 20),
    center_top: String(w.branding?.center_top ?? w.branding?.center_gap ?? 20),
    center_bottom: String(w.branding?.center_bottom ?? w.branding?.center_gap ?? 20),
    side_offset: String(w.branding?.side_offset ?? 20),
    launcher_text: w.branding?.launcher_text ?? 'Chat with us',
    launcher_style: w.branding?.launcher_style ?? 'button',
    launcher_image_url: w.branding?.launcher_image_url ?? '',
    launcher_image_width: String(w.branding?.launcher_image_width ?? 64),
    launcher_image_meta: '',
    allowed_origins: (w.allowed_origins ?? []).join('\n'),
    notify_emails: (w.notify_emails ?? []).join(', '),
    notify_whatsapp: (w.notify_whatsapp ?? []).join(', '),
    wa_session_id: w.wa_session_id ?? '',
    flow_builder_id: w.flow_builder_id ? String(w.flow_builder_id) : '',
  })

  const save = async () => {
    if (!editor) return
    if (!editor.allowed_origins.split(/[\s,]+/).some(Boolean)) return toast.error('Add at least one allowed website domain (e.g. acme.com).')
    setSaving(true)
    try {
      const payload = {
        name: editor.name,
        is_active: editor.is_active,
        live_chat_enabled: editor.live_chat_enabled,
        live_wait_seconds: Number(editor.live_wait_seconds) || 90,
        ai_fallback_enabled: aiConfigured && editor.ai_fallback_enabled,
        live_max_per_staff: Number(editor.live_max_per_staff) || 5,
        agent_name: editor.agent_name,
        greeting: editor.greeting,
        branding: { url_mode: editor.url_mode, url_patterns: editor.url_patterns.split(/[\n,]+/).map(x => x.trim()).filter(Boolean), primary_color: editor.primary_color, text_color: editor.text_color, chat_bg: editor.chat_bg, chat_text_color: editor.chat_text_color, position: editor.position, bottom_offset: Number(editor.bottom_offset) || 0, center_top: Number(editor.center_top) || 0, center_bottom: Number(editor.center_bottom) || 0, side_offset: Number(editor.side_offset) || 0, launcher_text: editor.launcher_text, launcher_style: editor.launcher_image_url ? editor.launcher_style : 'button', launcher_image_url: editor.launcher_image_url || null, launcher_image_width: Math.min(240, Math.max(32, Number(editor.launcher_image_width) || 64)) },
        allowed_origins: editor.allowed_origins.split(/[\s,]+/).map(s => s.trim()).filter(Boolean),
        notify_emails: editor.notify_emails.split(/[\s,]+/).map(s => s.trim()).filter(Boolean),
        notify_whatsapp: editor.notify_whatsapp.split(/[\s,]+/).map(s => s.trim()).filter(Boolean),
        wa_session_id: editor.wa_session_id || null,
        flow_builder_id: editor.flow_builder_id ? Number(editor.flow_builder_id) : null,
      }
      if (editor.id) { await widgetApi.update(editor.id, payload); toast.success('Saved.') }
      else { await widgetApi.create(payload); toast.success('Widget created.') }
      setEditor(null); void load()
    } catch (e) { toast.error(getError(e)) }
    finally { setSaving(false) }
  }

  const remove = async () => {
    if (!deleteId) return
    try { await widgetApi.remove(deleteId); toast.success('Deleted.'); setDeleteId(null); void load() }
    catch (e) { toast.error(getError(e)) }
  }

  const copy = (text: string) => { navigator.clipboard.writeText(text); toast.success('Copied to clipboard') }

  return (
    <div className="space-y-5">
      <div className="flex items-center gap-3">
        <div className="flex-1">
          <h1 className="page-title">Website Chat Widget</h1>
          <p className="page-sub">One line of code. Visitors chat, the AI qualifies the lead, your team gets alerted.</p>
        </div>
        <div className="flex items-center gap-2"><LimitBadge resource="website_widgets" /><Button onClick={() => planLim.guard() && setEditor(emptyDraft())}>+ New widget</Button></div>
      </div>

      <PermissionGate permission="widget_chat.handle">
        <Link to="/website-widget/chats" className="card p-4 flex items-center gap-4 hover:shadow-md transition group">
          <div className="w-11 h-11 rounded-xl bg-brand-50 grid place-items-center text-xl">💬</div>
          <div className="flex-1">
            <div className="font-semibold text-sm">Website chats</div>
            <div className="text-xs text-gray-500">Realtime inbox — handle up to 4 visitors side by side.</div>
          </div>
          <span className="text-brand-600 text-sm font-medium group-hover:translate-x-0.5 transition">Open →</span>
        </Link>
      </PermissionGate>
      <div className="grid sm:grid-cols-2 gap-3">
        <PermissionGate permission="widget_chat.handle">
          <Link to="/website-widget/leads" className="card p-4 flex items-center gap-3 hover:shadow-md transition">
            <span className="text-xl">🎯</span><span className="flex-1"><span className="block font-semibold text-sm">Widget leads</span><span className="block text-xs text-gray-500">Visitors who left their details — move them to the leads table.</span></span><span className="text-brand-600 text-sm">Open →</span>
          </Link>
        </PermissionGate>
        <PermissionGate permission="widget_chat.review">
          <Link to="/website-widget/analytics" className="card p-4 flex items-center gap-3 hover:shadow-md transition">
            <span className="text-xl">📊</span><span className="flex-1"><span className="block font-semibold text-sm">Chat analytics &amp; review</span><span className="block text-xs text-gray-500">How the chat is doing, and chats visitors were unhappy with.</span></span><span className="text-brand-600 text-sm">Open →</span>
          </Link>
        </PermissionGate>
      </div>

      {loading ? (
        <ListSkeleton rows={4} />
      ) : widgets.length === 0 ? (
        <EmptyState icon="💬" title="No widget yet"
          desc="Create one, paste the snippet on your site, and start capturing leads"
          action={<Button onClick={() => planLim.guard() && setEditor(emptyDraft())}>Create widget</Button>} />
      ) : (
        <div className="grid gap-4">
          {widgets.map(w => (
            <div key={w.id} className="card p-5">
              <div className="flex items-start gap-3">
                <div className="flex-1">
                  <div className="flex items-center gap-2">
                    <p className="font-semibold text-gray-900">{w.name}</p>
                    <Badge variant={w.is_active ? 'green' : 'gray'}>{w.is_active ? 'Live' : 'Off'}</Badge>
                  </div>
                  <p className="text-xs text-gray-400 mt-0.5">
                    Agent “{w.agent_name}” · {w.conversations_count} chats · <span className="text-brand-600 font-medium">{w.leads_count} {w.leads_count === 1 ? 'lead' : 'leads'}</span>
                  </p>
                </div>
                <div className="flex gap-3 text-xs">
                  <Link to={`/website-widget/${widgetSlug(w.name) || w.id}/chats`} className="text-brand-600 hover:underline">Conversations</Link>
                  <button onClick={() => setEditor(toDraft(w))} className="text-gray-500 hover:underline">Edit</button>
                  <button onClick={() => setDeleteId(w.id)} className="text-red-500 hover:underline">Delete</button>
                </div>
              </div>
              <div className="mt-3 bg-gray-900 text-gray-100 rounded-lg p-3 flex items-center gap-2">
                <code className="text-xs flex-1 overflow-x-auto whitespace-nowrap">{w.embed_snippet}</code>
                <button onClick={() => copy(w.embed_snippet)} className="text-xs bg-white/10 hover:bg-white/20 rounded px-2 py-1">Copy</button>
              </div>
              <p className="text-xs text-gray-400 mt-1.5">Paste this just before <code>&lt;/body&gt;</code> on every page you want the chat on.</p>
            </div>
          ))}
        </div>
      )}

      {/* Editor */}
      <Modal open={editor !== null} onClose={() => setEditor(null)} size="lg"
        title={editor?.id ? 'Edit widget' : 'New widget'}
        footer={
          <div className="flex justify-end gap-2">
            <Button variant="secondary" onClick={() => setEditor(null)}>Cancel</Button>
            <Button onClick={save} loading={saving}>Save</Button>
          </div>
        }>
        {editor && (
          <div className="space-y-3">
            <div className="grid grid-cols-2 gap-3">
              <Input label="Internal name" value={editor.name} onChange={e => setEditor({ ...editor, name: e.target.value })} />
            </div>
            <div className="grid grid-cols-2 gap-3">
              <Input label="Agent display name" value={editor.agent_name} onChange={e => setEditor({ ...editor, agent_name: e.target.value })} />
              <Input label="Launcher button text" value={editor.launcher_text} onChange={e => setEditor({ ...editor, launcher_text: e.target.value })} />
            </div>
            <LauncherLook editor={editor} setEditor={setEditor} />
            <div className="rounded-lg border border-gray-200 p-3 space-y-2">
              <label className="label">Which pages show the widget?</label>
              <select className="select" value={editor.url_mode} onChange={e => setEditor({ ...editor, url_mode: e.target.value as Draft['url_mode'] })}>
                <option value="all">Every page of the site</option>
                <option value="only">Only on these pages</option>
                <option value="hide">Every page except these</option>
              </select>
              {editor.url_mode !== 'all' && (
                <>
                  <Textarea label={editor.url_mode === 'only' ? 'Show only on (one per line)' : 'Hide on (one per line)'} rows={3} value={editor.url_patterns}
                    placeholder={'teamzo.io\nexample.com/pricing\n/blog/*'} onChange={e => setEditor({ ...editor, url_patterns: e.target.value })} />
                  <p className="text-[11px] text-gray-500">
                    Paths of your site. <code>/</code> = home page only · <code>/pricing</code> = that page and its sub-pages · <code>*</code> = wildcard (<code>/app/*</code>, <code>/superadmin*</code>).
                    Add a website to limit a rule to that site: <code>teamzo.io</code> = its home page only · <code>teamzo.io/*</code> = every page · <code>https://example.com/pricing</code> · <code>*.example.com/blog/*</code>. A rule without a website applies on every site the widget is installed on. Works with single-page apps — it follows in-site navigation.
                  </p>
                  {editor.url_patterns.trim() === '' && <p className="text-[11px] text-amber-600">No pages listed yet — the widget will show everywhere until you add one.</p>}
                </>
              )}
            </div>
            <Textarea label="Greeting (first message)" rows={2} value={editor.greeting} onChange={e => setEditor({ ...editor, greeting: e.target.value })} />
            <div className="grid grid-cols-2 gap-3">
              <div>
                <label className="label">Primary / background color</label>
                <input type="color" className="w-full h-9 rounded border border-gray-300" value={editor.primary_color}
                  onChange={e => setEditor({ ...editor, primary_color: e.target.value })} />
                <p className="text-[11px] text-gray-400 mt-0.5">Header, launcher button, visitor messages, buttons</p>
              </div>
              <div>
                <label className="label">Text color (on primary)</label>
                <input type="color" className="w-full h-9 rounded border border-gray-300" value={editor.text_color}
                  onChange={e => setEditor({ ...editor, text_color: e.target.value })} />
                <p className="text-[11px] text-gray-400 mt-0.5">Text and icons on the primary color</p>
              </div>
              <div>
                <label className="label">Chat area background</label>
                <input type="color" className="w-full h-9 rounded border border-gray-300" value={editor.chat_bg}
                  onChange={e => setEditor({ ...editor, chat_bg: e.target.value })} />
                <p className="text-[11px] text-gray-400 mt-0.5">The space inside the chat window</p>
              </div>
              <div>
                <label className="label">Assistant message text</label>
                <input type="color" className="w-full h-9 rounded border border-gray-300" value={editor.chat_text_color}
                  onChange={e => setEditor({ ...editor, chat_text_color: e.target.value })} />
                <p className="text-[11px] text-gray-400 mt-0.5">Text inside the assistant's bubbles</p>
              </div>
              <button type="button" className="col-span-2 text-left text-xs text-gray-400 hover:underline"
                onClick={() => setEditor({ ...editor, primary_color: '#4f46e5', text_color: '#ffffff', chat_bg: '#f6f7f9', chat_text_color: '#1f2937' })}>Reset colors to default</button>
              <div className="col-span-2 rounded-lg border border-gray-200 overflow-hidden" style={{ background: editor.chat_bg }}>
                <div className="px-3 py-2 text-sm font-semibold" style={{ background: editor.primary_color, color: editor.text_color }}>{editor.agent_name || 'Assistant'}</div>
                <div className="p-3 space-y-2">
                  <div className="inline-block max-w-[80%] rounded-xl border border-gray-200 bg-white px-3 py-1.5 text-sm" style={{ color: editor.chat_text_color }}>{editor.greeting}</div>
                  <div className="flex justify-end"><div className="inline-block rounded-xl px-3 py-1.5 text-sm" style={{ background: editor.primary_color, color: editor.text_color }}>Hello!</div></div>
                </div>
              </div>
              <div>
                <label className="label">Position</label>
                <select className="select" value={editor.position} onChange={e => setEditor({ ...editor, position: e.target.value as Draft['position'] })}>
                  <option value="right">Bottom right</option>
                  <option value="left">Bottom left</option>
                  <option value="right-center">Right center</option>
                  <option value="left-center">Left center</option>
                </select>
              </div>
              {editor.position.endsWith('center') ? (
                <>
                  <div>
                    <label className="label">Top gap (px)</label>
                    <input className="input" type="number" min={0} max={500} value={editor.center_top} onChange={e => setEditor({ ...editor, center_top: e.target.value })} />
                  </div>
                  <div>
                    <label className="label">Bottom gap (px)</label>
                    <input className="input" type="number" min={0} max={500} value={editor.center_bottom} onChange={e => setEditor({ ...editor, center_bottom: e.target.value })} />
                  </div>
                </>
              ) : (
                <div>
                  <label className="label">Gap from bottom (px)</label>
                  <input className="input" type="number" min={0} max={1000} value={editor.bottom_offset} onChange={e => setEditor({ ...editor, bottom_offset: e.target.value })} />
                </div>
              )}
              <div>
                <label className="label">Side gap (px)</label>
                <input className="input" type="number" min={0} max={500} value={editor.side_offset} onChange={e => setEditor({ ...editor, side_offset: e.target.value })} />
              </div>
            </div>
            <Textarea label="Allowed website domains * (one per line, at least one)" rows={2}
              placeholder={'acme.com\nwww.acme.com'}
              value={editor.allowed_origins} onChange={e => setEditor({ ...editor, allowed_origins: e.target.value })} />

            <div className="rounded-lg border border-gray-200 p-3 space-y-2">
              <p className="text-xs font-medium text-gray-600">Lead alerts (fired the moment a lead qualifies)</p>
              <Input label="Notify emails (comma separated)" value={editor.notify_emails} onChange={e => setEditor({ ...editor, notify_emails: e.target.value })} placeholder="sales@acme.com, owner@acme.com" />
              <div className="grid grid-cols-2 gap-3">
                <Input label="Notify WhatsApp numbers" value={editor.notify_whatsapp} onChange={e => setEditor({ ...editor, notify_whatsapp: e.target.value })} placeholder="9198xxxxxxx" />
                <div>
                  <label className="label">WA session (to send from)</label>
                  <select className="select" value={editor.wa_session_id} onChange={e => setEditor({ ...editor, wa_session_id: e.target.value })}>
                    <option value="">None</option>
                    {sessions.map(s => (
                      <option key={s.id} value={s.session_name}>
                        {s.session_name} {s.status === 'ready' ? '(available)' : `(${s.status})`}
                      </option>
                    ))}
                    {/* Keeps a currently-set session selectable even if it's no longer in the live list
                        (e.g. disconnected after this widget was configured) instead of silently dropping it. */}
                    {editor.wa_session_id && !sessions.some(s => s.session_name === editor.wa_session_id) && (
                      <option value={editor.wa_session_id}>{editor.wa_session_id} (not found)</option>
                    )}
                  </select>
                </div>
              </div>
            </div>

            <div className="rounded-lg border border-gray-200 p-3 space-y-2">
              <p className="text-xs font-medium text-gray-600">Chat flow (optional) — visitors walk through your flow nodes as button options; free text falls back to the AI</p>
              <div className="flex gap-2 items-end">
                <div className="flex-1">
                  <label className="label">Flow</label>
                  <select className="select" value={editor.flow_builder_id} onChange={e => setEditor({ ...editor, flow_builder_id: e.target.value })}>
                    <option value="">None (AI only)</option>
                    {flows.map(f => <option key={f.id} value={f.id}>{f.name}</option>)}
                  </select>
                </div>
                <Button variant="secondary" onClick={() => setImportOpen(true)}>Import nodes</Button>
                {editor.flow_builder_id && (
                  <Link to={`/flow-builders/${pid(editor.flow_builder_id)}`} className="text-xs text-brand-600 hover:underline pb-2 whitespace-nowrap">Edit nodes →</Link>
                )}
              </div>
            </div>

            <div className="rounded-lg border border-gray-200 p-3 space-y-2">
              <label className="flex items-center gap-2 text-sm font-medium">
                <input type="checkbox" checked={editor.live_chat_enabled} onChange={e => setEditor({ ...editor, live_chat_enabled: e.target.checked })} />
                Live chat with staff
              </label>
              <p className="text-[11px] text-gray-400">Visitors can ask for a person (name + mobile required). Your team is alerted and accepts from "Live chats" below.</p>
              {editor.live_chat_enabled && (
                <Input label="Max live chats per staff member at once (staff at the limit are not alerted for new chats)" type="number" min={1} max={50}
                  value={editor.live_max_per_staff} onChange={e => setEditor({ ...editor, live_max_per_staff: e.target.value })} />
              )}
              {editor.live_chat_enabled && (
                <Input label="Wait for staff (seconds) before showing “we'll contact you”" type="number" min={15} max={900}
                  value={editor.live_wait_seconds} onChange={e => setEditor({ ...editor, live_wait_seconds: e.target.value })} />
              )}
              {editor.live_chat_enabled && (
                <>
                  <label className="flex items-center gap-2 text-sm font-medium">
                    <input type="checkbox" disabled={!aiConfigured} checked={aiConfigured && editor.ai_fallback_enabled} onChange={e => setEditor({ ...editor, ai_fallback_enabled: e.target.checked })} />
                    AI assistant answers when no staff is available
                  </label>
                  <p className="text-[11px] text-gray-400">Uses your knowledge base and continues until the visitor marks the issue solved or a staff member joins. Without it, visitors only see “we'll contact you”.</p>
                  {!aiConfigured && (
                    <p className="text-[11px] text-amber-600">No AI key is configured for this company yet. Add one under <Link to="/ai-agent/settings" className="underline">AI Settings → API Keys</Link>.</p>
                  )}
                </>
              )}
            </div>

            <label className="flex items-center gap-2 text-sm">
              <input type="checkbox" checked={editor.is_active} onChange={e => setEditor({ ...editor, is_active: e.target.checked })} />
              Widget is live
            </label>
          </div>
        )}
      </Modal>

      {importOpen && (
        <FlowImportExportModal
          mode="import"
          onClose={() => setImportOpen(false)}
          onImported={(res) => {
            setImportOpen(false)
            void loadFlows()
            if (res?.builder_id) setEditor(ed => ed ? { ...ed, flow_builder_id: String(res.builder_id) } : ed)
          }}
        />
      )}

      <ConfirmModal open={deleteId !== null} title="Delete widget?" message="The embed code will stop working immediately."
        onConfirm={remove} onCancel={() => setDeleteId(null)} />
    </div>
  )
}
