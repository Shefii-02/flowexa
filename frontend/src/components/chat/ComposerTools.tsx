// Small building blocks for a chat reply box: an emoji picker, a voice-note recorder, the "replying to …" bar, and the hover buttons on a
// message (reply / react). Used by the lead chat drawer for both WhatsApp Chat and WhatsApp Cloud.
import { useEffect, useRef, useState } from 'react'
import toast from 'react-hot-toast'

export const QUICK_REACTIONS = ['👍', '❤️', '😂', '😮', '😢', '🙏']

const EMOJIS = ('😀 😃 😄 😁 😆 😅 😂 🤣 😊 🙂 😉 😍 🥰 😘 😎 🤩 🥳 😇 🤗 🤔 😐 😴 😢 😭 😡 😱 🙄 😬 🤝 👍 👎 👏 🙌 🙏 💪 👋 ✌️ 👌 🤞 ' +
  '❤️ 🧡 💛 💚 💙 💜 🖤 💔 🔥 ⭐ ✨ 🎉 🎁 💯 ✅ ❌ ⚠️ 📌 📞 📅 ⏰ 💰 📚 🎓 📝 📎 🏠 🚀').split(' ')

/** 😊 button that opens a grid of emojis; picking one hands it to `onPick`. */
export function EmojiButton({ onPick, disabled }: { onPick: (e: string) => void; disabled?: boolean }) {
  const [open, setOpen] = useState(false)
  const box = useRef<HTMLDivElement>(null)
  useEffect(() => {
    if (!open) return
    const away = (e: MouseEvent) => { if (!box.current?.contains(e.target as Node)) setOpen(false) }
    document.addEventListener('mousedown', away)
    return () => document.removeEventListener('mousedown', away)
  }, [open])
  return (
    <div ref={box} className="relative">
      <button type="button" disabled={disabled} onClick={() => setOpen(o => !o)} title="Emoji" aria-label="Emoji"
        className="h-9 w-9 rounded-lg border border-gray-200 text-lg hover:bg-gray-50 disabled:opacity-50">😊</button>
      {open && (
        <div className="absolute bottom-11 left-0 z-10 grid w-64 grid-cols-8 gap-0.5 rounded-xl border border-gray-200 bg-white p-2 shadow-lg" role="listbox">
          {EMOJIS.map(e => <button key={e} type="button" onClick={() => onPick(e)} className="rounded p-1 text-xl hover:bg-gray-100">{e}</button>)}
        </div>
      )}
    </div>
  )
}

const MAX_FILE_MB = 16

/** 📎 button: pick a photo, video or document; `onPick` gets the file once it passes the size check (WhatsApp's limit is 16 MB). */
export function AttachButton({ onPick, disabled }: { onPick: (file: File) => void; disabled?: boolean }) {
  const ref = useRef<HTMLInputElement>(null)
  return (
    <>
      <button type="button" disabled={disabled} onClick={() => ref.current?.click()} title="Attach a photo, video or file" aria-label="Attach a file"
        className="h-9 w-9 rounded-lg border border-gray-200 text-lg hover:bg-gray-50 disabled:opacity-50">📎</button>
      <input ref={ref} type="file" hidden
        accept="image/jpeg,image/png,video/mp4,video/3gpp,application/pdf,.doc,.docx,.xls,.xlsx,.ppt,.pptx,.txt,.csv,.zip"
        onChange={e => {
          const f = e.target.files?.[0]; e.target.value = ''
          if (!f) return
          if (f.size > MAX_FILE_MB * 1024 * 1024) { toast.error(`That file is larger than ${MAX_FILE_MB} MB, which WhatsApp does not accept.`); return }
          onPick(f)
        }} />
    </>
  )
}

const mmss = (s: number) => `${Math.floor(s / 60)}:${String(s % 60).padStart(2, '0')}`
const MAX_SECONDS = 300

/** 🎙 button: tap to record, ⏹ to stop and send (✕ to throw the recording away). `onRecorded` gets the audio file; the browser's own format is kept
 *  (Safari mp4, Firefox ogg, Chrome webm) — the server converts it into something WhatsApp plays. */
