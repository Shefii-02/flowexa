// src/pages/baileys-buttons/SurveyResponsesModal.tsx — who answered a Baileys survey, and what they said
import { useEffect, useState } from 'react'
import toast from 'react-hot-toast'
import { baileysButtonsApi, type BbSurvey } from '@/api'
import { Badge, EmptyState, Modal, Pagination, TableSkeleton } from '@/components/ui'
import { getError } from '@/utils'

type Row = { id: number; phone: string; state: string; created_at: string; answers: Record<string, string> }

export default function SurveyResponsesModal({ survey, onClose }: { survey: BbSurvey; onClose: () => void }) {
  const [rows, setRows] = useState<Row[]>([])
  const [keys, setKeys] = useState<{ key: string; text: string }[]>([])
  const [page, setPage] = useState(1)
  const [last, setLast] = useState(1)
  const [loading, setLoading] = useState(true)

  useEffect(() => { baileysButtonsApi.surveys.get(survey.id).then(r => setKeys((r.data.survey.questions ?? []).map(q => ({ key: q.key, text: q.text })))).catch(() => undefined) }, [survey.id])
  useEffect(() => {
    setLoading(true)
    baileysButtonsApi.surveys.responses(survey.id, page).then(r => { setRows(r.data.data); setLast(r.data.last_page) }).catch(e => toast.error(getError(e))).finally(() => setLoading(false))
  }, [survey.id, page])

  return (
    <Modal open onClose={onClose} title={`Responses — ${survey.name}`} size="xl">
      {loading ? <TableSkeleton rows={4} cols={4} /> : rows.length === 0 ? <EmptyState icon="📭" title="No responses yet" desc="Answers appear here as customers complete the survey." /> : (
        <div className="table-wrapper">
          <table className="table">
            <thead><tr><th>Phone</th><th>Status</th>{keys.map(k => <th key={k.key} title={k.text}>{k.key}</th>)}<th>Date</th></tr></thead>
            <tbody>{rows.map(r => (
              <tr key={r.id}>
                <td className="font-mono text-sm">{r.phone}</td>
                <td><Badge variant={r.state === 'done' ? 'green' : 'yellow'}>{r.state === 'done' ? 'Completed' : 'In progress'}</Badge></td>
                {keys.map(k => <td key={k.key} className="text-sm">{r.answers[k.key] ?? '—'}</td>)}
                <td className="text-xs text-gray-400 whitespace-nowrap">{new Date(r.created_at).toLocaleString('en-IN')}</td>
              </tr>))}
            </tbody>
          </table>
        </div>
      )}
      {last > 1 && <div className="mt-3"><Pagination page={page} lastPage={last} total={last * 25} perPage={25} onChange={setPage} /></div>}
    </Modal>
  )
}
