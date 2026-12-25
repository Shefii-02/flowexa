import { matchReply } from './mapper'
import { recall } from './pending'

export type Reply = { chatId: string; messageId: string; buttonId: string; title: string; via: 'native' | 'text' }

/** A WhatsApp message → the button/list choice it represents, or null (own messages, unrelated chat). */
export function extractReply(session: string, msg: any): Reply | null {
  if (!msg || msg.key?.fromMe) return null
  const chatId: string = msg.key?.remoteJid ?? ''
  const messageId: string = msg.key?.id ?? ''
  const m = msg.message ?? {}
  const native =
    m.buttonsResponseMessage ? { id: m.buttonsResponseMessage.selectedButtonId, title: m.buttonsResponseMessage.selectedDisplayText }
    : m.listResponseMessage ? { id: m.listResponseMessage.singleSelectReply?.selectedRowId, title: m.listResponseMessage.title }
    : m.templateButtonReplyMessage ? { id: m.templateButtonReplyMessage.selectedId, title: m.templateButtonReplyMessage.selectedDisplayText }
    : null
  if (native?.id) return { chatId, messageId, buttonId: String(native.id), title: String(native.title ?? ''), via: 'native' }
  const text: string = m.conversation ?? m.extendedTextMessage?.text ?? ''
  const hit = text ? matchReply(text, recall(session, chatId)) : null
  return hit ? { chatId, messageId, buttonId: hit.id, title: hit.title, via: 'text' } : null
}
