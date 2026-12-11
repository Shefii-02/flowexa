import { useEffect, useState } from 'react'
import { api } from '@/api/client'

/** The people the signed-in HR manager may pick (already limited to their team for "my team only" roles). */
export function useStaffOptions() {
  const [people, setPeople] = useState<{ id: number; name: string }[]>([])
  useEffect(() => { api.get('/hr/overview', { params: { range: 'today' } }).then(r => setPeople((r.data?.board ?? []).map((b: any) => ({ id: b.id, name: b.name })))).catch(() => {}) }, [])
  return people
}

export const inputCls = 'text-sm border border-gray-200 rounded-lg px-2 py-1.5 bg-white'
export const PageTitle = ({ children, sub }: { children: React.ReactNode; sub?: string }) => (
  <div className="mb-4"><h1 className="text-lg font-semibold text-gray-900">{children}</h1>{sub && <p className="text-xs text-gray-500 mt-0.5">{sub}</p>}</div>)
