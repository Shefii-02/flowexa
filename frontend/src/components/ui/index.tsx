// src/components/ui/index.tsx
import { ReactNode, useState, useEffect, useRef, forwardRef, InputHTMLAttributes, TextareaHTMLAttributes, SelectHTMLAttributes } from 'react'
import { cn } from '@/utils'
import { useCloseGuard, CloseConfirm } from './useCloseGuard'

// ── Spinner ───────────────────────────────────────────────────────────────────
export const Spinner = ({ size = 'sm' }: { size?: 'sm' | 'md' | 'lg' }) => {
  const s = { sm: 'w-4 h-4', md: 'w-6 h-6', lg: 'w-8 h-8' }[size]
  return (
    <div className={cn('animate-spin rounded-full border-2 border-gray-200 border-t-brand-500', s)} />
  )
}

// ── Badge ─────────────────────────────────────────────────────────────────────
interface BadgeProps { children: ReactNode; variant?: 'green'|'blue'|'red'|'yellow'|'purple'|'gray'; className?: string }
export const Badge = ({ children, variant = 'gray', className }: BadgeProps) => (
  <span className={cn('badge capitalize', `badge-${variant}`, className)}>{children}</span>
)

// ── Button ────────────────────────────────────────────────────────────────────
interface BtnProps extends React.ButtonHTMLAttributes<HTMLButtonElement> {
  variant?: 'primary'|'secondary'|'danger'|'ghost'
  size?: 'sm'|'md'|'lg'
  loading?: boolean
  children: ReactNode
}
export const Button = ({ variant = 'primary', size = 'md', loading, children, className, disabled, ...props }: BtnProps) => {
  const variantCls = {
    primary:   'btn-primary',
    secondary: 'btn-secondary',
    danger:    'btn-danger',
    ghost:     'btn-ghost',
  }[variant]
  const sizeCls = { sm: 'btn-sm', md: '', lg: 'btn-lg' }[size]

  return (
    <button
      className={cn('btn', variantCls, sizeCls, className)}
      disabled={disabled || loading}
      {...props}
    >
      {loading && <Spinner size="sm" />}
      {children}
    </button>
  )
}

// ── Input ─────────────────────────────────────────────────────────────────────
interface InputProps extends InputHTMLAttributes<HTMLInputElement> { label?: string; error?: string }
export const Input = forwardRef<HTMLInputElement, InputProps>(({ label, error, className, ...props }, ref) => (
  <div>
    {label && <label className="label">{label}</label>}
    <input ref={ref} className={cn('input', error && 'border-red-400 focus:ring-red-400', className)} {...props} />
    {error && <p className="text-xs text-red-500 mt-1">{error}</p>}
  </div>
))
Input.displayName = 'Input'

// ── Password input with a show / hide eye ─────────────────────────────────────
export const PasswordInput = forwardRef<HTMLInputElement, Omit<InputProps, 'type'>>(({ label, error, className, ...props }, ref) => {
  const [shown, setShown] = useState(false)
  return (
    <div>
      {label && <label className="label">{label}</label>}
      <div className="relative">
        <input ref={ref} type={shown ? 'text' : 'password'} className={cn('input pr-10', error && 'border-red-400 focus:ring-red-400', className)} {...props} />
        <button type="button" tabIndex={-1} onClick={() => setShown(v => !v)} aria-label={shown ? 'Hide password' : 'Show password'} title={shown ? 'Hide password' : 'Show password'}
          className="absolute inset-y-0 right-0 px-3 text-gray-400 hover:text-gray-600">
          {shown
            ? <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round"><path d="M17.94 17.94A10.07 10.07 0 0 1 12 20c-7 0-11-8-11-8a18.45 18.45 0 0 1 5.06-5.94M9.9 4.24A9.12 9.12 0 0 1 12 4c7 0 11 8 11 8a18.5 18.5 0 0 1-2.16 3.19m-6.72-1.07a3 3 0 1 1-4.24-4.24"/><line x1="1" y1="1" x2="23" y2="23"/></svg>
            : <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/><circle cx="12" cy="12" r="3"/></svg>}
        </button>
      </div>
      {error && <p className="text-xs text-red-500 mt-1">{error}</p>}
    </div>
  )
})
PasswordInput.displayName = 'PasswordInput'

