import { useNavigate } from 'react-router-dom'
import ClockBar from '@/components/dashboard/ClockBar'
import { useAppSelector } from '@/store'
import { useNotificationCounts } from '@/lib/useNotificationCounts'

/** Home for the R&D Lab workspace: only the common tools every team shares — no leads, sales, marketing, HR or accounts numbers. */
export default function RndHome() {
  const navigate = useNavigate()
  const user = useAppSelector((s) => s.auth.user) as any
  const { counts } = useNotificationCounts(true)
  const tiles: { icon: string; label: string; hint: string; to: string; badge?: number }[] = [
    { icon: '📋', label: 'Tasks', hint: 'Your tasks, follow-ups and calendar', to: '/tasks', badge: counts.tasks_open },
    { icon: '✅', label: 'To-do list', hint: 'Personal checklist', to: '/todo', badge: counts.todo_open },
    { icon: '💬', label: 'Team chat', hint: 'Talk to the team', to: '/team-chat', badge: counts.team_chat_unread },
    { icon: '📝', label: 'Sticky notes', hint: 'Quick notes and ideas', to: '/sticky-notes', badge: counts.sticky_notes },
    { icon: '🔗', label: 'Short links', hint: 'Shareable links', to: '/short-links' },
    { icon: '✨', label: 'Ask in portal', hint: 'Get help using Teamzo', to: '/ask' },
  ]
  return (
    <div className="space-y-4">
      <ClockBar />
      <div className="card p-5">
        <h1 className="text-lg font-semibold text-gray-900">🧪 R&amp;D Lab{user?.name ? ` · ${user.name}` : ''}</h1>
        <p className="text-sm text-gray-500 mt-1">Your shared tools in one place.</p>
        <div className="grid grid-cols-2 sm:grid-cols-3 gap-3 mt-4">
          {tiles.map((t) => (
            <button key={t.to} onClick={() => navigate(t.to)} className="relative text-left p-4 rounded-xl border border-gray-200 hover:border-indigo-300 hover:bg-indigo-50 transition-all">
              <span className="text-2xl">{t.icon}</span>
              <div className="text-sm font-medium text-gray-800 mt-2">{t.label}</div>
              <div className="text-xs text-gray-400">{t.hint}</div>
              {!!t.badge && <span className="absolute top-3 right-3 text-xs bg-indigo-600 text-white rounded-full px-1.5 min-w-[1.25rem] text-center">{t.badge}</span>}
            </button>
          ))}
        </div>
      </div>
    </div>
  )
}
