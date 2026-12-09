// A drop-in for window.confirm() that opens the app's own dialog instead of the browser's: `if (!(await confirmDialog('Delete it?'))) return`.
// <ConfirmHost /> is mounted once in App.tsx and shows one question at a time (a second one waits for the first).
import { useEffect, useState } from 'react'
import { ConfirmModal } from '@/components/ui'

type Opts = { title?: string; confirmLabel?: string; cancelLabel?: string; danger?: boolean }
type Ask = { message: string; opts: Opts; resolve: (ok: boolean) => void }

let push: ((a: Ask) => void) | null = null
const waiting: Ask[] = []

export function confirmDialog(message: string, opts: Opts = {}): Promise<boolean> {
  return new Promise((resolve) => {
    const a = { message, opts, resolve }
    if (push) push(a); else waiting.push(a)   // before the host has mounted
  })
}

export function ConfirmHost() {
  const [queue, setQueue] = useState<Ask[]>([])
  useEffect(() => {
    push = (a) => setQueue((q) => [...q, a])
    if (waiting.length) { setQueue((q) => [...q, ...waiting.splice(0)]) }
    return () => { push = null }
  }, [])
  const cur = queue[0]
  const done = (ok: boolean) => { cur?.resolve(ok); setQueue((q) => q.slice(1)) }
  return (
    <ConfirmModal open={!!cur} title={cur?.opts.title ?? 'Are you sure?'} danger={cur?.opts.danger ?? true}
      message={<span className="whitespace-pre-line">{cur?.message}</span>} confirmLabel={cur?.opts.confirmLabel ?? 'Yes, continue'} cancelLabel={cur?.opts.cancelLabel ?? 'Cancel'}
      onConfirm={() => done(true)} onCancel={() => done(false)} />
  )
}
