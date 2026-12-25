import { useCallback, useEffect, useRef, useState, type RefObject } from 'react';
import { confirmDialog } from '@/lib/confirmDialog'
import { useTranslation } from 'react-i18next';
import { ChevronDown, CornerUpLeft, Loader2, MessageSquare, Smile, Trash2 } from 'lucide-react';
import { messageApi, sessionApi, type Chat } from '../../api/api';
import { getMediaSrc, senderKey, type ChatMessageView } from '../../utils/chatMessages';
import MessageBody from './MessageBody';

// Stable per-sender colour for group message labels, like WhatsApp gives each participant a colour.
// Hashed from the sender's name so the same person keeps the same colour across a session. The palette
// is tuned to stay legible on both the light and dark incoming-bubble backgrounds.
const SENDER_COLORS = ['#d1416f', '#7c5cff', '#0a86c4', '#1a8f5c', '#c26a00', '#c0392b', '#0e7c86', '#8e44ad'];
const senderColor = (name: string): string => {
  let hash = 0;
  for (let i = 0; i < name.length; i++) hash = (hash * 31 + name.charCodeAt(i)) | 0;
  return SENDER_COLORS[Math.abs(hash) % SENDER_COLORS.length];
};

/** Message types whose bytes can be fetched on demand even when the list carried no media info for them. */
const FETCHABLE_TYPES = new Set(['image', 'video', 'audio', 'voice', 'document', 'sticker']);
const TYPE_ICON: Record<string, string> = { audio: '🎤', voice: '🎤', image: '🖼️', sticker: '🖼️', video: '🎬', document: '📄' };
/** What we say to the customer when we could not open what they sent — by what it was. */
const resendText = (type: string): string => {
  const what = type === 'voice' || type === 'audio' ? 'voice message' : type === 'document' ? 'document' : type === 'video' ? 'video' : type === 'sticker' ? 'sticker' : 'photo';
  return `Hi, we could not open the ${what} you sent. Could you please send it again? Thank you!`;
};
const TYPE_LABEL: Record<string, string> = { audio: 'Voice message', voice: 'Voice message', image: 'Photo', sticker: 'Sticker', video: 'Video', document: 'Document' };

/** base64 / data: payload → object URL, so a big file is not held as a giant string in the DOM. */
function dataToBlobUrl(media: { mimetype?: string; data?: string }): string | null {
  if (!media.data) return null;
  if (media.data.startsWith('http')) return media.data;
  try {
    const b64 = media.data.startsWith('data:') ? media.data.slice(media.data.indexOf(',') + 1) : media.data;
    const bin = atob(b64);
    const bytes = new Uint8Array(bin.length);
    for (let i = 0; i < bin.length; i++) bytes[i] = bin.charCodeAt(i);
    return URL.createObjectURL(new Blob([bytes], { type: media.mimetype || 'application/octet-stream' }));
  } catch {
    return null;
  }
}

interface ChatThreadProps {
  /** Needed to fetch a message's media on demand; null before a session is chosen. */
  sessionId: string | null;
  activeChat: Chat;
  messages: ChatMessageView[];
  loadingMessages: boolean;
  messagesError: boolean;
  messagesContainerRef: RefObject<HTMLDivElement>;
  onMediaLoad: () => void;
  onOpenImage: (messageId: string) => void;
  onReply: (message: ChatMessageView) => void;
  onReact: (message: ChatMessageView, emoji: string) => void;
  onDelete: (message: ChatMessageView) => void;
}

