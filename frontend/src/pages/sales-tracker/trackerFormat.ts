// Shared helpers for the Sales Tracker screens.
import { fmt } from '@/utils'
import type { TrackerColumn } from '@/api'

export const monthKey = (d = new Date()) => `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}`
export const shiftMonth = (m: string, by: number) => { const [y, mo] = m.split('-').map(Number); return monthKey(new Date(y, mo - 1 + by, 1)) }
export const monthLabel = (m: string) => new Date(`${m}-01T00:00:00`).toLocaleDateString('en-IN', { month: 'long', year: 'numeric' })

/** A cell as text: money with ₹, dates as 05 Jan 2027, numbers grouped the Indian way. */
export const cellText = (c: TrackerColumn, v: any): string => {
  if (v === null || v === undefined || v === '') return ''
  if (c.type === 'money') return fmt.currency(Number(v))
  if (c.type === 'number' || c.type === 'serial') return fmt.number(Number(v))
  if (c.type === 'date') return fmt.date(String(v))
  return String(v)
}

export const STATUS_VARIANT = (s: string): 'green' | 'yellow' | 'red' | 'blue' | 'gray' =>
  s === 'Converted' ? 'green' : s === 'Lead' ? 'blue' : s === 'Lost' ? 'red' : s.startsWith('Converted in') ? 'yellow' : 'gray'
