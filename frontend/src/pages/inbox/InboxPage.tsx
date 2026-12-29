// src/pages/inbox/InboxPage.tsx
// WhatsApp-style single-conversation inbox for /wa-cloud/inbox.
import { confirmDialog } from '@/lib/confirmDialog'
import { subscribeStaffEvent } from '@/socket/staffSocket'
import { useEffect, useLayoutEffect, useRef, useState, useCallback } from 'react'
import {
  Search, Send, Info, UserPlus, LogOut, MessageSquare, SquarePen,
  Paperclip, Star, CheckCircle2, RotateCcw, Image as ImageIcon, Video, FileText, Mic, MapPin, Check, CheckCheck, Clock, AlertTriangle,
} from 'lucide-react'
import { useAppSelector, usePermission } from '@/store'
import { conversationApi } from '@/api'
import { getError } from '@/utils'
import toast from 'react-hot-toast'
import ContactInfoDrawer from './ContactInfoDrawer'
import NewChatModal from './NewChatModal'
import { messageLabel } from '@/components/chat/MessageBody'
import { MessageActions, ReplyBar, VoiceButton } from '@/components/chat/ComposerTools'
import ReplyTemplateModal from './ReplyTemplateModal'
import { avatarColor, initials } from './avatar'
import './inbox.css'

declare const window: any

const dayKey = (iso: string) => new Date(iso).toDateString()
const dayLabel = (iso: string) => {
  const d = new Date(iso); const today = new Date(); const yst = new Date(); yst.setDate(today.getDate() - 1)
  if (d.toDateString() === today.toDateString()) return 'Today'
  if (d.toDateString() === yst.toDateString()) return 'Yesterday'
  return d.toLocaleDateString('en-IN', { day: 'numeric', month: 'short', year: 'numeric' })
}
const clockTime = (iso: string) => new Date(iso).toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' })
const listTime = (iso?: string) => {
  if (!iso) return ''
  const d = new Date(iso)
  return d.toDateString() === new Date().toDateString()
    ? clockTime(iso)
    : d.toLocaleDateString('en-IN', { day: '2-digit', month: '2-digit' })
}

const MEDIA_ICON: Record<string, JSX.Element> = {
  image: <ImageIcon size={13} />, video: <Video size={13} />, document: <FileText size={13} />,
  audio: <Mic size={13} />, sticker: <ImageIcon size={13} />, location: <MapPin size={13} />,
}

const MEDIA_LABEL: Record<string, string> = {
  image: 'Photo', video: 'Video', audio: 'Voice message', document: 'Document', sticker: 'Sticker', location: 'Location',
}

const fileSize = (n?: number | null) => {
  if (!n) return ''
  if (n < 1024) return `${n} B`
  if (n < 1024 * 1024) return `${(n / 1024).toFixed(0)} KB`
  return `${(n / 1024 / 1024).toFixed(1)} MB`
}

/** The real photo / video / voice note / file of a message, laid out the way WhatsApp does. */
function MediaBody({ type, media, body }: { type: string; media: any; body: string }) {
  const caption = body ? <div className="wa-media__caption">{body}</div> : null
  let el: JSX.Element
  if (type === 'image' || type === 'sticker') {
    el = (
      <a href={media.url} target="_blank" rel="noreferrer">
        <img className={type === 'sticker' ? 'wa-media__sticker' : 'wa-media__img'} src={media.url} alt={media.filename || type} loading="lazy" />
      </a>
    )
  } else if (type === 'video') {
    el = <video className="wa-media__video" src={media.url} controls preload="metadata" />
  } else if (type === 'audio') {
    el = (
      <div className="wa-media__audio">
        {media.voice && <Mic size={18} className="wa-media__mic" />}
        <audio src={media.url} controls preload="none" />
      </div>
    )
  } else {
    el = (
      <a className="wa-media__doc" href={media.url} target="_blank" rel="noreferrer" download={media.filename || undefined}>
        <FileText size={28} />
        <span className="wa-media__docname">
          <b>{media.filename || 'Document'}</b>
          <small>{[(media.mime || '').split('/').pop()?.toUpperCase(), fileSize(media.size)].filter(Boolean).join(' · ')}</small>
        </span>
      </a>
    )
  }
  return <div className="wa-media">{el}{caption}</div>
}

const LIST_SKELETON = Array.from({ length: 7 })
const THREAD_SKELETON: Array<'in' | 'out'> = ['in', 'in', 'out', 'in', 'out', 'out', 'in', 'out']

function ListSkeleton() {
  return (
    <>
      {LIST_SKELETON.map((_, i) => (
        <div key={i} className="wa-conv">
          <div className="wa-skel wa-skel--avatar" />
          <div className="wa-conv__body" style={{ display: 'flex', flexDirection: 'column', gap: 6 }}>
            <div className="wa-skel" style={{ width: '55%', height: 11 }} />
            <div className="wa-skel" style={{ width: '80%', height: 10 }} />
          </div>
        </div>
      ))}
    </>
  )
}

