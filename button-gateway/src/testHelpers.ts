import { EventEmitter } from 'events'
import { Sock } from './sessions'

export function fakeSock(send?: (jid: string, c: any) => any) {
  const ee = new EventEmitter()
  const sent: Array<{ jid: string; content: any }> = []
  const sock: Sock = {
    ev: { on: (e, cb) => { ee.on(e, cb) } },
    sendMessage: async (jid, content) => { sent.push({ jid, content }); if (send) await send(jid, content); return { key: { id: 'MSG' + sent.length } } },
  }
  return { sock, ee, sent }
}
