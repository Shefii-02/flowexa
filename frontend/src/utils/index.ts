// src/utils/index.ts
import { clsx, type ClassValue } from 'clsx'

export const cn = (...inputs: ClassValue[]) => clsx(inputs)

// ── Format numbers ────────────────────────────────────────────────────────────
/** A date-only value ("2026-12-25") is a calendar day, not a moment: read it as that day in the viewer's own zone, never as UTC midnight (which shows the day before west of UTC). */
const asDate = (d: string) => { const m = /^(\d{4})-(\d{2})-(\d{2})$/.exec(String(d)); return m ? new Date(+m[1], +m[2] - 1, +m[3]) : new Date(d) }

/** This month as YYYY-MM in the viewer's own zone (toISOString() is UTC, which is the previous month for the first hours of the 1st in India). */
/** Today as YYYY-MM-DD in the viewer's own zone (toISOString() is UTC, which is yesterday for the first hours of the day in India). */
export const todayLocal = (offsetDays = 0) => { const d = new Date(); d.setDate(d.getDate() + offsetDays); return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}` }
export const thisMonth = () => { const d = new Date(); return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}` }

export const fmt = {
  number: (n: number) => new Intl.NumberFormat('en-IN').format(n),
  currency: (n: number) => new Intl.NumberFormat('en-IN', { style: 'currency', currency: 'INR', maximumFractionDigits: 0 }).format(n),
  percent: (n: number) => `${n.toFixed(1)}%`,
  bytes: (n: number) => {
    if (!n) return '0 B'
    const units = ['B', 'KB', 'MB', 'GB', 'TB']
    const i = Math.min(units.length - 1, Math.floor(Math.log(n) / Math.log(1024)))
    return `${(n / Math.pow(1024, i)).toFixed(i === 0 ? 0 : 1)} ${units[i]}`
  },
  date: (d: string) => asDate(d).toLocaleDateString('en-IN', { day: '2-digit', month: 'short', year: 'numeric' }),
  datetime: (d: string) => new Date(d).toLocaleString('en-IN', { day: '2-digit', month: 'short', hour: '2-digit', minute: '2-digit' }),
  relative: (d: string) => {
    const diff = Date.now() - new Date(d).getTime()
    const mins = Math.floor(diff / 60000)
    if (mins < 1) return 'just now'
    if (mins < 60) return `${mins}m ago`
    const hrs = Math.floor(mins / 60)
    if (hrs < 24) return `${hrs}h ago`
    return fmt.date(d)
  },
}

// ── Phone formatting ──────────────────────────────────────────────────────────
export const formatPhone = (phone: string) => {
  const clean = phone.replace(/\D/g, '')
  if (clean.startsWith('91') && clean.length === 12) {
    return `+91 ${clean.slice(2, 7)} ${clean.slice(7)}`
  }
  return `+${clean}`
}

/** A phone for display: a real number formatted; a WhatsApp privacy id (not a number) labelled as what it is. */
export const phoneLabel = (c?: { phone?: string | null; phone_is_real?: boolean } | null) => {
  const p = c?.phone ?? ''
  if (!p) return ''
  if (c?.phone_is_real === false) return `No number · WA ID …${p.replace(/\D/g, '').slice(-4)}`
  return formatPhone(p)
}

// ── Stage config ──────────────────────────────────────────────────────────────
// A stage the company added (or one not loaded yet) falls back to its own name in grey instead of being undefined.
const stageConfigBase: Record<string, { label: string; color: string; badge: string }> = {
  new:        { label: 'New',        color: 'text-blue-600',  badge: 'badge-blue' },
  contacted:  { label: 'Contacted',  color: 'text-yellow-600',badge: 'badge-yellow' },
  follow_up:  { label: 'Follow up',  color: 'text-purple-600',badge: 'badge-purple' },
  enrolled:   { label: 'Enrolled',   color: 'text-green-600', badge: 'badge-green' },
  lost:       { label: 'Lost',       color: 'text-red-500',   badge: 'badge-red' },
}
export const stageConfig: Record<string, { label: string; color: string; badge: string }> = new Proxy(stageConfigBase, {
  get: (t, k) => t[k as string] ?? { label: String(k).replace(/_/g, ' ').replace(/^./, (c) => c.toUpperCase()), color: 'text-gray-600', badge: 'badge-gray' },
})