function ThreadSkeleton() {
  return (
    <div className="wa-skel-thread">
      {THREAD_SKELETON.map((side, i) => (
        <div key={i} className={`wa-row ${side === 'out' ? 'out' : ''}`}>
          <div className="wa-skel wa-skel--bubble" style={{ width: `${40 + (i * 37) % 45}%` }} />
        </div>
      ))}
    </div>
  )
}

function Ticks({ status }: { status: string }) {
  if (status === 'failed') return <AlertTriangle size={12} className="wa-tick failed" />
  if (status === 'queued') return <Clock size={11} className="wa-tick" />
  if (status === 'sent') return <Check size={13} className="wa-tick" />
  if (status === 'read') return <CheckCheck size={13} className="wa-tick read" />
  if (status === 'delivered') return <CheckCheck size={13} className="wa-tick" />
  return null
}

export default function InboxPage() {
  const currentUser = useAppSelector(s => (s as any).auth?.user)
  // Matches ConversationController::send()/index()/messages() exactly — was previously
  // comparing currentUser.role (an object, {name, permissions}) against a list of role-name
  // strings, so it never matched anything and no one ever got the override in this UI even
  // when the backend would have allowed it.
  const canReplyToAny = usePermission('inbox.view_all')

  const [conversations, setConversations] = useState<any[]>([])
  const [activeId, setActiveId]           = useState<number | null>(null)
  const [activeConversation, setActiveConversation] = useState<any>(null)
  const [messages, setMessages]           = useState<any[]>([])
  const [reply, setReply]                 = useState('')
  const [replyTo, setReplyTo]               = useState<{ id: number; who: string; text: string } | null>(null)   // the message being answered (shown above the box)
  const [sending, setSending]             = useState(false)
  const [loadingList, setLoadingList]     = useState(true)
  const [loadingThread, setLoadingThread] = useState(false)
  // Two tabs — every chat I may see, or only the ones assigned to me — plus two toggles that narrow either tab
  const [filter, setFilter]               = useState<'all' | 'mine'>('all')
  // status tabs inside either main tab: All · Unread · Read · Closed (they add up: Unread + Read + Closed = All)
  const [stateTab, setStateTab]           = useState<'all' | 'unread' | 'read' | 'closed'>('all')
  const [stateCounts, setStateCounts]     = useState<Record<string, number>>({})
  // inside "Assigned to me": narrow by where the customer is in my pipeline (the stage of my latest lead for them)
  const [leadStage, setLeadStage]          = useState<'' | 'new' | 'contacted' | 'follow_up' | 'lost' | 'enrolled'>('')
  const [stageCounts, setStageCounts]     = useState<Record<string, number>>({})
  const [onlyUnassigned, setOnlyUnassigned] = useState(false)
  const [onlyStarred, setOnlyStarred]     = useState(false)   // only the chats I starred
  const [search, setSearch]               = useState('')
  const [drawerOpen, setDrawerOpen]       = useState(false)
  const [newChatOpen, setNewChatOpen]     = useState(false)
  const [templateOpen, setTemplateOpen]   = useState(false)
  // WhatsApp lets us type freely for 24 h after the customer's last message; after that only a template can be sent
  const [lastInboundAt, setLastInboundAt]  = useState<string | null>(null)
  const windowOpen = !!lastInboundAt && Date.now() - new Date(lastInboundAt).getTime() < 24 * 3600 * 1000
  const canStartChat = usePermission('inbox.manage')
  // conversation list paging + server-side search
  const [page, setPage]                   = useState(1)
  const [hasMoreConv, setHasMoreConv]     = useState(false)
  const [totalConv, setTotalConv]         = useState(0)
  const [loadingMoreConv, setLoadingMoreConv] = useState(false)
  const [debouncedSearch, setDebouncedSearch] = useState('')
  // thread history paging
  const [hasMoreMsgs, setHasMoreMsgs]     = useState(false)
  const [loadingOlder, setLoadingOlder]   = useState(false)

  const scrollRef = useRef<HTMLDivElement>(null)
  const taRef = useRef<HTMLTextAreaElement>(null)
  const reqRef = useRef(0)   // guards against a slow response for a thread the user already left
  const listReqRef = useRef(0)                                   // same idea for the conversation list
  const prependRef = useRef<{ h: number; top: number } | null>(null) // scroll position to restore after older messages are added on top
  const stickRef = useRef(true)                                  // is the reader at the bottom of the thread?
  const forceBottomRef = useRef(false)                           // a thread was just opened -> start at the newest message

  const active = activeConversation ?? conversations.find(c => c.id === activeId) ?? null
  const canReplyHere = !!active && (canReplyToAny || active.assigned_to === currentUser?.id)

  // ── list ────────────────────────────────────────────────────────────────
  // 30 conversations at a time; the next page loads as you scroll to the bottom (or press "Load more").
  // Search runs on the server, so a customer who is not in the loaded pages can still be found.
  const PER_PAGE = 30
  // Totals shown on the tabs (unread / all / mine / unassigned); refreshed with every list load and every 30 s
  const [tabCounts, setTabCounts] = useState<Record<string, number>>({})
  const fetchConversations = useCallback((p: number) => conversationApi.list({
    mine: filter === 'mine' ? 1 : undefined,
    lead_stage: filter === 'mine' && leadStage ? leadStage : undefined,
    unassigned: filter === 'all' && onlyUnassigned ? 1 : undefined,   // "unassigned" only makes sense in the All tab
    state: stateTab !== 'all' ? stateTab : undefined,
    starred: onlyStarred ? 1 : undefined,
    search: debouncedSearch || undefined,
    page: p,
    per_page: PER_PAGE,
  }), [filter, leadStage, stateTab, onlyUnassigned, onlyStarred, debouncedSearch])

  const loadList = useCallback(() => {
    const token = ++listReqRef.current
    setLoadingList(true)
    fetchConversations(1)
      .then(r => {
        if (listReqRef.current !== token) return   // a newer filter/search superseded this request
        setConversations(r.data.conversations || [])
        if (r.data.counts) setTabCounts(r.data.counts)
        if (r.data.state_counts) setStateCounts(r.data.state_counts)
        if (r.data.stage_counts) setStageCounts(r.data.stage_counts)
        setPage(1); setHasMoreConv(!!r.data.has_more); setTotalConv(r.data.total ?? (r.data.conversations || []).length)
      })
      .catch(e => { if (listReqRef.current === token) toast.error(getError(e)) })
      .finally(() => { if (listReqRef.current === token) setLoadingList(false) })
  }, [fetchConversations])

  const loadListRef = useRef(loadList); loadListRef.current = loadList
  useEffect(() => { loadList() }, [loadList])
  useEffect(() => {
    const t = setInterval(() => {
      if (document.hidden) return
      fetchConversations(1).then(r => { if (r.data.counts) setTabCounts(r.data.counts); if (r.data.state_counts) setStateCounts(r.data.state_counts); if (r.data.stage_counts) setStageCounts(r.data.stage_counts) }).catch(() => {})
    }, 30_000)
    return () => clearInterval(t)
  }, [fetchConversations])
  useEffect(() => { const t = setTimeout(() => setDebouncedSearch(search.trim()), 350); return () => clearTimeout(t) }, [search])

  const loadMoreConversations = async () => {
    if (loadingMoreConv || !hasMoreConv || loadingList) return
    const token = listReqRef.current
    setLoadingMoreConv(true)
    try {
      const r = await fetchConversations(page + 1)
      if (listReqRef.current !== token) return
      const more: any[] = r.data.conversations || []
      // realtime events may have moved rows around meanwhile — never show the same chat twice
      setConversations(prev => { const seen = new Set(prev.map(c => c.id)); return [...prev, ...more.filter(c => !seen.has(c.id))] })
      setPage(page + 1); setHasMoreConv(!!r.data.has_more); setTotalConv(r.data.total ?? totalConv)
    } catch (e) { toast.error(getError(e)) } finally { setLoadingMoreConv(false) }
  }
  const onListScroll = (e: React.UIEvent<HTMLDivElement>) => {
    const el = e.currentTarget
    if (el.scrollHeight - el.scrollTop - el.clientHeight < 240) loadMoreConversations()
  }

  const visibleConversations = conversations

  // ── open a thread ───────────────────────────────────────────────────────
  const openThread = (id: number) => {
    if (id === activeId) return
    const token = ++reqRef.current
    setActiveId(id)
    // Paint the header instantly from the list row we already have, then load messages.
    setActiveConversation(conversations.find(c => c.id === id) ?? null)
    setMessages([]); setLastInboundAt(null); setReplyTo(null)
    setHasMoreMsgs(false); forceBottomRef.current = true; stickRef.current = true
    setLoadingThread(true)
    conversationApi.messages(id)
      .then(r => {
        if (reqRef.current !== token) return   // user moved on — drop this response
        setMessages(r.data.messages || [])
        setHasMoreMsgs(!!r.data.has_more)
        setLastInboundAt(r.data.last_inbound_at ?? null)
        setActiveConversation(r.data.conversation ?? null)
        setConversations(prev => prev.map(c => c.id === id ? { ...c, unread_count: 0 } : c))
      })
      .catch(e => { if (reqRef.current === token) toast.error(getError(e)) })
      .finally(() => { if (reqRef.current === token) setLoadingThread(false) })
  }

  // Where to scroll after the messages change:
  //  • older messages were added on top -> keep what the reader was looking at in place
  //  • a thread was just opened         -> jump to the newest message
  //  • a new message arrived            -> follow it, but only if the reader was already at the bottom
  useLayoutEffect(() => {
    const el = scrollRef.current
    if (!el) return
    if (prependRef.current) { el.scrollTop = el.scrollHeight - prependRef.current.h + prependRef.current.top; prependRef.current = null; return }
    if (forceBottomRef.current && messages.length > 0) { el.scrollTop = el.scrollHeight; forceBottomRef.current = false; stickRef.current = true; return }
    if (stickRef.current) el.scrollTop = el.scrollHeight
  }, [messages])

  /** Earlier messages: the page before the oldest one we have. */
  const loadOlder = async () => {
    if (loadingOlder || loadingThread || !hasMoreMsgs || !activeId || messages.length === 0) return
    const token = reqRef.current
    const el = scrollRef.current
    setLoadingOlder(true)
    prependRef.current = el ? { h: el.scrollHeight, top: el.scrollTop } : null
    try {
      const r = await conversationApi.messages(activeId, { before_id: messages[0].id })
      if (reqRef.current !== token) { prependRef.current = null; return }   // user opened another chat meanwhile
      const older: any[] = r.data.messages || []
      setMessages(prev => { const seen = new Set(prev.map(m => m.id)); return [...older.filter(m => !seen.has(m.id)), ...prev] })
      setHasMoreMsgs(!!r.data.has_more)
    } catch (e) { prependRef.current = null; toast.error(getError(e)) } finally { setLoadingOlder(false) }
  }
  const onThreadScroll = () => {
    const el = scrollRef.current
    if (!el) return
    stickRef.current = el.scrollHeight - el.scrollTop - el.clientHeight < 200
    if (el.scrollTop < 80) loadOlder()
  }

  useEffect(() => {
    if (!taRef.current) return
    taRef.current.style.height = 'auto'
    taRef.current.style.height = Math.min(taRef.current.scrollHeight, 120) + 'px'
  }, [reply])

  // ── realtime ────────────────────────────────────────────────────────────
  // Pushed by Laravel through chat-server's /staff socket (same payload the old Echo `.message.new` carried).
  useEffect(() => {
    let everUp = false
    return subscribeStaffEvent<any>('wa_message_new', ({ message, conversation }) => {
      setConversations(prev => {
        const others = prev.filter(c => c.id !== conversation.id)
        const merged = { ...prev.find(c => c.id === conversation.id), ...conversation }
        return [merged, ...others]
      })
      setActiveId(current => {
        if (current === message.conversation_id) {
          if (message.direction === 'inbound') setLastInboundAt(message.created_at ?? new Date().toISOString())   // the customer wrote: the window is open again
          setMessages(prev => {
            const exists = prev.some(m => m.id === message.id)
            const withSender = { ...message, sentBy: message.sent_by_name ? { name: message.sent_by_name } : message.sentBy }
            return exists ? prev.map(m => m.id === message.id ? { ...m, ...withSender } : m) : [...prev, withSender]
          })
        }
        return current
      })
    }, up => {
      // After a socket reconnect, resync the list — pushes sent while we were offline are lost.
      if (!up) return
      if (everUp) loadListRef.current()
      everUp = true
    })
  }, [])

  // ── claim / release / send ──────────────────────────────────────────────
  const patchActive = (patch: any) => {
    setActiveConversation((c: any) => c ? { ...c, ...patch } : c)
    setConversations(prev => prev.map(c => c.id === activeId ? { ...c, ...patch } : c))
  }

  // star / unstar for me (flips at once, undone if the server refuses) · close / reopen the conversation
  const handleStar = async (c: any) => {
    const next = !c.starred
    const apply = (v: boolean) => {
      setConversations(prev => prev.map(x => x.id === c.id ? { ...x, starred: v } : x))
      setActiveConversation((a: any) => a && a.id === c.id ? { ...a, starred: v } : a)
    }
    apply(next)
    try { await conversationApi.star(c.id, next) } catch (e) { apply(!next); toast.error(getError(e)) }
  }
  const handleClose = async (reopen = false) => {
    if (!active) return
    try {
      const r = reopen ? await conversationApi.reopen(active.id) : await conversationApi.close(active.id)
      patchActive({ status: r.data?.conversation?.status ?? (reopen ? 'open' : 'closed') })
      toast.success(reopen ? 'Conversation reopened.' : 'Conversation closed.')
      loadListRef.current()   // the status tabs' counts change
    } catch (e) { toast.error(getError(e)) }
  }

  const handleClaim = async () => {
    if (!active) return
    try {
      const r = await conversationApi.claim(active.id)
      patchActive(r.data?.conversation ?? { assigned_to: currentUser?.id, assigned_agent: { name: currentUser?.name } })
    } catch (e) { toast.error(getError(e)) }
  }
  const handleRelease = async () => {
    if (!active) return
    try {
      await conversationApi.release(active.id)
      patchActive({ assigned_to: null, assigned_agent: null })
    } catch (e) { toast.error(getError(e)) }
  }

  // a photo / video / audio / document (any time — after 24 h WhatsApp itself decides; its refusal is shown as is)
  const fileRef = useRef<HTMLInputElement>(null)
  const handleSendFile = async (file: File) => {
    if (!activeId) return
    setSending(true)
    try {
      await conversationApi.sendMedia(activeId, file, reply.trim() || undefined, { reply_to: replyTo?.id ?? null })
      setReply(''); setReplyTo(null)
    } catch (e: any) {
      offerTemplate(e)
    } finally { setSending(false) }
  }

  // a recorded voice note — the server turns it into something WhatsApp plays as a voice message
  const handleSendVoice = async (file: File) => {
    if (!activeId || sending) return
    setSending(true)
    try {
      await conversationApi.sendMedia(activeId, file, undefined, { voice: true, reply_to: replyTo?.id ?? null })
      setReplyTo(null)
    } catch (e: any) {
      offerTemplate(e)
    } finally { setSending(false) }
  }

  // an emoji reaction on a message (an empty emoji takes ours off); the message row updates from the server's answer
  const handleReact = async (m: any, emoji: string) => {
    if (!activeId) return
    try {
      const r = await conversationApi.react(activeId, m.id, emoji)
      const saved = r.data?.message
      setMessages(prev => prev.map(x => (x.id === m.id ? { ...x, content: saved?.content ?? x.content } : x)))
    } catch (e) { toast.error(getError(e)) }
  }
  const startReply = (m: any) => {
    setReplyTo({ id: m.id, who: m.direction === 'outbound' ? 'yourself' : (active?.contact?.name || active?.name || 'customer'), text: messageLabel(m) || 'Message' })
    taRef.current?.focus()
  }

  // WhatsApp refuses a normal message 24 h after the customer last wrote (error 131047) — nothing we or a higher price can change. Only an
  // approved template is accepted then, so offer exactly that; any other error is just shown.
  const offerTemplate = async (e: any) => {
    const d = e?.response?.data
    const closed = d?.window_closed === true || /24 hours|re-engagement/i.test(String(d?.message ?? ''))
    if (closed && (await confirmDialog('More than 24 hours have passed since this customer last wrote, so WhatsApp does not accept a normal message — whatever it costs.\n\nSend an approved template instead? (It starts the conversation again.)'))) {
      setTemplateOpen(true)
    } else if (!closed) toast.error(getError(e), { duration: 7000 })
  }

  const handleSend = async () => {
    const body = reply.trim()
    if (!body || !activeId) return
    setSending(true)
    setReply('')
    try {
      await conversationApi.send(activeId, { body, reply_to: replyTo?.id ?? null })
      setReplyTo(null)
    } catch (e) {
      offerTemplate(e)
      setReply(body)
    } finally { setSending(false) }
  }

  // ── message row ─────────────────────────────────────────────────────────
  const renderMessage = (m: any) => {
    const body = m.content?.body ?? (typeof m.content === 'string' ? m.content : '')
    if (m.sender_type === 'system') {
      return <div key={m.id} className="wa-row sys"><span className="wa-sysmsg">{body || '[system message]'}</span></div>
    }
    const out = m.direction === 'outbound'
    const senderName = out ? (m.sentBy?.name || (m.sender_type === 'bot' ? 'AI Agent' : 'Agent')) : null
    const quote = m.content?.reply_to as { body?: string; type?: string; direction?: string } | undefined
    const mine = (m.content?.my_reaction as string | undefined) || null
    const canAct = canReplyHere && !!m.id && !['revoked', 'masked', 'reaction', 'system'].includes(String(m.type))
    const media = m.type && m.type !== 'text' && m.type !== 'interactive' && m.type !== 'button' ? m.type : null
    return (
      <div key={m.id} className={`wa-row ${out ? 'out' : ''}`}>
        <div className={`wa-bubble group ${mine ? 'wa-bubble--reacted' : ''}`} style={mine ? { marginBottom: 14 } : undefined}>
          {canAct && <MessageActions mine={out} current={mine} onReply={() => startReply(m)} onReact={(e) => void handleReact(m, e)} />}
          {senderName && <div className="wa-bubble__sender">{senderName}</div>}
          {quote && (
            <div style={{ borderLeft: '4px solid #25d366', background: 'rgba(0,0,0,.05)', borderRadius: 4, padding: '3px 8px', marginBottom: 4, fontSize: 12, color: '#54656f' }}>
              <div style={{ fontWeight: 600, color: '#128c7e' }}>{quote.direction === 'outbound' ? 'You' : 'Customer'}</div>
              <div>{quote.body || messageLabel({ type: quote.type })}</div>
            </div>
          )}
          {media && m.content?.media?.url
            ? <MediaBody type={media} media={m.content.media} body={body} />
            : media
              ? <span className="wa-bubble__media">{MEDIA_ICON[media] ?? <FileText size={13} />}{body || MEDIA_LABEL[media] || `[${media}]`}</span>
              : <span>{body}</span>}
          <span className="wa-bubble__meta">
            {clockTime(m.created_at)}
            {out && <Ticks status={m.status} />}
          </span>
          {mine && <span style={{ position: 'absolute', bottom: -14, right: 8, background: '#fff', border: '1px solid #e9edef', borderRadius: 999, padding: '0 4px', fontSize: 14, lineHeight: '20px', boxShadow: '0 1px 1px rgba(0,0,0,.1)' }}>{mine}</span>}
        </div>
      </div>
    )
  }

  const threadBody = () => {
    if (loadingThread) return <ThreadSkeleton />
    if (messages.length === 0) return <div className="wa-center-pad">No messages in this conversation yet.</div>
    const rows: JSX.Element[] = []
    if (hasMoreMsgs) {
      rows.push(
        <div key="earlier" className="wa-earlier">
          <button type="button" onClick={loadOlder} disabled={loadingOlder}>{loadingOlder ? 'Loading earlier messages…' : '↑ Load earlier messages'}</button>
        </div>
      )
    } else {
      rows.push(<div key="start" className="wa-earlier wa-earlier--end">Start of conversation</div>)
    }
    let lastDay = ''
    for (const m of messages) {
      const k = dayKey(m.created_at)
      if (k !== lastDay) {
        rows.push(<div key={`d-${k}`} className="wa-daysep"><span>{dayLabel(m.created_at)}</span></div>)
        lastDay = k
      }
      rows.push(renderMessage(m))
    }
    return rows
  }

  return (
    <div className={`wa-inbox ${drawerOpen && active ? 'has-drawer' : ''}`}>
      {/* ── conversation list ──────────────────────────────────── */}
      <div className="wa-list">
        <div className="wa-list__head">
          <div style={{ display: 'flex', gap: 8, alignItems: 'center' }}>
            <div className="wa-search" style={{ flex: 1 }}>
              <Search size={15} color="#667781" />
              <input placeholder="Search name or number" value={search} onChange={e => setSearch(e.target.value)} />
            </div>
            {canStartChat && <button className="wa-iconbtn" title="New chat" aria-label="New chat" onClick={() => setNewChatOpen(true)}><SquarePen size={18} /></button>}
          </div>
          <div className="wa-tabs" role="tablist">
            {([['all', 'All chats'], ['mine', 'Assigned to me']] as const).map(([f, label]) => (
              <button key={f} role="tab" aria-selected={filter === f} className={`wa-tab ${filter === f ? 'is-active' : ''}`} onClick={() => { setFilter(f); setLeadStage(''); if (f === 'mine') setOnlyUnassigned(false) }}>
                {label}
                {f !== 'all' && tabCounts[f] !== undefined && <span className="wa-chip__count" title={`${tabCounts[f]} chat(s)`}>{tabCounts[f] > 999 ? '999+' : tabCounts[f]}</span>}
              </button>
            ))}
          </div>
          <div className="wa-subtabs" role="tablist" aria-label="Chat status">
            {([['all', 'All'], ['unread', 'Unread'], ['read', 'Read'], ['closed', 'Closed']] as const).map(([k, label]) => (
              <button key={k} role="tab" aria-selected={stateTab === k} className={`wa-subtab ${stateTab === k ? 'is-active' : ''}`} onClick={() => setStateTab(k)}>
                {label}<span className={`wa-subtab__n ${k === 'unread' && (stateCounts.unread ?? 0) > 0 ? 'is-alert' : ''}`}>{stateCounts[k] !== undefined ? (stateCounts[k] > 999 ? '999+' : stateCounts[k]) : ''}</span>
              </button>
            ))}
          </div>
          {filter === 'mine' && (
            <div className="wa-subtabs" role="tablist" aria-label="Lead stage" style={{ marginTop: 6 }}>
              {([['', 'All', 'all'], ['new', 'New', 'new'], ['contacted', 'Contacted', 'contacted'], ['follow_up', 'Follow-up', 'follow_up'], ['lost', 'Lost', 'lost'], ['enrolled', 'Converted', 'enrolled']] as const).map(([k, label, ck]) => (
                <button key={k || 'all'} role="tab" aria-selected={leadStage === k} className={`wa-subtab ${leadStage === k ? 'is-active' : ''}`} onClick={() => setLeadStage(k)}>
                  {label}<span className="wa-subtab__n">{stageCounts[ck] !== undefined ? (stageCounts[ck] > 999 ? '999+' : stageCounts[ck]) : ''}</span>
                </button>
              ))}
            </div>
          )}
          {(
            <div className="wa-filters" style={{ marginTop: 8 }}>
              <button className={`wa-chip ${onlyStarred ? 'is-active' : ''}`} aria-pressed={onlyStarred} onClick={() => setOnlyStarred(v => !v)}>★ Starred{tabCounts.starred !== undefined && <span className="wa-chip__count">{tabCounts.starred}</span>}</button>
              {filter === 'all' && (
              <button className={`wa-chip ${onlyUnassigned ? 'is-active' : ''}`} aria-pressed={onlyUnassigned} onClick={() => setOnlyUnassigned(v => !v)}>
                Unassigned
                {tabCounts.unassigned !== undefined && <span className="wa-chip__count" title={`${tabCounts.unassigned} chat(s) waiting for someone`}>{tabCounts.unassigned > 999 ? '999+' : tabCounts.unassigned}</span>}
              </button>
              )}
            </div>
          )}
        </div>
        <div className="wa-list__scroll" onScroll={onListScroll}>
          {loadingList ? (
            <ListSkeleton />
          ) : visibleConversations.length === 0 ? (
            <div className="wa-center-pad">No conversations{search ? ' match your search' : ' yet'}.</div>
          ) : <>{visibleConversations.map(c => {
            const nm = c.contact_name || c.contact?.name || c.phone
            const number = c.wa_phone_number ?? c.waPhoneNumber
            const numberLabel = number?.label || number?.display_number
            const last = c.last_message ?? c.lastMessage
            const preview = last?.content?.body
              || (last?.content?.template ? `[Template] ${last.content.template}` : '')
              || (last?.type && last.type !== 'text' ? messageLabel(last) : '')
            return (
              <div key={c.id} className={`wa-conv ${activeId === c.id ? 'is-active' : ''}`} onClick={() => openThread(c.id)}>
                <div className="wa-avatar" style={{ background: avatarColor(c.phone || nm) }}>{initials(nm)}</div>
                <div className="wa-conv__body">
                  <div className="wa-conv__row1">
                    <span className="wa-conv__name">{nm}{c.phone && nm !== c.phone && <span style={{ fontWeight: 400, color: 'var(--wa-muted)' }}> · {c.phone}</span>}</span>
                    <span className="wa-conv__time">
                      <button type="button" aria-label={c.starred ? 'Unstar chat' : 'Star chat'} title={c.starred ? 'Starred' : 'Star this chat'} onClick={e => { e.stopPropagation(); handleStar(c) }}
                        style={{ background: 'none', border: 0, cursor: 'pointer', padding: '0 4px 0 0', fontSize: 14, lineHeight: 1, color: c.starred ? '#f59e0b' : '#c4c9d0' }}>{c.starred ? '★' : '☆'}</button>
                      {listTime(c.last_message_at)}
                    </span>
                  </div>
                  <div className="wa-conv__row2">
                    <span className="wa-conv__preview">
                      {last?.direction === 'outbound' ? 'You: ' : ''}{preview || (nm === c.phone ? '' : c.phone)}
                    </span>
                    {c.unread_count > 0 && <span className="wa-badge">{c.unread_count}</span>}
                  </div>
                  <div className="wa-conv__tags">
                    {c.assigned_to
                      ? <span className={`wa-tag ${c.assigned_to === currentUser?.id ? 'wa-tag--mine' : ''}`}>
                          👤 {c.assigned_to === currentUser?.id ? 'You' : (c.assigned_agent?.name || c.assignedAgent?.name || 'Assigned')}
                        </span>
                      : <span className="wa-tag wa-tag--unassigned">Unassigned</span>}
                    {numberLabel && <span className="wa-tag" title="WA Cloud number this arrived on">☁️ {numberLabel}</span>}
                    {c.status && c.status !== 'open' && <span className="wa-tag">{c.status}</span>}
                  </div>
                </div>
              </div>
            )
          })}
            <div className="wa-list__foot">
              {hasMoreConv
                ? <button type="button" onClick={loadMoreConversations} disabled={loadingMoreConv}>{loadingMoreConv ? 'Loading…' : `Load more · ${visibleConversations.length} of ${totalConv}`}</button>
                : <span>{visibleConversations.length} conversation{visibleConversations.length === 1 ? '' : 's'} · all loaded</span>}
            </div></>}
        </div>
      </div>

      <ReplyTemplateModal open={templateOpen} onClose={() => setTemplateOpen(false)} conversation={active}
        onSent={() => { if (activeId) conversationApi.messages(activeId, { peek: 1 }).then(r => setMessages(r.data.messages || [])).catch(() => {}) }} />
      <NewChatModal open={newChatOpen} onClose={() => setNewChatOpen(false)} onStarted={async id => {
        // refresh the list so the new thread is in it, then open it
        setActiveId(null)
        await conversationApi.list({ page: 1, per_page: PER_PAGE }).then(r => setConversations(prev => {
          const fresh: any[] = r.data.conversations || []; const seen = new Set(fresh.map(c => c.id)); return [...fresh, ...prev.filter(c => !seen.has(c.id))]
        })).catch(() => {})
        openThread(id)
      }} />

      {/* ── chat thread ────────────────────────────────────────── */}
      {!active ? (
        <div className="wa-empty">
          <div className="wa-empty__icon"><MessageSquare size={40} /></div>
          <div style={{ fontWeight: 600, color: '#111b21' }}>Select a conversation</div>
          <div>Pick a chat on the left to view and reply to the thread.</div>
        </div>
      ) : (
        <div className="wa-thread">
          <div className="wa-thread__head">
            <button className="wa-avatar" onClick={() => setDrawerOpen(true)} title="Contact info"
              style={{ border: 0, cursor: 'pointer', background: avatarColor(active.phone || active.contact_name || '') }}>
              {initials(active.contact_name || active.contact?.name || active.phone)}
            </button>
            <div className="wa-thread__title" onClick={() => setDrawerOpen(true)} role="button" tabIndex={0}
              onKeyDown={e => { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); setDrawerOpen(true) } }}
              title="Open contact info">
              <div className="wa-thread__name">{active.contact_name || active.contact?.name || active.phone}</div>
              <div className="wa-thread__sub">
                {active.phone}
                {(() => {
                  const number = active.wa_phone_number ?? active.waPhoneNumber
                  const numberLabel = number?.label || number?.display_number
                  return numberLabel ? ` · ☁️ ${numberLabel}` : ''
                })()}
                {active.assigned_to
                  ? ` · ${active.assigned_to === currentUser?.id ? 'assigned to you' : `assigned to ${active.assigned_agent?.name || active.assignedAgent?.name || 'another agent'}`}`
                  : ' · unassigned'}
              </div>
            </div>
            <div className="wa-thread__actions">
              <button className="wa-iconbtn" title={active.starred ? 'Starred — click to unstar' : 'Star this chat'} aria-pressed={!!active.starred} onClick={() => handleStar(active)}>
                <Star size={16} fill={active.starred ? '#f59e0b' : 'none'} color={active.starred ? '#f59e0b' : undefined} />
              </button>
              {(active.assigned_to === currentUser?.id || canReplyToAny) && (active.status === 'closed'
                ? <button className="wa-iconbtn" title="Reopen conversation" onClick={() => handleClose(true)}><RotateCcw size={16} /></button>
                : <button className="wa-iconbtn" title="Close conversation" onClick={() => handleClose(false)}><CheckCircle2 size={16} /></button>)}
              {!active.assigned_to ? (
                <button className="wa-iconbtn" title="Claim conversation" onClick={handleClaim}><UserPlus size={16} /></button>
              ) : (active.assigned_to === currentUser?.id || canReplyToAny) ? (
                <button className="wa-iconbtn" title="Release conversation" onClick={handleRelease}><LogOut size={16} /></button>
              ) : null}
              <button
                className={`wa-iconbtn ${drawerOpen ? 'is-active' : ''}`}
                title="Contact info"
                onClick={() => setDrawerOpen(v => !v)}
              >
                <Info size={16} />
              </button>
            </div>
          </div>

          <div ref={scrollRef} className="wa-thread__scroll" onScroll={onThreadScroll}>
            {threadBody()}
          </div>

          {canReplyHere && !windowOpen && !loadingThread && (
            <div style={{ background: '#fef3c7', color: '#92400e', fontSize: 12, padding: '6px 14px' }}>
              It has been more than 24 hours since the customer wrote. You can still send a message or a file — WhatsApp may refuse it, and if so use the template button instead.
            </div>
          )}
          {canReplyHere && replyTo && <div style={{ padding: '6px 12px 0', background: '#f0f2f5' }}><ReplyBar who={replyTo.who} text={replyTo.text} onCancel={() => setReplyTo(null)} /></div>}
          <div className="wa-composer">
            {canReplyHere && (
              <>
                <button className="wa-iconbtn" title="Attach a photo, video, audio or document" aria-label="Attach a file" disabled={sending} onClick={() => fileRef.current?.click()}><Paperclip size={18} /></button>
                <input ref={fileRef} type="file" hidden accept="image/jpeg,image/png,video/mp4,video/3gpp,audio/*,application/pdf,.doc,.docx,.xls,.xlsx,.ppt,.pptx,.txt,.csv,.zip"
                  onChange={e => { const f = e.target.files?.[0]; e.target.value = ''; if (f) void handleSendFile(f) }} />
                <button className="wa-iconbtn" title="Send an approved template" aria-label="Send a template" onClick={() => setTemplateOpen(true)}><FileText size={18} /></button>
              </>
            )}
            <textarea
              ref={taRef}
              rows={1}
              placeholder={
                !canReplyHere
                  ? (active.assigned_to ? `Assigned to ${active.assigned_agent?.name || active.assignedAgent?.name || 'another agent'} — view only` : 'Claim this conversation to reply')
                  : 'Type a message'
              }
              value={reply}
              disabled={!canReplyHere || sending}
              onChange={e => setReply(e.target.value)}
              onKeyDown={e => {
                if (e.key === 'Enter' && !e.shiftKey) { e.preventDefault(); handleSend() }
              }}
            />
            {canReplyHere && !reply.trim()
              ? <VoiceButton busy={sending} onRecorded={(f) => void handleSendVoice(f)} />
              : <button className="wa-send" onClick={handleSend} disabled={!canReplyHere || sending || !reply.trim()}>
                  <Send size={18} />
                </button>}
          </div>
        </div>
      )}

      {/* ── contact info drawer (stays mounted while a chat is open; the grid
             column animates its width, so no remount / refetch on toggle) ─── */}
      {active && (
        <ContactInfoDrawer
          open={drawerOpen}
          contactId={active.contact_id ?? active.contact?.id ?? null}
          fallbackName={active.contact_name || active.contact?.name || ''}
          fallbackPhone={active.phone || ''}
          conversationMeta={{
            assignedAgent: active.assigned_to === currentUser?.id ? 'You' : (active.assigned_agent?.name ?? active.assignedAgent?.name ?? null),
            status: active.status,
          }}
          onClose={() => setDrawerOpen(false)}
          onContactChanged={(contact) => {
            if (!contact) return
            patchActive({ contact_name: contact.name, contact: { ...(active.contact ?? {}), ...contact } })
          }}
        />
      )}
    </div>
  )
}
