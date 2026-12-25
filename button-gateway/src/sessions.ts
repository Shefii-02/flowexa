import fs from 'fs'
import path from 'path'

export type State = 'qr' | 'connecting' | 'open' | 'logged_out' | 'none'
export interface Sock {
  ev: { on(event: string, cb: (...a: any[]) => void): void }
  sendMessage(jid: string, content: any): Promise<{ key?: { id?: string | null } } | undefined>
  end?(e?: Error): void
}
export type MakeSocket = (id: string, authDir: string) => Promise<Sock>
export type GatewayEvent =
  | { type: 'status'; session: string; state: State }
  | { type: 'message'; session: string; message: any }

type Entry = { sock?: Sock; state: State; qr?: string; attempt: number; removed?: boolean }

export class SessionManager {
  private sessions = new Map<string, Entry>()
  private listeners: Array<(e: GatewayEvent) => void> = []
  constructor(private opts: { dataDir: string; makeSocket: MakeSocket; reconnectDelayMs?: (attempt: number) => number }) {}

  private authDir(id: string) { return path.join(this.opts.dataDir, 'sessions', id) }
  onEvent(cb: (e: GatewayEvent) => void) { this.listeners.push(cb) }
  private emit(e: GatewayEvent) { this.listeners.forEach(l => { try { l(e) } catch { /* a listener must not break the socket */ } }) }

  async startAll() {
    const root = path.join(this.opts.dataDir, 'sessions')
    if (!fs.existsSync(root)) return
    for (const id of fs.readdirSync(root)) await this.start(id)
  }

  async start(id: string): Promise<void> {
    if (!/^[A-Za-z0-9_-]{1,64}$/.test(id)) throw new Error('invalid session id')
    const entry: Entry = this.sessions.get(id) ?? { state: 'none', attempt: 0 }
    this.sessions.set(id, entry)
    entry.removed = false
    this.set(id, entry, 'connecting')
    const sock = await this.opts.makeSocket(id, this.authDir(id))
    entry.sock = sock
    sock.ev.on('connection.update', (u: any) => {
      if (u.qr) { entry.qr = u.qr; this.set(id, entry, 'qr') }
      if (u.connection === 'open') { entry.qr = undefined; entry.attempt = 0; this.set(id, entry, 'open') }
      if (u.connection === 'close') {
        const code = u.lastDisconnect?.error?.output?.statusCode
        entry.sock = undefined
        if (code === 401) {
          fs.rmSync(this.authDir(id), { recursive: true, force: true })
          this.sessions.delete(id)
          this.emit({ type: 'status', session: id, state: 'logged_out' })
          return
        }
        if (entry.removed) return
        this.set(id, entry, 'connecting')
        const delay = (this.opts.reconnectDelayMs ?? (a => Math.min(30000, 2000 * a)))(++entry.attempt)
        setTimeout(() => { if (!entry.removed) void this.start(id).catch(() => {}) }, delay)
      }
    })
    sock.ev.on('messages.upsert', (m: any) => {
      for (const message of m?.messages ?? []) this.emit({ type: 'message', session: id, message })
    })
  }

  private set(id: string, e: Entry, state: State) { if (e.state !== state) { e.state = state; this.emit({ type: 'status', session: id, state }) } }

  status(id: string): { state: State; qr?: string } {
    const e = this.sessions.get(id)
    return e ? { state: e.state, qr: e.qr } : { state: 'none' }
  }
  socket(id: string) { const e = this.sessions.get(id); return e?.state === 'open' ? e.sock : undefined }
  list() { return [...this.sessions.entries()].map(([id, e]) => ({ id, state: e.state })) }

  stop(id: string) { const e = this.sessions.get(id); if (e) { e.removed = true; e.sock?.end?.(); this.sessions.delete(id) } }
  remove(id: string) { this.stop(id); fs.rmSync(this.authDir(id), { recursive: true, force: true }) }
}