export function VoiceButton({ onRecorded, disabled, busy }: { onRecorded: (file: File) => void; disabled?: boolean; busy?: boolean }) {
  const [rec, setRec] = useState(false)
  const [secs, setSecs] = useState(0)
  const mr = useRef<MediaRecorder | null>(null)
  const chunks = useRef<Blob[]>([])
  const timer = useRef<ReturnType<typeof setInterval>>()
  const startedAt = useRef(0)
  const discard = useRef(false)
  useEffect(() => () => { clearInterval(timer.current); discard.current = true; if (mr.current && mr.current.state !== 'inactive') mr.current.stop(); mr.current?.stream.getTracks().forEach(t => t.stop()) }, [])

  const stop = (throwAway = false) => { discard.current = throwAway; if (mr.current && mr.current.state !== 'inactive') mr.current.stop() }
  const start = async () => {
    if (!navigator.mediaDevices?.getUserMedia || typeof MediaRecorder === 'undefined') { toast.error('This browser cannot record audio.'); return }
    try {
      const stream = await navigator.mediaDevices.getUserMedia({ audio: true })
      const mime = ['audio/ogg;codecs=opus', 'audio/mp4', 'audio/webm;codecs=opus', 'audio/webm'].find(t => MediaRecorder.isTypeSupported?.(t))
      const m = new MediaRecorder(stream, mime ? { mimeType: mime } : undefined); mr.current = m; chunks.current = []; discard.current = false
      m.ondataavailable = e => { if (e.data.size) chunks.current.push(e.data) }
      m.onstop = () => {
        clearInterval(timer.current); setRec(false); stream.getTracks().forEach(t => t.stop())
        if (discard.current) return
        const seconds = Math.round((Date.now() - startedAt.current) / 1000)
        const type = m.mimeType || 'audio/webm'
        const blob = new Blob(chunks.current, { type })
        if (blob.size < 1000 || seconds < 1) { toast.error('Nothing was recorded.'); return }
        onRecorded(new File([blob], `voice-note.${type.includes('mp4') ? 'm4a' : type.includes('ogg') ? 'ogg' : 'webm'}`, { type }))
      }
      startedAt.current = Date.now(); setSecs(0); m.start(); setRec(true)
      timer.current = setInterval(() => { const s = Math.round((Date.now() - startedAt.current) / 1000); setSecs(s); if (s >= MAX_SECONDS) stop() }, 500)
    } catch { toast.error('Allow microphone access to record.') }
  }

  if (rec) return (
    <div className="flex items-center gap-1">
      <button type="button" onClick={() => stop(true)} title="Discard" className="h-9 w-9 rounded-lg border border-gray-200 text-gray-500 hover:bg-gray-50">✕</button>
      <button type="button" onClick={() => stop()} className="h-9 whitespace-nowrap rounded-lg bg-red-600 px-3 text-sm font-medium text-white animate-pulse">⏹ Send {mmss(secs)}</button>
    </div>
  )
  return <button type="button" onClick={start} disabled={disabled || busy} title="Record a voice note" aria-label="Record a voice note"
    className="h-9 w-9 rounded-lg border border-gray-200 text-lg hover:bg-gray-50 disabled:opacity-50">{busy ? '…' : '🎙️'}</button>
}

/** The bar above the box while replying: who / what is being answered, with a ✕ to cancel. */
export function ReplyBar({ who, text, onCancel }: { who: string; text: string; onCancel: () => void }) {
  return (
    <div className="mb-2 flex items-start gap-2 rounded-lg border-l-4 border-green-500 bg-gray-50 px-3 py-1.5 text-xs">
      <div className="min-w-0 flex-1"><div className="font-semibold text-green-700">Replying to {who}</div><div className="truncate text-gray-600">{text || 'Message'}</div></div>
      <button type="button" onClick={onCancel} className="text-base leading-none text-gray-400 hover:text-gray-600" aria-label="Cancel reply">×</button>
    </div>
  )
}

/** Hover buttons on a message bubble: ↩ reply and 😊 react (a row of quick reactions). */
export function MessageActions({ onReply, onReact, mine, current }: { onReply?: () => void; onReact?: (emoji: string) => void; mine: boolean; current?: string | null }) {
  const [pick, setPick] = useState(false)
  return (
    <div className={`absolute -top-3 ${mine ? 'left-0 -translate-x-1' : 'right-0 translate-x-1'} z-10 hidden items-center gap-0.5 rounded-full border border-gray-200 bg-white px-1 py-0.5 shadow group-hover:flex ${pick ? '!flex' : ''}`}>
      {pick ? (
        <>{QUICK_REACTIONS.map(e => (
          <button key={e} type="button" onClick={() => { onReact?.(current === e ? '' : e); setPick(false) }} className={`rounded-full px-0.5 text-base hover:scale-125 ${current === e ? 'bg-green-100' : ''}`}>{e}</button>
        ))}<button type="button" onClick={() => setPick(false)} className="px-1 text-xs text-gray-400">✕</button></>
      ) : (
        <>
          {onReply && <button type="button" onClick={onReply} title="Reply" aria-label="Reply" className="px-1 text-sm text-gray-500 hover:text-gray-800">↩</button>}
          {onReact && <button type="button" onClick={() => setPick(true)} title="React" aria-label="React" className="px-1 text-sm hover:scale-110">😊</button>}
        </>
      )}
    </div>
  )
}
