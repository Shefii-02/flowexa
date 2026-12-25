// The "Test flow" chat simulator: walks a Baileys flow in the browser. Pure — nothing is sent, nothing is saved, no leads.
// Mirrors the server engine: a step's message goes out when reached; buttons / list wait for a choice, an ask step waits for typed text,
// a delay step waits (the tester can skip it), message / media steps carry straight on to their next step.

export interface TestNode {
  id: number; parent_id: number | null; type: 'text' | 'button' | 'list' | 'media' | 'delay' | 'capture'
  title: string | null; message: string | null; reply_id: string | null
  media_type: string | null; media_url: string | null; delay_seconds: number | null; capture_key: string | null; sort_order: number
}
export interface TestOption { id: string; title: string }
export interface TestMessage { from: 'bot' | 'user' | 'note'; text: string; options?: TestOption[] }
export interface TestState {
  messages: TestMessage[]
  awaiting: 'choice' | 'text' | 'delay' | null
  nodeId: number | null
  vars: Record<string, string>
  done: boolean
}
export interface TestInput { replyId?: string; text?: string; skip?: boolean }

const FALLBACK = 'Please choose an option:'
const byOrder = (a: TestNode, b: TestNode) => a.sort_order - b.sort_order || a.id - b.id
const childrenOf = (nodes: TestNode[], id: number | null) => nodes.filter(n => n.parent_id === id).sort(byOrder)
const fill = (text: string, vars: Record<string, string>) => text.replace(/\{(\w+)\}/g, (m, k) => vars[k] ?? m)
const optionsOf = (kids: TestNode[]): TestOption[] => kids.map(k => ({ id: String(k.reply_id), title: k.title ?? '' }))

/** Reaches `node`: sends its message(s) and stops at the first step that waits for the customer. */
function run(state: TestState, nodes: TestNode[], first: TestNode): TestState {
  const s: TestState = { ...state, messages: [...state.messages], vars: { ...state.vars }, awaiting: null }
  let node: TestNode | undefined = first
  for (let guard = 0; node && guard < 50; guard++) {
    const kids = childrenOf(nodes, node.id)
    const body = fill((node.message ?? '').trim(), s.vars)
    s.nodeId = node.id
    switch (node.type) {
      case 'button': case 'list':
        if (!kids.length) { s.done = true; return s }
        s.messages.push({ from: 'bot', text: body || FALLBACK, options: optionsOf(kids) })
        s.awaiting = 'choice'; return s
      case 'capture':
        if (body) s.messages.push({ from: 'bot', text: body })
        s.awaiting = 'text'; return s
      case 'delay':
        s.messages.push({ from: 'note', text: `⏱ The customer would wait ${node.delay_seconds ?? 0} seconds here` })
        s.awaiting = 'delay'; return s
      case 'media':
        s.messages.push({ from: 'bot', text: `🖼️ ${node.media_type ?? 'media'}: ${node.media_url ?? ''}${body ? `\n${body}` : ''}` })
        break
      default:
        if (body) s.messages.push({ from: 'bot', text: body })   // a message-less step just carries on
    }
    node = kids[0]
  }
  s.done = true
  return s
}

export function startTest(nodes: TestNode[]): TestState {
  const empty: TestState = { messages: [], awaiting: null, nodeId: null, vars: {}, done: false }
  const root = childrenOf(nodes, null)[0]
  if (!root) return { ...empty, messages: [{ from: 'note', text: 'This flow has no steps yet. Add a first step to test it.' }], done: true }
  return run(empty, nodes, root)
}

export function stepTest(state: TestState, nodes: TestNode[], input: TestInput): TestState {
  if (state.done || state.nodeId == null) return state
  const node = nodes.find(n => n.id === state.nodeId)
  if (!node) return { ...state, done: true }

  if (state.awaiting === 'delay') {
    if (!input.skip) return state
    const next = childrenOf(nodes, node.id)[0]
    return next ? run({ ...state, awaiting: null }, nodes, next) : { ...state, awaiting: null, done: true }
  }

  if (state.awaiting === 'text') {
    const text = (input.text ?? '').trim()
    if (!text) return state
    const vars = { ...state.vars, ...(node.capture_key ? { [node.capture_key]: text } : {}) }
    const asked: TestState = { ...state, vars, awaiting: null, messages: [...state.messages, { from: 'user', text }] }
    const next = childrenOf(nodes, node.id)[0]
    return next ? run(asked, nodes, next) : { ...asked, done: true }
  }

  if (state.awaiting === 'choice') {
    const kids = childrenOf(nodes, node.id)
    const typed = (input.text ?? '').trim().toLowerCase()
    const chosen = input.replyId != null ? kids.find(k => k.reply_id === input.replyId)
      : /^\d+$/.test(typed) ? kids[Number(typed) - 1]                                  // "2" → the second option, as on the real number
      : kids.find(k => (k.title ?? '').trim().toLowerCase() === typed)
    if (chosen) return run({ ...state, awaiting: null, messages: [...state.messages, { from: 'user', text: chosen.title ?? '' }] }, nodes, chosen)
    if (!typed) return state
    // not one of the options: show them again
    return { ...state, messages: [...state.messages, { from: 'user', text: input.text ?? '' }, { from: 'bot', text: FALLBACK, options: optionsOf(kids) }] }
  }
  return state
}
