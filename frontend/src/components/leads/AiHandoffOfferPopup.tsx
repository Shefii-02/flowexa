// src/components/leads/AiHandoffOfferPopup.tsx
import { useAppDispatch, useAppSelector } from '@/store'
import { removeAiOffer } from '@/store/slices'
import { leadAssignmentApi } from '@/api'
import { getError } from '@/utils'
import toast from 'react-hot-toast'
import type { AiHandoffOffer } from '@/types'
import { useEffect, useState } from 'react'
import { useNavigate } from 'react-router-dom'
import { pid } from '@/lib/publicId'

const DEFAULT_OFFER_SECONDS = 60   // used when the offer does not say (the server sends the rule's timeout)
const TICK_MS = 100

// "10:42 AM" today, "Yesterday 10:42 AM", else "12 Dec, 10:42 AM"
function msgTime(iso?: string | null): string {
  if (!iso) return ''
  const d = new Date(iso); if (isNaN(d.getTime())) return ''
  const t = d.toLocaleTimeString([], { hour: 'numeric', minute: '2-digit' })
  const days = Math.round((new Date().setHours(0, 0, 0, 0) - new Date(d).setHours(0, 0, 0, 0)) / 86400000)
  if (days === 0) return t
  if (days === 1) return `Yesterday ${t}`
  return `${d.toLocaleDateString([], { day: 'numeric', month: 'short' })}, ${t}`
}

// "16 Dec 2026, 10:42 AM"
function fullTime(iso: string): string {
  const d = new Date(iso); if (isNaN(d.getTime())) return ''
  return `${d.toLocaleDateString([], { day: 'numeric', month: 'short', year: 'numeric' })}, ${d.toLocaleTimeString([], { hour: 'numeric', minute: '2-digit' })}`
}

