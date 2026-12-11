import { useEffect, useState } from 'react'
import { api } from '@/api/client'

export type Party = { id: number; name: string; phone: string | null; due: number; overdue: number }
export const cls = 'text-sm border border-gray-200 rounded-lg px-2 py-1.5 bg-white'
export const day = (d: string | null | undefined) => d ? new Date(d).toLocaleDateString(undefined, { day: 'numeric', month: 'short', year: 'numeric' }) : '—'
export const today = () => new Date().toISOString().slice(0, 10)

/** Customers or suppliers as { id, name } options for a form. */
export function useParties(kind: 'customer' | 'supplier') {
  const [rows, setRows] = useState<Party[]>([])
  useEffect(() => { api.get('/accounts/parties', { params: { kind } }).then(r => setRows(r.data.data)).catch(() => {}) }, [kind])
  return rows
}
/** The company's bank accounts (id, name) — from Finance Home. */
export function useBankAccounts() {
  const [rows, setRows] = useState<{ id: number; name: string; kind: string }[]>([])
  useEffect(() => { api.get('/accounts/home').then(r => setRows((r.data.accounts ?? []).filter((a: any) => a.kind === 'bank' || a.kind === 'cash'))).catch(() => {}) }, [])
  return rows
}
export const Empty = ({ children }: { children: React.ReactNode }) => <p className="text-sm text-gray-400 py-6 text-center">{children}</p>