// ── Textarea ──────────────────────────────────────────────────────────────────
interface TextareaProps extends TextareaHTMLAttributes<HTMLTextAreaElement> { label?: string; error?: string }
export const Textarea = forwardRef<HTMLTextAreaElement, TextareaProps>(({ label, error, className, ...props }, ref) => (
  <div>
    {label && <label className="label">{label}</label>}
    <textarea ref={ref} className={cn('textarea', error && 'border-red-400', className)} {...props} />
    {error && <p className="text-xs text-red-500 mt-1">{error}</p>}
  </div>
))
Textarea.displayName = 'Textarea'

// ── Select ────────────────────────────────────────────────────────────────────
interface SelectProps extends SelectHTMLAttributes<HTMLSelectElement> { label?: string; error?: string; options: {value: string|number; label: string}[] }
export const Select = forwardRef<HTMLSelectElement, SelectProps>(({ label, error, options, className, ...props }, ref) => (
  <div>
    {label && <label className="label">{label}</label>}
    <select ref={ref} className={cn('select', error && 'border-red-400', className)} {...props}>
      {options.map(o => <option key={o.value} value={o.value}>{o.label}</option>)}
    </select>
    {error && <p className="text-xs text-red-500 mt-1">{error}</p>}
  </div>
))
Select.displayName = 'Select'

// ── Modal ─────────────────────────────────────────────────────────────────────
// ── Modal / Drawer ───────────────────────────────────────────────────────────
// One implementation, two names: every dialog in the app slides in from the right
// edge and uses the full viewport height, rather than centering — easier to manage
// for anything with a list or a form (more room to scroll, page context stays
// visible behind it). `Modal` is kept as the name because ~50 call sites already
// use it; `Drawer` is the same component for call sites written with that name.
interface DrawerProps { open: boolean; onClose: () => void; title: string; children: ReactNode; size?: 'sm'|'md'|'lg'|'xl'|'default'; footer?: ReactNode }
const openDrawers: object[] = []
const DrawerImpl = ({ open, onClose, title, children, size = 'default', footer }: DrawerProps) => {
  const guard = useCloseGuard(open, onClose)
  // Escape closes the panel (through the same unsaved-changes guard as clicking outside). Only the topmost open panel reacts.
  const requestClose = useRef(guard.requestClose)
  requestClose.current = guard.requestClose
  useEffect(() => {
    if (!open) return
    const token = {}
    openDrawers.push(token)
    document.body.classList.add('drawer-open')   // the floating notes bubble steps aside while a side panel is open
    const onKey = (e: KeyboardEvent) => { if (e.key === 'Escape' && openDrawers[openDrawers.length - 1] === token) requestClose.current() }
    document.addEventListener('keydown', onKey)
    return () => { document.removeEventListener('keydown', onKey); openDrawers.splice(openDrawers.indexOf(token), 1); if (openDrawers.length === 0) document.body.classList.remove('drawer-open') }
  }, [open])
  if (!open) return null
  const width = { sm: 'max-w-sm', md: 'max-w-md', lg: 'max-w-lg', xl: 'max-w-2xl', default: 'max-w-[85%]' }[size]

  return (
    <div className="drawer-overlay" onClick={(e) => e.target === e.currentTarget && guard.requestClose()}>
      {guard.confirming && <CloseConfirm onYes={guard.yes} onNo={guard.no} />}
      <div className={cn('drawer-panel w-full', width)}>
        <div className="drawer-header">
          <h3 className="text-sm font-semibold text-gray-900">{title}</h3>
          <button onClick={onClose} className="text-gray-400 hover:text-gray-600 transition-colors">
            <svg className="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
              <path strokeLinecap="round" strokeLinejoin="round" strokeWidth={2} d="M6 18L18 6M6 6l12 12" />
            </svg>
          </button>
        </div>
        <div className="drawer-body">{children}</div>
        {footer && <div className="drawer-footer">{footer}</div>}
      </div>
    </div>
  )
}
// Modal keeps its historical default width (~85% — most existing call sites never set `size`
// and were sized for a near-full-width dialog); Drawer defaults to a narrower `md` since new
// call sites are written with an explicit panel in mind.
export const Modal = (props: DrawerProps) => <DrawerImpl {...props} size={props.size ?? 'default'} />
export const Drawer = (props: DrawerProps) => <DrawerImpl {...props} size={props.size ?? 'md'} />

