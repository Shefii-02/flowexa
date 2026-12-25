import makeWASocket, { DisconnectReason, useMultiFileAuthState } from '@whiskeysockets/baileys'
import pino from 'pino'
import { MakeSocket } from './sessions'

export const makeBaileysSocket: MakeSocket = async (_id, authDir) => {
  const { state, saveCreds } = await useMultiFileAuthState(authDir)
  const sock: any = makeWASocket({ auth: state, logger: pino({ level: 'warn' }), printQRInTerminal: false, browser: ['Teamzo Buttons', 'Chrome', '1.0'] })
  sock.ev.on('creds.update', saveCreds)
  void DisconnectReason
  return sock
}
