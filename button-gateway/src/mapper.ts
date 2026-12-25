// Cloud-style interactive payloads (what FlowMessageBuilder produces) <-> things this gateway can send and match.
export type Option = { id: string; title: string; description?: string }
export type Parsed = { kind: 'buttons' | 'list' | 'text'; body: string; footer?: string; listButton?: string; options: Option[] }

export class TooManyButtons extends Error {}
export class BadPayload extends Error {}

export function parseCloudInteractive(payload: any): Parsed {
  if (payload?.type === 'text') return { kind: 'text', body: String(payload.text?.body ?? ''), options: [] }
  const i = payload?.interactive
  if (payload?.type !== 'interactive' || !i) throw new BadPayload('not an interactive or text payload')
  const body = String(i.body?.text ?? '')
  const footer = i.footer?.text ? String(i.footer.text) : undefined
  if (i.type === 'button') {
    const options: Option[] = (i.action?.buttons ?? []).map((b: any) => ({ id: String(b.reply.id), title: String(b.reply.title) }))
    if (options.length > 3) throw new TooManyButtons(`${options.length} reply buttons (max 3)`)
    if (!options.length) throw new BadPayload('no buttons')
    return { kind: 'buttons', body, footer, options }
  }
  if (i.type === 'list') {
    const options: Option[] = (i.action?.sections ?? []).flatMap((s: any) => (s.rows ?? []).map((r: any) => ({ id: String(r.id), title: String(r.title), description: r.description ? String(r.description) : undefined })))
    if (options.length > 10) throw new BadPayload(`${options.length} list rows (max 10)`)
    if (!options.length) throw new BadPayload('no list rows')
    return { kind: 'list', body, footer, listButton: String(i.action?.button ?? 'Options'), options }
  }
  throw new BadPayload(`unsupported interactive type ${i.type}`)
}

export function toNumberedText(p: Parsed): string {
  if (!p.options.length) return p.body
  const lines = p.options.map((o, n) => `${n + 1}. ${o.title}${o.description ? ` — ${o.description}` : ''}`)
  return `${p.body}\n\n${lines.join('\n')}${p.footer ? `\n\n${p.footer}` : ''}\n\nReply with the number.`
}

const norm = (s: string) => s.normalize('NFKC').toLowerCase().replace(/[^\p{L}\p{N}\s]/gu, '').replace(/\s+/g, ' ').trim()

export function matchReply(text: string, options: Option[]): Option | null {
  const t = norm(text)
  if (!t) return null
  if (/^\d+$/.test(t)) return options[Number(t) - 1] ?? null
  return options.find(o => norm(o.title) === t) ?? null
}