// ── Body of the "delete label" confirm: optionally take the label's contacts with it ──
export const DeleteLabelBody = ({ checked, onChange, count }: { checked: boolean; onChange: (v: boolean) => void; count?: number }) => (
  <div className="space-y-3">
    <p>This removes the label from {count != null ? `all ${count}` : 'all'} of its contacts. Cannot be undone.</p>
    <label className="flex items-start gap-2 cursor-pointer select-none bg-red-50 border border-red-200 rounded-lg px-3 py-2 text-red-700">
      <input type="checkbox" className="mt-0.5" checked={checked} onChange={e => onChange(e.target.checked)} />
      <span>Also delete the contacts that have this label{count != null ? ` (${count})` : ''}</span>
    </label>
  </div>
)

// ── Confirm Modal ─────────────────────────────────────────────────────────────
interface ConfirmProps { open: boolean; title: string; message: React.ReactNode; onConfirm: () => void; onCancel: () => void; loading?: boolean; danger?: boolean; confirmLabel?: string, cancelLabel?: string,confirmVariant?: 'primary'|'danger' }
export const ConfirmModal = ({ open, title, message,confirmLabel ="confirm", cancelLabel="Cancel", onConfirm, onCancel, loading, danger = true, confirmVariant = 'primary'   }: ConfirmProps) => (
  <Modal open={open} onClose={onCancel} title={title} size="sm"
    footer={
      <>
        <Button variant="secondary" onClick={onCancel} disabled={loading}>{cancelLabel}</Button>
        <Button variant={confirmVariant} onClick={onConfirm} loading={loading}>{confirmLabel}</Button>
      </>
    }
  >
    <div className="text-sm text-gray-600">{message}</div>
  </Modal>
)

// ── Stat Card ─────────────────────────────────────────────────────────────────
interface StatCardProps { label: string; value: string | number; sub?: string; icon?: ReactNode; color?: string }
export const StatCard = ({ label, value, sub, icon, color = 'text-gray-900' }: StatCardProps) => (
  <div className="stat-card">
    <div className="flex items-center justify-between">
      <p className="stat-label">{label}</p>
      {icon && <span className="text-xl">{icon}</span>}
    </div>
    <p className={cn('stat-value', color)}>{value}</p>
    {sub && <p className="stat-sub">{sub}</p>}
  </div>
)

// ── Empty State ───────────────────────────────────────────────────────────────
interface EmptyProps { icon?: string; title: string; desc?: string; action?: ReactNode }
export const EmptyState = ({ icon = '📭', title, desc, action }: EmptyProps) => (
  <div className="empty-state">
    <div className="empty-icon">{icon}</div>
    <p className="empty-title">{title}</p>
    {desc && <p className="empty-desc">{desc}</p>}
    {action && <div className="mt-4">{action}</div>}
  </div>
)