const priorityConfigBase: Record<string, { label: string; badge: string; dot: string }> = {
  low:    { label: 'Low',    badge: 'badge-gray',   dot: 'dot-gray' },
  medium: { label: 'Medium', badge: 'badge-yellow', dot: 'dot-yellow' },
  high:   { label: 'High',   badge: 'badge-red',    dot: 'dot-red' },
}
// ── Lead source names (mirrors backend config/lead_sources.php) — a raw key like "whatsapp_cloud" is never shown to people ──
const SOURCE_NAMES: Record<string, string> = {
  website: '🌐 Website Widget', website_widget: '🌐 Website Widget', whatsapp_cloud: '☁️ WhatsApp Cloud API', wa_chat: '💬 WA Chat', instagram: '📸 Instagram', instagram_dm: '📸 Instagram',
  facebook: '💭 Facebook Messenger', meta_ads: '📣 Meta Ads', meta_api: '📘 Meta API', google_ads: '🟢 Google Ads', survey_form: '📋 Survey / Meta Flow', flow: '🔀 Flow Builder', flow_builder: '🔀 Flow Builder',
  campaign: '📢 Campaign', manual: '✋ Manual', referral: '🤝 Referral', walk_in: '📞 Walk-in / Phone call', import: '📥 CSV Import', api: '🔌 Public API', organic: '🌱 Organic',
  whatsapp: '💬 WhatsApp', whatsapp_ai: '💬 WhatsApp AI',
}
const ACRONYMS = new Set(['vip', 'sla', 'nri', 'api', 'crm', 'b2b', 'b2c', 'faq', 'sms', 'otp'])
const prettyKey = (k: string) => String(k).split(/[_\s]+/).map((w) => (ACRONYMS.has(w.toLowerCase()) ? w.toUpperCase() : w.charAt(0).toUpperCase() + w.slice(1))).join(' ')
/** Readable name for a lead source key; unknown keys become Title Case ("some_source" → "Some Source"). */
export const leadSourceName = (key?: string | null) => (key ? SOURCE_NAMES[key] ?? prettyKey(key) : '')

// A priority the company added (or one not loaded yet) falls back to its own name in grey instead of being undefined.
export const priorityConfig: Record<string, { label: string; badge: string; dot: string }> = new Proxy(priorityConfigBase, {
  get: (t, k) => t[k as string] ?? { label: prettyKey(String(k)), badge: 'badge-gray', dot: 'dot-gray' },
})

export const campaignStatusConfig: Record<string, { label: string; badge: string }> = {
  draft:     { label: 'Draft',     badge: 'badge-gray' },
  scheduled: { label: 'Scheduled', badge: 'badge-blue' },
  running:   { label: 'Running',   badge: 'badge-yellow' },
  paused:    { label: 'Paused',    badge: 'badge-purple' },
  completed: { label: 'Completed', badge: 'badge-green' },
  failed:    { label: 'Failed',    badge: 'badge-red' },
}

// ── Download blob ─────────────────────────────────────────────────────────────
export const downloadBlob = (blob: Blob, filename: string) => {
  const url = URL.createObjectURL(blob)
  const a   = document.createElement('a')
  a.href = url; a.download = filename
  document.body.appendChild(a); a.click()
  document.body.removeChild(a)
  URL.revokeObjectURL(url)
}

// ── Get API error message ─────────────────────────────────────────────────────
export const getError = (e: unknown): string => {
  const err = e as any
  const data = err?.response?.data
  if (data?.message) {
    // Laravel validation: { message, errors: { field: [msg, ...] } } — list each error on its own line.
    const lines: string[] = data.errors && typeof data.errors === 'object'
      ? Object.values(data.errors).flat().map(String)
      : []
    return lines.length ? `${data.message}\n${lines.map(l => `• ${l}`).join('\n')}` : data.message
  }
  // No answer from the server (timeout / dropped connection) on a save: the request may still have gone through.
  if (err?.isAxiosError && !err.response) {
    return err.code === 'ECONNABORTED'
      ? 'The server took too long to answer. Your changes may have been saved — refresh the list to check before trying again.'
      : 'Could not reach the server. Check your connection and try again.'
  }
  return err?.message || 'Something went wrong'
}

// ── Truncate text ─────────────────────────────────────────────────────────────
export const truncate = (str: string, len = 40) =>
  str.length > len ? str.slice(0, len) + '…' : str


export const normalizePhone = (phone: string): string => {
    if (!phone) return '';

    // Remove everything except digits
    let digits = phone.replace(/\D/g, '');

    // Remove leading country code 91
    if (digits.length > 10 && digits.startsWith('91')) {
      digits = digits.slice(2);
    }

    // Keep only the last 10 digits
    if (digits.length > 10) {
      digits = digits.slice(-10);
    }

    return digits;
  };