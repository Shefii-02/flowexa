// Voice notes on a lead: record in the browser (MediaRecorder), save to the lead's timeline, and play back from the timeline.
import { useEffect, useRef, useState } from 'react'
import toast from 'react-hot-toast'
import { api } from '@/api/client'
import { getError } from '@/utils'

const MAX_SECONDS = 300
const mmss = (s: number) => `${Math.floor(s / 60)}:${String(s % 60).padStart(2, '0')}`

export function VoiceRecorder({ leadId, onSaved }: { leadId: number; onSaved?: () => void }) {
  const [rec, setRec] = useState(false)
  const [secs, setSecs] = useState(0)
  const [busy, setBusy] = useState(false)
  const mr = useRef<MediaRecorder | null>(null)
  const chunks = useRef<Blob[]>([])
  const timer = useRef<ReturnType<typeof setInterval>>()
  const startedAt = useRef(0)
  useEffect(() => () => { clearInterval(timer.current); mr.current?.stream.getTracks().forEach(t => t.stop()) }, [])

  const stop = () => { if (mr.current && mr.current.state !== 'inactive') mr.current.stop() }
  const start = async () => {
    if (!navigator.mediaDevices?.getUserMedia || typeof MediaRecorder === 'undefined') { toast.error('This browser cannot record audio.'); return }
    try {
      const stream = await navigator.mediaDevices.getUserMedia({ audio: true })
      const m = new MediaRecorder(stream); mr.current = m; chunks.current = []
      m.ondataavailable = (e) => { if (e.data.size) chunks.current.push(e.data) }
      m.onstop = async () => {
        clearInterval(timer.current); setRec(false); stream.getTracks().forEach(t => t.stop())
        const seconds = Math.round((Date.now() - startedAt.current) / 1000)
        const blob = new Blob(chunks.current, { type: m.mimeType || 'audio/webm' })
        if (blob.size < 1000 || seconds < 1) { toast.error('Nothing was recorded.'); return }
        const f = new FormData(); f.append('audio', blob, `voice-note.${(m.mimeType || 'audio/webm').includes('mp4') ? 'm4a' : 'webm'}`); f.append('seconds', String(seconds))
        setBusy(true)
        try { await api.post(`/leads/${leadId}/voice-notes`, f); toast.success('🎙️ Voice note saved.'); onSaved?.() } catch (e) { toast.error(getError(e)) } finally { setBusy(false) }
      }
      startedAt.current = Date.now(); setSecs(0); m.start(); setRec(true)
      timer.current = setInterval(() => { const s = Math.round((Date.now() - startedAt.current) / 1000); setSecs(s); if (s >= MAX_SECONDS) stop() }, 500)
    } catch { toast.error('Allow microphone access to record.') }
  }
  return rec
    ? <button type="button" onClick={stop} className="px-3 rounded-lg bg-red-600 text-white text-sm font-medium animate-pulse whitespace-nowrap">⏹ {mmss(secs)}</button>
    : <button type="button" onClick={start} disabled={busy} title="Record a voice note" className="px-3 rounded-lg border border-gray-200 text-sm hover:bg-gray-50 disabled:opacity-50">{busy ? '…' : '🎙️'}</button>
}

/** A voice note on the timeline: loads the audio only when played (it is private, so it comes through the API with the login). */
export function VoicePlayer({ leadId, eventId, seconds }: { leadId: number; eventId: number; seconds?: number }) {
  const [url, setUrl] = useState<string | null>(null)
  const [busy, setBusy] = useState(false)
  useEffect(() => () => { if (url) URL.revokeObjectURL(url) }, [url])
  const load = async () => {
    setBusy(true)
    try { const r = await api.get(`/leads/${leadId}/voice-notes/${eventId}`, { responseType: 'blob' }); setUrl(URL.createObjectURL(r.data)) } catch (e) { toast.error(getError(e)) } finally { setBusy(false) }
  }
  return url
    ? <audio controls autoPlay src={url} className="h-8 max-w-full" />
    : <button type="button" onClick={load} disabled={busy} className="text-sm text-indigo-600 hover:underline">🎙️ Voice note{seconds ? ` (${mmss(seconds)})` : ''} — {busy ? 'loading…' : '▶ play'}</button>
}
