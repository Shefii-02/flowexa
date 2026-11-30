// Full-screen cover (over the sidebar and top bar too) shown on the website once a company's plan (or trial) has ended and the grace days are over.
// Only /plan-purchase and /support stay reachable (renew / upgrade / contact support).
import { useNavigate } from 'react-router-dom'
import { useAppDispatch, useAppSelector } from '@/store'
import { logoutThunk } from '@/store/slices'
import { Button } from '@/components/ui'
import { fmt } from '@/utils'

export default function PlanExpiredPage() {
  const navigate = useNavigate()
  const dispatch = useAppDispatch()
  const user = useAppSelector((s) => s.auth.user)
  const sub = (user?.company as any)?.subscription
  const onTrial = !!sub?.on_trial
  const planName = sub?.plan_name || user?.company?.plan?.name
  const what = onTrial ? 'free trial' : planName ? `${planName} plan` : 'plan'

  return (
    <div className="fixed inset-0 z-[100] bg-gray-50 overflow-y-auto flex items-center justify-center px-4 py-8">
      <div className="max-w-md w-full text-center border rounded-2xl p-10 bg-amber-50 border-amber-200">
        <div className="text-5xl mb-4">⏰</div>
        <h2 className="text-xl font-bold text-gray-900 mb-2">Your {what} has ended</h2>
        <p className="text-sm text-gray-600 mb-6">
          Renew now to keep using Teamzo. Your data is safe.
        </p>
        <div className="bg-white rounded-xl p-4 text-sm text-left mb-6 border border-gray-100 space-y-2">
          <div className="flex justify-between"><span className="text-gray-500">Company</span><span className="font-medium">{user?.company?.name}</span></div>
          <div className="flex justify-between"><span className="text-gray-500">{onTrial ? 'Trial' : 'Plan'}</span><span className="font-medium">{planName || 'None'}</span></div>
          {sub?.ends_at && <div className="flex justify-between"><span className="text-gray-500">Ended on</span><span className="font-medium text-red-600">{fmt.date(sub.ends_at)}</span></div>}
        </div>
        <div className="flex flex-col gap-2">
          <Button className="w-full justify-center" onClick={() => navigate('/plan-purchase?section=plans')}>{onTrial || !planName ? 'Purchase a plan' : 'Renew plan'}</Button>
          <Button variant="secondary" className="w-full justify-center" onClick={() => navigate('/plan-purchase?section=plans')}>Upgrade plan</Button>
          <Button variant="secondary" className="w-full justify-center" onClick={() => navigate('/support')}>Contact support</Button>
          <Button variant="secondary" className="w-full justify-center" onClick={() => dispatch(logoutThunk())}>Log out</Button>
        </div>
      </div>
    </div>
  )
}