// ── Pagination ────────────────────────────────────────────────────────────────
interface PaginationProps { page: number; lastPage: number; total: number; perPage: number; onChange: (p: number) => void }
export const Pagination = ({ page, lastPage, total, perPage, onChange }: PaginationProps) => {
  const from = (page - 1) * perPage + 1
  const to   = Math.min(page * perPage, total)
  if (lastPage <= 1) return null

  return (
    <div className="flex items-center justify-between px-4 py-3 border-t border-gray-100">
      <p className="text-xs text-gray-500">Showing {from}–{to} of {total}</p>
      <div className="flex gap-1">
        <button onClick={() => onChange(page - 1)} disabled={page <= 1}
          className="px-2 py-1 text-xs rounded border border-gray-200 text-gray-600 hover:bg-gray-50 disabled:opacity-40 disabled:cursor-not-allowed">←</button>
        {Array.from({ length: Math.min(5, lastPage) }, (_, i) => {
          const p = page <= 3 ? i + 1 : page - 2 + i
          if (p < 1 || p > lastPage) return null
          return (
            <button key={p} onClick={() => onChange(p)}
              className={cn('px-2.5 py-1 text-xs rounded border transition-colors',
                p === page ? 'bg-brand-500 text-white border-brand-500' : 'border-gray-200 text-gray-600 hover:bg-gray-50')}>
              {p}
            </button>
          )
        })}
        <button onClick={() => onChange(page + 1)} disabled={page >= lastPage}
          className="px-2 py-1 text-xs rounded border border-gray-200 text-gray-600 hover:bg-gray-50 disabled:opacity-40 disabled:cursor-not-allowed">→</button>
      </div>
    </div>
  )
}

// ── Color Dot ─────────────────────────────────────────────────────────────────
export const ColorDot = ({ color, size = 8 }: { color: string; size?: number }) => (
  <span className="inline-block rounded-full flex-shrink-0" style={{ width: size, height: size, background: color }} />
)

// ── Loading Skeleton ──────────────────────────────────────────────────────────
export const Skeleton = ({ className }: { className?: string }) => (
  <div className={cn('skeleton-shimmer rounded', className)} />
)

/** Rows like a list of people / tasks / chats: round avatar + two lines. */
export const ListSkeleton = ({ rows = 5 }: { rows?: number }) => (
  <div className="space-y-4 p-4" aria-busy="true" aria-label="Loading">
    {Array.from({ length: rows }).map((_, i) => (
      <div key={i} className="flex items-center gap-3">
        <Skeleton className="h-10 w-10 rounded-full flex-shrink-0" />
        <div className="flex-1 space-y-2"><Skeleton className={cn('h-3.5', i % 2 ? 'w-1/3' : 'w-1/2')} /><Skeleton className="h-3 w-3/4" /></div>
        <Skeleton className="h-3 w-12" />
      </div>
    ))}
  </div>
)

/** Stat cards while they load. */
export const CardGridSkeleton = ({ count = 6 }: { count?: number }) => (
  <div className="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-6 gap-3" aria-busy="true" aria-label="Loading">
    {Array.from({ length: count }).map((_, i) => (
      <div key={i} className="rounded-xl border border-gray-100 bg-white p-4 space-y-3"><Skeleton className="h-6 w-1/3" /><Skeleton className="h-3 w-2/3" /></div>
    ))}
  </div>
)

/** A whole page while its first data loads: heading, a row of cards, then a list. */
export const PageSkeleton = () => (
  <div className="space-y-5 p-4 sm:p-6" aria-busy="true" aria-label="Loading">
    <div className="space-y-2"><Skeleton className="h-6 w-48" /><Skeleton className="h-3 w-72 max-w-full" /></div>
    <CardGridSkeleton count={4} />
    <div className="rounded-xl border border-gray-100 bg-white"><ListSkeleton rows={5} /></div>
  </div>
)

export const TableSkeleton = ({ rows = 5, cols = 4 }: { rows?: number; cols?: number }) => (
  <div className="space-y-2 p-4">
    {Array.from({ length: rows }).map((_, i) => (
      <div key={i} className="flex gap-4">
        {Array.from({ length: cols }).map((_, j) => (
          <Skeleton key={j} className="h-8 flex-1" />
        ))}
      </div>
    ))}
  </div>
)
