import { useEffect, useState } from 'react'
import toast from 'react-hot-toast'
import { api } from '@/api/client'
import { inputCls, PageTitle } from '../hr/hrPeople'
import { ListSkeleton } from '@/components/ui'

type Policy = { require_2fa_admins: boolean; min_password_length: number; require_password_complexity: boolean; session_timeout_minutes: number | null; ip_allowlist: string[] }

/** Company security policy: password rules, idle-session limit, optional IP allowlist. Saved changes are written to the audit log. */
export default function SecurityPolicyPage() {
  const [p, setP] = useState<Policy | null>(null); const [ip, setIp] = useState(''); const [list, setList] = useState('')
  useEffect(() => { api.get('/admin/security-policy').then(r => { setP(r.data.data); setList((r.data.data.ip_allowlist ?? []).join('\n')); setIp(r.data.your_ip) }).catch(() => toast.error('Could not load the policy.')) }, [])
  if (!p) return <ListSkeleton rows={4} />
  const save = async () => {
    try {
      const r = await api.put('/admin/security-policy', { ...p, ip_allowlist: list.split(/[\s,]+/).map(x => x.trim()).filter(Boolean) })
      setP(r.data.data); toast.success(r.data.message)
    } catch (e: any) { toast.error(e?.response?.data?.errors?.ip_allowlist?.[0] ?? e?.response?.data?.message ?? 'Could not save.') }
  }
  return (
    <div className="space-y-4 max-w-2xl">
      <PageTitle sub="Applies to everyone in the company.">Security policy</PageTitle>
      <div className="bg-white border border-gray-200 rounded-xl p-4 space-y-4">
        <div className="grid sm:grid-cols-2 gap-3 text-sm">
          <label className="text-xs text-gray-500">Minimum password length<input type="number" min={8} max={64} className={`block mt-1 w-full ${inputCls}`} value={p.min_password_length} onChange={e => setP({ ...p, min_password_length: Number(e.target.value) })} /></label>
          <label className="text-xs text-gray-500">Sign out after being idle (minutes, blank = never)<input type="number" min={15} max={43200} className={`block mt-1 w-full ${inputCls}`} value={p.session_timeout_minutes ?? ''} onChange={e => setP({ ...p, session_timeout_minutes: e.target.value === '' ? null : Number(e.target.value) })} /></label>
        </div>
        <label className="flex items-center gap-2 text-sm text-gray-700"><input type="checkbox" checked={p.require_password_complexity} onChange={e => setP({ ...p, require_password_complexity: e.target.checked })} />Passwords need upper-case, lower-case, a number and a symbol <span className="text-xs text-gray-400">(applies when a password is set or reset)</span></label>
        <div>
          <label className="text-xs text-gray-500">Allowed IP addresses (one per line — blank allows everywhere)</label>
          <textarea rows={4} className={`block mt-1 w-full ${inputCls} font-mono`} placeholder={'203.0.113.7\n198.51.100.0/24'} value={list} onChange={e => setList(e.target.value)} />
          <p className="text-xs text-gray-400 mt-1">Your current address is <b>{ip}</b>. The list must include it, or you'd lock yourself out.</p>
        </div>
        <label className="flex items-start gap-2 text-sm text-gray-400"><input type="checkbox" disabled checked={p.require_2fa_admins} readOnly className="mt-1" /><span>Require two-factor sign-in for admins — <b>not available yet</b>. Two-factor sign-in isn't built, so this can't be enforced.</span></label>
        <button onClick={save} className="px-4 py-2 rounded-lg bg-indigo-600 text-white text-sm">Save policy</button>
      </div>
    </div>
  )
}
