import { Badge } from '@/components/ui'

/** search_leads -> Search leads */
export const humanize = (s: string | null | undefined) => {
  if (!s) return ''
  const t = s.replace(/_/g, ' ').trim()
  return t.charAt(0).toUpperCase() + t.slice(1)
}

export const when = (iso: string | null | undefined) =>
  iso ? new Date(iso).toLocaleString(undefined, { day: 'numeric', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit' }) : '—'

export const SCOPE_LABEL: Record<string, string> = { 'teamzo.read': 'Read', 'teamzo.write': 'Change', 'teamzo.send': 'Send', 'teamzo.delete': 'Delete' }
const SCOPE_VARIANT: Record<string, 'blue' | 'yellow' | 'red'> = { 'teamzo.read': 'blue', 'teamzo.write': 'yellow', 'teamzo.send': 'red', 'teamzo.delete': 'red' }

export const ScopeBadge = ({ scope }: { scope: string }) => (
  <Badge variant={SCOPE_VARIANT[scope] ?? 'gray'}>{SCOPE_LABEL[scope] ?? scope}</Badge>
)

export const KIND_LABEL: Record<string, string> = { connected: 'Connected', revoked: 'Revoked', settings_changed: 'Settings changed' }

export function Switch({ checked, onChange, disabled, label }: { checked: boolean; onChange: (v: boolean) => void; disabled?: boolean; label: string }) {
  return (
    <button type="button" role="switch" aria-checked={checked} aria-label={label} title={label} disabled={disabled}
      onClick={() => onChange(!checked)}
      className={`relative inline-flex h-5 w-9 shrink-0 items-center rounded-full transition-colors disabled:opacity-50 disabled:cursor-not-allowed ${checked ? 'bg-brand-500' : 'bg-gray-300'}`}>
      <span className={`inline-block h-4 w-4 transform rounded-full bg-white shadow transition-transform ${checked ? 'translate-x-4' : 'translate-x-0.5'}`} />
    </button>
  )
}
