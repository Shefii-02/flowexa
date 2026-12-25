import { Parsed, toNumberedText } from './mapper'
import { Sock } from './sessions'

export const toJid = (to: string) => (to.includes('@') ? to : `${to.replace(/\D/g, '')}@s.whatsapp.net`)

/**
 * mode 'native' = we asked WhatsApp for real buttons/list. The protocol accepts these even when the recipient's app does not draw them
 * (unofficial client → non-Business account), so it is "attempted natively", not "rendered". 'text' = numbered fallback was sent.
 */
export async function sendInteractive(sock: Sock, to: string, p: Parsed, opts: { allowFallback: boolean }): Promise<{ messageId: string; mode: 'native' | 'text' }> {
  const jid = toJid(to)
  if (p.kind !== 'text') {
    try {
      const content = p.kind === 'buttons'
        ? { text: p.body, footer: p.footer, headerType: 1, buttons: p.options.map(o => ({ buttonId: o.id, buttonText: { displayText: o.title }, type: 1 })) }
        : { text: p.body, footer: p.footer, buttonText: p.listButton, sections: [{ title: ' ', rows: p.options.map(o => ({ rowId: o.id, title: o.title, description: o.description })) }] }
      const r = await sock.sendMessage(jid, content)
      return { messageId: r?.key?.id ?? '', mode: 'native' }
    } catch (e) {
      if (!opts.allowFallback) throw e
    }
  }
  const r = await sock.sendMessage(jid, { text: p.kind === 'text' ? p.body : toNumberedText(p) })
  return { messageId: r?.key?.id ?? '', mode: 'text' }
}