function OfferCard({ offer, waiting, onDone }: { offer: AiHandoffOffer; waiting: number; onDone: () => void }) {
  const [responding, setResponding] = useState(false)
  const [paused, setPaused] = useState(false)   // hovering the card holds the countdown so it never closes while being read
  const total = Math.max(10, offer.timeout_seconds ?? DEFAULT_OFFER_SECONDS)
  const [msLeft, setMsLeft] = useState(total * 1000)
  const navigate = useNavigate()

  useEffect(() => {
    if (paused || responding) return
    const t = setInterval(() => setMsLeft((m) => Math.max(0, m - TICK_MS)), TICK_MS)
    return () => clearInterval(t)
  }, [paused, responding])
  // time ran out = skipped: the card closes here, and the server passes the lead to the next staff member in the queue
  useEffect(() => { if (msLeft <= 0) onDone() }, [msLeft])   // eslint-disable-line react-hooks/exhaustive-deps

  // when the customer's newest message arrived (falls back to the newest message of any kind)
  const lastCustomerAt = [...(offer.messages ?? [])].reverse().find(m => m.from === 'customer' && m.at)?.at ?? [...(offer.messages ?? [])].reverse().find(m => m.at)?.at ?? null

  const pct = (msLeft / (total * 1000)) * 100
  const secs = Math.ceil(msLeft / 1000)
  const barColor = pct > 50 ? 'bg-purple-500' : pct > 20 ? 'bg-amber-500' : 'bg-red-500'

  const handleAccept = async () => {
    setResponding(true)
    try {
      await leadAssignmentApi.accept(offer.assignment_id)
      toast.success("You're taking over the conversation!")
      onDone()
      // a website-widget chat opens right away on its own screen
      if (offer.widget_conversation_id) navigate(`/website-widget/chats?c=${pid(offer.widget_conversation_id)}`)
      else if (offer.lead_id) navigate(`/crm/leads/${pid(offer.lead_id)}`)   // any other channel: the lead page has the whole chat
    } catch (e) {
      toast.error(getError(e))
      setResponding(false)
    }
  }

  // × / Skip: pass it on right now instead of waiting out the timer (errors ignored — the server also moves on by itself at the timeout)
  const handleSkip = async () => {
    setResponding(true)
    try { await leadAssignmentApi.decline(offer.assignment_id) } catch { /* already moved on */ }
    onDone()
  }

  const handleDecline = async () => {
    setResponding(true)
    try {
      await leadAssignmentApi.decline(offer.assignment_id)
      onDone()
    } catch (e) {
      toast.error(getError(e))
      setResponding(false)
    }
  }

  return (
    <div className="ai-offer-in bg-white rounded-xl shadow-2xl border border-purple-200 overflow-hidden w-80"
      onMouseEnter={() => setPaused(true)} onMouseLeave={() => setPaused(false)}>
      <style>{`@keyframes aiOfferIn{from{opacity:0;transform:translateX(-24px) scale(.97)}to{opacity:1;transform:none}}.ai-offer-in{animation:aiOfferIn .28s ease-out}`}</style>
      <div className="bg-purple-600 text-white px-4 py-2 flex items-center justify-between gap-2">
        <span className="font-semibold text-sm">🤖 AI Agent Offer</span>
        <span className="ml-auto flex items-center gap-2">
          {waiting > 0 && <span className="rounded-full bg-white/20 px-2 py-0.5 text-[10px] font-semibold">+{waiting} waiting</span>}
          <span className="text-[11px] tabular-nums text-white/80">{paused ? 'paused' : `${secs}s`}</span>
          <button onClick={handleSkip} aria-label="Close" className="text-white/70 hover:text-white text-lg leading-none">×</button>
        </span>
      </div>
      <div className="h-1 w-full bg-purple-100" role="progressbar" aria-valuemin={0} aria-valuemax={total} aria-valuenow={secs}>
        <div className={`h-full ${barColor} transition-[width,background-color] ease-linear`} style={{ width: `${pct}%`, transitionDuration: `${TICK_MS}ms` }} />
      </div>

      <div className="p-4 space-y-3">
        {(offer.source_label || offer.origin_label || offer.campaign_name || lastCustomerAt) && (
          <div className="rounded-lg border border-gray-100 bg-gray-50 px-3 py-2 text-xs space-y-0.5">
            {offer.source_label && <p className="text-gray-700"><span className="text-gray-400">Lead source: </span><span className="font-semibold">{offer.source_icon ? `${offer.source_icon} ` : ''}{offer.source_label}</span></p>}
            {offer.origin_label && <p className="text-gray-700"><span className="text-gray-400">Account: </span><span className="font-medium">{offer.origin_label}</span></p>}
            {offer.campaign_name && <p className="text-gray-700"><span className="text-gray-400">Campaign: </span><span className="font-medium">{offer.campaign_name}</span></p>}
            {lastCustomerAt && <p className="text-gray-700"><span className="text-gray-400">Message came: </span><span className="font-medium">{fullTime(lastCustomerAt)}</span></p>}
          </div>
        )}
        <div>
          <p className="text-xs text-gray-400">I'm currently chatting with:</p>
          <p className="font-semibold text-gray-900">👤 {offer.contact_name}</p>
          <p className="text-gray-500 text-sm font-mono">📱 {offer.contact_phone}</p>
        </div>

        {offer.messages && offer.messages.length > 0 ? (
          <div className="bg-purple-50 rounded-lg p-2 space-y-1 max-h-44 overflow-y-auto">
            <p className="text-xs text-purple-500 px-1">Latest messages</p>
            {offer.messages.map((m, i) => (
              <div key={i} className={`flex ${m.from === 'customer' ? 'justify-start' : 'justify-end'}`}>
                <span className={`max-w-[85%] rounded-2xl px-3 py-1.5 text-xs whitespace-pre-wrap break-words ${m.from === 'customer' ? 'bg-white border border-gray-200 text-gray-800 rounded-bl-sm' : m.from === 'ai' ? 'bg-purple-600 text-white rounded-br-sm' : 'bg-sky-600 text-white rounded-br-sm'}`}>
                  {m.text}
                  {msgTime(m.at) && <span className={`block mt-0.5 text-[10px] text-right tabular-nums ${m.from === 'customer' ? 'text-gray-400' : 'text-white/70'}`}>{msgTime(m.at)}</span>}
                </span>
              </div>
            ))}
          </div>
        ) : (
          <div className="bg-purple-50 rounded-lg p-3">
            <p className="text-xs text-purple-500 mb-1">Conversation summary</p>
            <p className="text-sm text-gray-700 italic">"{offer.conversation_summary}"</p>
          </div>
        )}

        <div className="flex items-center gap-2 text-xs text-gray-400">
          <span>🤖 AI sent {offer.ai_message_count} message{Number(offer.ai_message_count) === 1 ? '' : 's'}{(offer as any).messages_channel ? ` on ${(offer as any).messages_channel}` : ''}</span>
        </div>

        <p className="text-sm text-gray-600 font-medium">Want to take over this conversation?</p>

        <div className="flex gap-2">
          <button
            onClick={handleDecline}
            disabled={responding}
            className="flex-1 py-2 rounded-lg border border-gray-200 text-sm text-gray-600 hover:bg-gray-50 disabled:opacity-50"
          >No, keep AI</button>
          <button
            onClick={handleAccept}
            disabled={responding}
            className="flex-1 py-2 rounded-lg bg-purple-600 text-white text-sm font-semibold hover:bg-purple-700 disabled:opacity-50"
          >Yes, I'll take it 👋</button>
        </div>
        <button onClick={handleSkip} disabled={responding} className="w-full text-center text-xs text-gray-400 hover:text-gray-600">Skip — pass to next</button>
      </div>
    </div>
  )
}

export default function AiHandoffOfferPopup() {
  const dispatch = useAppDispatch()
  const offers = useAppSelector(s => s.leadAssignment.aiHandoffOffers)

  if (offers.length === 0) return null

  // one card at a time, oldest first (new offers are added at the front); closing / answering it brings the next one in
  const current = offers[offers.length - 1]

  return (
    <div className="fixed top-20 right-6 z-[9999]">   {/* top-right, clear of the sidebar and of the new-lead popup at the bottom-right */}
      <OfferCard
        key={current.assignment_id}
        offer={current}
        waiting={offers.length - 1}
        onDone={() => dispatch(removeAiOffer(current.assignment_id))}
      />
      {offers.length > 1 && (
        <button onClick={() => offers.forEach(o => dispatch(removeAiOffer(o.assignment_id)))}
          className="mt-2 w-full text-center text-xs text-gray-500 hover:text-gray-700 bg-white/90 border border-gray-200 rounded-lg py-1.5 shadow-sm">
          Dismiss all {offers.length} offers
        </button>)}
    </div>
  )
}
