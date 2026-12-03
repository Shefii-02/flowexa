// /go?action=open_lead&lead_id=12 — where a tapped browser push lands: work out the page for that notification and go there.
import { Navigate, useSearchParams } from 'react-router-dom'
import { notificationTarget } from '@/lib/notificationTarget'

export default function GoPage() {
  const [q] = useSearchParams()
  return <Navigate to={notificationTarget(Object.fromEntries(q.entries())) ?? '/'} replace />
}