// The messages area of the active chat room: the bubble list (media, quotes, reactions, hover
// actions) plus the floating scroll-to-bottom button. The page owns the message query and the
// scroll-position hook (its containerRef is handed down); reply/react/delete/lightbox intents go
// back up as callbacks.
function ChatThread({
  sessionId,
  activeChat,
  messages,
  loadingMessages,
  messagesError,
  messagesContainerRef,
  onMediaLoad,
  onOpenImage,
  onReply,
  onReact,
  onDelete,
}: ChatThreadProps) {
  const { t } = useTranslation();

  // Media the message list did not inline. The route serves the bytes as an attachment
  // (Content-Disposition), and the list only carries payloads up to
  // MESSAGE_LIST_INLINE_MEDIA_BUDGET_BYTES — past that a row arrives as `{ omitted: true }`. Without
  // this fetch the placeholder is terminal: this thread requests the largest page size and caches it
  // with staleTime Infinity, so an older attachment in a media-heavy chat has no other route to it.
  // Keyed by message id, not one shared slot: a viewer can click a second placeholder before the
  // first resolves, and each download owns its own lifecycle. Sharing one slot let the second click
  // overwrite the first, after which whichever settled first cleared the other's state — re-enabling
  // a button whose fetch was still open, and landing a failure marker on the wrong bubble.
  const [mediaFetch, setMediaFetch] = useState<Record<string, 'loading' | 'failed'>>({});
  // WHY a file could not be loaded, per message — so the bubble can say what to do instead of just "unavailable".
  const [mediaWhy, setMediaWhy] = useState<Record<string, string>>({});
  // 'old' / 'undeliverable' → only the customer can fix it (ask them to resend); 'unreachable' → just try again.
  const [mediaKind, setMediaKind] = useState<Record<string, 'old' | 'undeliverable' | 'unreachable'>>({});
  const [resendState, setResendState] = useState<Record<string, 'sending' | 'sent' | 'error'>>({});
  // Media fetched on demand, by message id → object URL, so a voice note / photo / video / document shows in the bubble itself.
  const [loadedMedia, setLoadedMedia] = useState<Record<string, string>>({});
  const loadedRef = useRef<Record<string, string>>({});
  loadedRef.current = loadedMedia;
  // Another chat (or leaving this one) → release every object URL loaded for the old chat, so a long session does not keep growing.
  useEffect(() => {
    setLoadedMedia({}); setMediaFetch({}); setMediaWhy({}); setMediaKind({}); setResendState({});
    return () => { Object.values(loadedRef.current).forEach(u => { if (u.startsWith('blob:')) URL.revokeObjectURL(u); }); };
  }, [activeChat.id, sessionId]);

  const downloadMedia = useCallback(
    async (message: ChatMessageView) => {
      const messageId = message.waMessageId;
      if (!sessionId || !messageId) return;
      setMediaFetch(prev => ({ ...prev, [messageId]: 'loading' }));
      let why = 'The gateway could not be reached. Try again.';
      let kind: 'old' | 'undeliverable' | 'unreachable' = 'unreachable';
      try {
        let url: string | null = null;
        try {
          // 1) the copy the gateway stored when the message arrived
          let blob = await sessionApi.getMessageMediaBlob(sessionId, activeChat.id, messageId);
          // The gateway serves this as a generic download (application/octet-stream); <audio> needs the real type, and WhatsApp voice notes are Ogg/Opus.
          if ((message.type === 'voice' || message.type === 'audio') && !blob.type.startsWith('audio/')) {
            blob = new Blob([blob], { type: 'audio/ogg; codecs=opus' });
          }
          url = URL.createObjectURL(blob);
        } catch {
          // 2) the gateway never kept it (arrived while it was not capturing, or over its size limit) — ask WhatsApp itself
          const history = await sessionApi.getChatHistory(sessionId, activeChat.id, 100, true);
          const hit = history.find(h => h.id === messageId);
          url = hit?.media ? dataToBlobUrl(hit.media) : null;
          kind = hit ? 'undeliverable' : 'old';
          why = !hit
            ? 'The gateway did not save this file and it is older than the last 100 messages WhatsApp can list. Ask the customer to send it again.'
            : 'The gateway did not save this file and WhatsApp could not deliver it (expired, failed to decrypt, or media download is switched off on the gateway). Ask the customer to send it again.';
        }
        if (!url) throw new Error('no media');
        setLoadedMedia(prev => ({ ...prev, [messageId]: url! }));
        setMediaFetch(prev => { const next = { ...prev }; delete next[messageId]; return next; });
      } catch {
        setMediaWhy(prev => ({ ...prev, [messageId]: why }));
        setMediaKind(prev => ({ ...prev, [messageId]: kind }));
        // Nothing anywhere has the bytes (URL-based send, media download disabled on the gateway, expired on WhatsApp): say so on the bubble.
        setMediaFetch(prev => ({ ...prev, [messageId]: 'failed' }));
      }
    },
    [sessionId, activeChat.id],
  );

  // "Ask customer to resend": a polite WhatsApp message, sent only after the agent has seen the exact words and confirmed.
  const askToResend = useCallback(async (message: ChatMessageView) => {
    const key = message.waMessageId;
    if (!sessionId || !key) return;
    const text = resendText(message.type);
    if (!(await confirmDialog(`Send this to the customer?\n\n"${text}"`))) return;
    setResendState(prev => ({ ...prev, [key]: 'sending' }));
    try {
      await messageApi.sendText(sessionId, activeChat.id, text);
      setResendState(prev => ({ ...prev, [key]: 'sent' }));
    } catch {
      setResendState(prev => ({ ...prev, [key]: 'error' }));
    }
  }, [sessionId, activeChat.id]);

  // Scroll-to-bottom button visibility. The main scroll-position memory is owned by
  // useChatScrollPosition, which doesn't expose its pin state (intentionally — that would re-render
  // the whole room on every scroll). This small listener tracks only the boolean "user is far from
  // the bottom" so we can float the jump button.
  const [showJumpToBottom, setShowJumpToBottom] = useState(false);
  useEffect(() => {
    const el = messagesContainerRef.current;
    if (!el) return undefined;
    const onScroll = () => {
      // 120px gap = a couple of message bubbles before counting as "scrolled up".
      setShowJumpToBottom(el.scrollHeight - el.scrollTop - el.clientHeight > 120);
    };
    onScroll(); // sync initial position (e.g. saved restore landed above the bottom)
    el.addEventListener('scroll', onScroll, { passive: true });
    return () => el.removeEventListener('scroll', onScroll);
  });

  const handleJumpToBottom = useCallback(() => {
    const el = messagesContainerRef.current;
    if (!el) return;
    el.scrollTo({ top: el.scrollHeight, behavior: 'smooth' });
  }, [messagesContainerRef]);

  // Reset the jump button whenever the active chat changes: the new chat's content is restored by
  // useChatScrollPosition and our listener will resync on its first scroll tick.
  useEffect(() => {
    setShowJumpToBottom(false);
  }, [activeChat?.id]);

  // Helper formats
  const formatTime = (timestamp?: number) => {
    if (!timestamp) return '';
    return new Date(timestamp * 1000).toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' });
  };

  // position:relative so the scroll-to-bottom button can float inside.
  return (
    <div className="room-messages" ref={messagesContainerRef}>
      {/* Floating scroll-to-bottom button. Hidden while loading (no height to measure yet)
          and when the user is already at/near the bottom. */}
      {showJumpToBottom && !loadingMessages && (
        <button
          type="button"
          className="scroll-to-bottom-btn"
          onClick={handleJumpToBottom}
          aria-label={t('chats.scrollToBottom')}
          title={t('chats.scrollToBottom')}
        >
          <ChevronDown size={22} />
        </button>
      )}
      {loadingMessages ? (
        <div className="messages-loading">
          <Loader2 className="animate-spin" size={32} />
          <span>{t('chats.loadingMessages')}</span>
        </div>
      ) : messagesError ? (
        <div className="messages-empty">
          <MessageSquare size={32} />
          <span>{t('chats.loadMessagesError')}</span>
        </div>
      ) : messages.length === 0 ? (
        <div className="messages-empty">
          <MessageSquare size={32} />
          <span>{t('chats.noMessagesInChat')}</span>
        </div>
      ) : (
        messages.map((msg, index) => {
          const isMe = msg.direction === 'outgoing';
          const formattedTime = formatTime(msg.timestamp || Math.floor(new Date(msg.createdAt).getTime() / 1000));

          // Label who posted, WhatsApp-style: only in groups, only on incoming messages,
          // and only on the first of a consecutive run from the same sender (so a burst
          // from one person isn't repeated on every bubble).
          const prev = messages[index - 1];
          const showSender = Boolean(
            activeChat?.isGroup &&
            !isMe &&
            msg.chatName &&
            // Key the run on the stable sender id (participant JID), not the display
            // name — two participants who share a pushName must still start a new run.
            (!prev || prev.direction === 'outgoing' || senderKey(prev) !== senderKey(msg)),
          );

          const isMediaMessage = msg.type !== 'text';
          const mediaInfo = msg.metadata?.media;

          const renderMedia = () => {
            if (msg.type === 'revoked') return null;
            // location/call have no downloadable media payload — render them before the
            // mediaInfo gate. The raw body (a base64 thumbnail / empty token) is suppressed below.
            if (msg.type === 'location') {
              // Prefer lat/lng from metadata for an interactive OSM embed; fall back to the base64 thumbnail.
              const loc = (msg.metadata as any)?.location as { lat?: number; lng?: number; name?: string; address?: string } | undefined;
              if (loc?.lat !== undefined && loc?.lng !== undefined) {
                const mapUrl = `https://www.openstreetmap.org/export/embed.html?bbox=${loc.lng - 0.01},${loc.lat - 0.01},${loc.lng + 0.01},${loc.lat + 0.01}&layer=mapnik&marker=${loc.lat},${loc.lng}`;
                const label = loc.name || loc.address || t('chats.media.location');
                return (
                  <div className="message-location">
                    <iframe src={mapUrl} width="220" height="150" style={{ border: 'none', borderRadius: 8, display: 'block' }} loading="lazy" title={label} />
                    <a href={`https://www.openstreetmap.org/?mlat=${loc.lat}&mlon=${loc.lng}`} target="_blank" rel="noopener noreferrer" className="message-media-omitted" style={{ display: 'block', marginTop: 4 }}>
                      📍 {label}
                    </a>
                  </div>
                );
              }
              const thumb = msg.body && msg.body.length > 100 ? `data:image/jpeg;base64,${msg.body}` : '';
              return (
                <div className="message-location">
                  {thumb && <img src={thumb} alt="" onLoad={onMediaLoad} className="chat-location-media" />}
                  <span className="message-media-omitted">📍 {t('chats.media.location')}</span>
                </div>
              );
            }
            if (msg.type === 'call') {
              const call = msg.metadata?.call;
              const callKey = call?.video
                ? call.missed
                  ? 'callVideoMissed'
                  : 'callVideo'
                : call?.missed
                  ? 'callMissed'
                  : 'call';
              return (
                <div className="message-media-omitted">
                  {`${call?.video ? '📹' : '📞'} ${t(`chats.media.${callKey}`)}`}
                </div>
              );
            }
            // Poll messages: render the question + options bar chart (vote counts from metadata).
            if (msg.type === 'poll') {
              const poll = (msg.metadata as any)?.poll as { question?: string; options?: { name: string; votes?: number }[] } | undefined;
              const totalVotes = (poll?.options ?? []).reduce((s, o) => s + (o.votes ?? 0), 0);
              return (
                <div style={{ minWidth: 180 }}>
                  <p style={{ fontWeight: 600, fontSize: 13, marginBottom: 8 }}>📊 {poll?.question || msg.body}</p>
                  {(poll?.options ?? []).map((opt, i) => {
                    const pct = totalVotes > 0 ? Math.round(((opt.votes ?? 0) / totalVotes) * 100) : 0;
                    return (
                      <div key={i} style={{ marginBottom: 6 }}>
                        <div style={{ position: 'relative', background: '#f3f4f6', borderRadius: 4, overflow: 'hidden', height: 28 }}>
                          <div style={{ position: 'absolute', top: 0, left: 0, bottom: 0, background: 'rgba(59,130,246,0.15)', width: `${pct}%`, transition: 'width 0.3s' }} />
                          <div style={{ position: 'relative', display: 'flex', justifyContent: 'space-between', padding: '4px 8px', fontSize: 12 }}>
                            <span>{opt.name}</span>
                            <span style={{ color: '#6b7280' }}>{opt.votes ?? 0} ({pct}%)</span>
                          </div>
                        </div>
                      </div>
                    );
                  })}
                  {totalVotes > 0 && <p style={{ fontSize: 11, color: '#9ca3af', marginTop: 4 }}>{totalVotes} vote{totalVotes !== 1 ? 's' : ''}</p>}
                </div>
              );
            }
            // A voice note / file whose media info never reached the page used to draw NOTHING. It now always shows a
            // tappable placeholder, and tapping fetches the bytes (stored copy first, then WhatsApp history).
            const canFetch = FETCHABLE_TYPES.has(msg.type) && !!msg.waMessageId;
            if (!mediaInfo && !canFetch) return null;
            const loadedSrc = msg.waMessageId ? loadedMedia[msg.waMessageId] : undefined;
            if ((!mediaInfo || mediaInfo.omitted) && !loadedSrc) {
              const fetchState = msg.waMessageId ? mediaFetch[msg.waMessageId] : undefined;
              const isVoice = msg.type === 'voice' || msg.type === 'audio';
              const label = fetchState === 'failed'
                ? t('chats.status.mediaUnavailable', { defaultValue: 'Media not available' })
                : isVoice ? t('chats.media.playVoice', { defaultValue: 'Play voice message' })
                : msg.type === 'document' ? (mediaInfo?.filename || t('chats.media.openDocument', { defaultValue: 'Open document' }))
                : t('chats.media.load', { defaultValue: 'Load {{what}}', what: (TYPE_LABEL[msg.type] ?? 'file').toLowerCase() });
              return (
                <>
                <button
                  type="button"
                  className="message-media-omitted"
                  onClick={() => void downloadMedia(msg)}
                  disabled={!sessionId || !msg.waMessageId || fetchState === 'loading'}
                  title={fetchState === 'failed' ? (msg.waMessageId && mediaWhy[msg.waMessageId]) || undefined : undefined}
                >
                  {fetchState === 'loading' ? (
                    <Loader2 size={14} className="animate-spin" />
                  ) : (
                    <>{TYPE_ICON[msg.type] ?? '📎'} {label}</>
                  )}
                </button>
                {fetchState === 'failed' && msg.waMessageId && mediaWhy[msg.waMessageId] && (
                  <div style={{ fontSize: 11, color: '#6b7280', marginTop: 4, maxWidth: 260 }}>{mediaWhy[msg.waMessageId]}</div>
                )}
                {fetchState === 'failed' && msg.waMessageId && (
                  <div style={{ display: 'flex', gap: 6, marginTop: 6, flexWrap: 'wrap' }}>
                    {mediaKind[msg.waMessageId] === 'unreachable' && (
                      <button type="button" className="message-media-omitted" onClick={() => void downloadMedia(msg)}>
                        {t('chats.media.tryAgain', { defaultValue: 'Try again' })}
                      </button>
                    )}
                    {mediaKind[msg.waMessageId] !== 'unreachable' && msg.direction === 'incoming' && (
                      <button
                        type="button"
                        className="message-media-omitted"
                        onClick={() => void askToResend(msg)}
                        disabled={resendState[msg.waMessageId] === 'sending' || resendState[msg.waMessageId] === 'sent'}
                      >
                        {resendState[msg.waMessageId] === 'sending' ? <Loader2 size={14} className="animate-spin" />
                          : resendState[msg.waMessageId] === 'sent' ? t('chats.media.resendAsked', { defaultValue: 'Asked the customer to resend ✓' })
                          : resendState[msg.waMessageId] === 'error' ? t('chats.media.resendFailed', { defaultValue: 'Could not send — tap to retry' })
                          : t('chats.media.askResend', { defaultValue: 'Ask customer to resend' })}
                      </button>
                    )}
                  </div>
                )}
                </>
              );
            }
            const shown = mediaInfo ?? { mimetype: '' };
            const mediaSrc = loadedSrc ?? getMediaSrc(shown as Parameters<typeof getMediaSrc>[0]);
            if (!mediaSrc) return null;

            switch (msg.type) {
              case 'image':
              case 'sticker':
                return (
                  <div className="message-media-image">
                    <img
                      src={mediaSrc}
                      alt={mediaInfo?.filename || t('chats.media.image')}
                      className="chat-image-media"
                      onLoad={onMediaLoad}
                      onClick={() => onOpenImage(msg.id)}
                    />
                  </div>
                );
              case 'video':
                return (
                  <div className="message-media-video">
                    <video src={mediaSrc} controls className="chat-video-media" onLoadedData={onMediaLoad} />
                  </div>
                );
              case 'audio':
              case 'voice':
                return (
                  <div className="message-media-audio">
                    <audio src={mediaSrc} controls autoPlay={!!loadedSrc} className="chat-audio-media" />
                  </div>
                );
              case 'document':
              default: {
                const ext = (mediaInfo?.filename || '').split('.').pop()?.toLowerCase() ?? '';
                const fileIcon = ext === 'pdf' ? '📄' : ['doc', 'docx'].includes(ext) ? '📝' : ['xls', 'xlsx'].includes(ext) ? '📊' : ['zip', 'rar', '7z'].includes(ext) ? '🗜️' : ext === 'txt' ? '📃' : '📎';
                const sizeBytes = (mediaInfo as unknown as Record<string, number> | undefined)?.filesize;
                const sizeLabel = sizeBytes ? (sizeBytes >= 1048576 ? `${(sizeBytes / 1048576).toFixed(1)} MB` : `${(sizeBytes / 1024).toFixed(0)} KB`) : '';
                return (
                  <div className="message-media-document">
                    <a href={mediaSrc} download={mediaInfo?.filename || 'document'} className="chat-document-media" style={{ display: 'flex', alignItems: 'center', gap: 10, padding: '8px 12px', background: 'rgba(0,0,0,0.04)', borderRadius: 8, textDecoration: 'none', color: 'inherit' }}>
                      <span style={{ fontSize: 28 }}>{fileIcon}</span>
                      <div>
                        <div style={{ fontSize: 13, fontWeight: 500, lineHeight: 1.3 }}>{mediaInfo?.filename || t('chats.downloadDocument')}</div>
                        {sizeLabel && <div style={{ fontSize: 11, color: '#6b7280', marginTop: 2 }}>{sizeLabel}</div>}
                      </div>
                    </a>
                  </div>
                );
              }
            }
          };

          const reactions = msg.metadata?.reactions || {};
          const hasReactions = Object.keys(reactions).length > 0;
          const isRevoked = msg.type === 'revoked';
          // A message that was never accepted by the gateway only exists in this browser (temporary `temp_…` id, status
          // pending/failed). Reacting to, replying to or deleting it fails with "Message … not found" because the gateway has
          // no such message, so none of those actions are offered until it has really been sent.
          const isUnsent = msg.status === 'pending' || msg.status === 'failed' || (String(msg.id).startsWith('temp_') && !msg.waMessageId);
          const isMasked = msg.type === 'masked';

          return (
            <div
              key={msg.id}
              className={`message-bubble-wrapper ${isMe ? 'outgoing' : 'incoming'}`}
              data-wa-message-id={msg.waMessageId}
            >
              <div className="message-bubble-container">
                <div
                  className={`message-bubble ${isMe ? 'outgoing' : 'incoming'} ${msg.status} ${
                    isMediaMessage ? 'media-type' : ''
                  } ${isRevoked ? 'revoked-type' : ''}`}
                >
                  {/* Group sender label (WhatsApp-style: coloured name atop the bubble) */}
                  {/* Group sender label (WhatsApp-style: coloured name atop the bubble).
                      Colour keys on the stable sender id, so same-named participants
                      still get distinct colours; the label shows the human name. */}
                  {showSender && (
                    <div className="message-sender" style={{ color: senderColor(senderKey(msg)!) }}>
                      {msg.chatName}
                    </div>
                  )}

                  {/* Quoted message display */}
                  {msg.metadata?.quotedMessage && (
                    <div className="message-quote-box">
                      <MessageBody text={msg.metadata.quotedMessage.body} className="quote-body" />
                    </div>
                  )}

                  {renderMedia()}

                  {isRevoked ? (
                    <div className="message-text">{t('chats.messageDeleted')}</div>
                  ) : isMasked ? (
                    <div className="message-text message-masked">{t('chats.messageMasked')}</div>
                  ) : (
                    msg.body &&
                    (!mediaInfo || msg.body !== mediaInfo.filename) &&
                    msg.type !== 'location' &&
                    msg.type !== 'call' && <MessageBody text={msg.body} className="message-text" />
                  )}

                  <div className="message-meta">
                    <span className="message-time">{formattedTime}</span>
                    {/* delivered and read render the SAME glyph and differ only in colour, which
                        carries the meaning nowhere a screen reader or a colour-blind reader can
                        reach it. The status is spelled out for both. */}
                    {isMe && (
                      <span
                        className={`message-status-icon ${msg.status}`}
                        role="img"
                        aria-label={t(`chats.messageStatus.${msg.status}`)}
                        title={t(`chats.messageStatus.${msg.status}`)}
                      >
                        {msg.status === 'pending' && '🕒'}
                        {msg.status === 'sent' && '✓'}
                        {msg.status === 'delivered' && '✓✓'}
                        {msg.status === 'read' && '✓✓'}
                        {msg.status === 'failed' && '⚠️'}
                      </span>
                    )}
                  </div>

                  {/* Reactions display */}
                  {hasReactions && (
                    <div className="message-reactions-badge">
                      {Object.values(reactions)
                        .slice(0, 3)
                        .map((emoji, idx) => (
                          <span key={idx} className="reaction-emoji-span">
                            {emoji}
                          </span>
                        ))}
                      {Object.keys(reactions).length > 1 && (
                        <span className="reactions-count-span">{Object.keys(reactions).length}</span>
                      )}
                    </div>
                  )}
                </div>

                {/* Message actions menu (hover) */}
                {!isRevoked && !isUnsent && (
                  <div className="message-actions-menu">
                    <button
                      type="button"
                      className="action-btn"
                      onClick={() => onReply(msg)}
                      title={t('chats.actions.reply')}
                    >
                      <CornerUpLeft size={14} />
                    </button>

                    <div className="reaction-trigger-wrapper">
                      <button type="button" className="action-btn reaction-btn" title={t('chats.actions.react')}>
                        <Smile size={14} />
                      </button>
                      <div className="reaction-quick-popover">
                        {['👍', '❤️', '😂', '😮', '😢', '🙏'].map(emoji => (
                          <button key={emoji} type="button" onClick={() => onReact(msg, emoji)}>
                            {emoji}
                          </button>
                        ))}
                      </div>
                    </div>

                    {isMe && msg.status !== 'pending' && (
                      <button
                        type="button"
                        className="action-btn delete-btn"
                        onClick={() => onDelete(msg)}
                        title={t('chats.actions.delete')}
                      >
                        <Trash2 size={14} />
                      </button>
                    )}
                  </div>
                )}
              </div>
            </div>
          );
        })
      )}
    </div>
  );
}

export default ChatThread;
