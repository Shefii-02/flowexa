// Full-screen cover (over the sidebar and top bar too) shown on the website once a company's plan (or trial) has ended.
// Only /plan-purchase and /support stay reachable (renew / upgrade / contact support).
import { useNavigate } from 'react-router-dom'
import { useAppDispatch, useAppSelector } from '@/store'
import { logoutThunk } from '@/store/slices'
import { fmt } from '@/utils'

export default function PlanExpiredPage() {
  const navigate = useNavigate()
  const dispatch = useAppDispatch()
  const user = useAppSelector((s) => s.auth.user)
  const sub = (user?.company as any)?.subscription
  const onTrial = !!sub?.on_trial
  const planName = sub?.plan_name || user?.company?.plan?.name
  const what = onTrial ? 'free trial' : planName ? `${planName} plan` : 'plan'
  const buy = () => navigate('/plan-purchase?section=plans')

  return (
    <div className="fixed inset-0 z-[100] overflow-y-auto bg-gradient-to-br from-slate-900 via-slate-800 to-amber-900/60 flex items-center justify-center px-4 py-8">
      <div className="w-full max-w-lg">
        <div className="bg-white rounded-3xl shadow-2xl overflow-hidden">
          {/* Hero */}
          <div className="bg-gradient-to-r from-amber-400 via-orange-400 to-rose-400 px-8 pt-8 pb-10 text-center text-white relative">
            <span className="inline-block text-[11px] font-semibold uppercase tracking-wider bg-white/25 rounded-full px-3 py-1 mb-4">Plan expired</span>
            <div className="mx-auto w-20 h-20 rounded-full bg-white/25 flex items-center justify-center text-5xl shadow-inner">⏰</div>
            <h1 className="mt-4 text-2xl font-extrabold leading-tight">Your {what} has ended</h1>
            <p className="mt-1 text-sm text-white/90">Renew now to keep using Teamzo. Your data is safe.</p>
          </div>

          <div className="px-8 pb-8 mt-5">
            {/* Account summary */}
            <div className="bg-white rounded-2xl border border-gray-100 shadow-md grid grid-cols-3 divide-x divide-gray-100 text-center">
              <div className="p-3"><p className="text-[11px] text-gray-400">Company</p><p className="text-sm font-semibold text-gray-900 truncate">{user?.company?.name}</p></div>
              <div className="p-3"><p className="text-[11px] text-gray-400">{onTrial ? 'Trial' : 'Plan'}</p><p className="text-sm font-semibold text-gray-900 truncate">{planName || 'None'}</p></div>
              <div className="p-3"><p className="text-[11px] text-gray-400">Ended on</p><p className="text-sm font-semibold text-red-600">{sub?.ends_at ? fmt.date(sub.ends_at) : '—'}</p></div>
            </div>

            {/* Reassurance */}
            <ul className="mt-5 space-y-2 text-sm text-gray-600">
              <li className="flex gap-2"><span>🛡️</span><span>Your leads, chats, contacts and files are safe — nothing is deleted.</span></li>
              <li className="flex gap-2"><span>⏸️</span><span>Until then, everything is paused: no new leads are captured, and AI replies, automations, campaigns, the website widget and scheduled reminders are off.</span></li>
              <li className="flex gap-2"><span>⚡</span><span>Access comes back the moment you renew or upgrade.</span></li>
              <li className="flex gap-2"><span>💬</span><span>Need help choosing? Our support team will guide you.</span></li>
            </ul>

            {/* Actions */}
            <div className="mt-6 space-y-2.5">
              <button onClick={buy} className="w-full rounded-xl bg-gradient-to-r from-brand-500 to-emerald-500 text-white font-semibold py-3 shadow-lg hover:opacity-95 transition">
                {onTrial || !planName ? '🛒 Purchase a plan' : '🔄 Renew plan'}
              </button>
              <div className="grid grid-cols-2 gap-2.5">
                <button onClick={buy} className="rounded-xl border border-gray-200 bg-white text-gray-800 font-medium py-2.5 hover:bg-gray-50">🚀 Upgrade plan</button>
                <button onClick={() => navigate('/support')} className="rounded-xl border border-gray-200 bg-white text-gray-800 font-medium py-2.5 hover:bg-gray-50">🎧 Contact support</button>
              </div>
              <button onClick={() => dispatch(logoutThunk())} className="w-full text-sm text-gray-500 hover:text-gray-800 py-1.5">Log out</button>
            </div>
          </div>
        </div>
      </div>
    </div>
  )
}
