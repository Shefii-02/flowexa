// Run: node src/pages/baileys-buttons/testFlow.check.ts   (Node 22.6+ strips the types; there is no frontend test framework)
import assert from 'node:assert/strict'
import { startTest, stepTest, type TestNode } from './testFlow.ts'

let id = 0
const n = (o: Partial<TestNode> & { type: TestNode['type'] }): TestNode =>
  ({ id: ++id, parent_id: null, title: null, message: null, reply_id: null, media_type: null, media_url: null, delay_seconds: null, capture_key: null, sort_order: 0, ...o })
const bot = (s: ReturnType<typeof startTest>) => s.messages.filter(m => m.from === 'bot').map(m => m.text)

// buttons → option → text → end
const menu = n({ type: 'button', message: 'When?' })
const today = n({ type: 'text', parent_id: menu.id, title: 'Today', reply_id: 'today', message: "Today's offer" })
const tomorrow = n({ type: 'text', parent_id: menu.id, title: 'Tomorrow', reply_id: 'tomorrow', message: 'Closed', sort_order: 1 })
const nodes = [tomorrow, today, menu]

let s = startTest(nodes)
assert.deepEqual(bot(s), ['When?'])
assert.equal(s.awaiting, 'choice')
assert.deepEqual(s.messages.at(-1)!.options!.map(o => o.title), ['Today', 'Tomorrow'])   // ordered by sort_order

s = stepTest(s, nodes, { replyId: 'today' })
assert.deepEqual(bot(s), ['When?', "Today's offer"])
assert.equal(s.messages.filter(m => m.from === 'user').at(-1)!.text, 'Today')
assert.equal(s.done, true)
assert.equal(stepTest(s, nodes, { replyId: 'tomorrow' }), s)   // finished: nothing happens

// typed text that is not an option re-offers the options; a typed number or title picks one (like the real gateway)
s = startTest(nodes)
s = stepTest(s, nodes, { text: 'what??' })
assert.equal(s.awaiting, 'choice'); assert.equal(bot(s).length, 2)
s = stepTest(s, nodes, { text: '2' })
assert.deepEqual(bot(s).at(-1), 'Closed')
s = stepTest(stepTest(startTest(nodes), nodes, { text: 'today' }), nodes, {})
assert.deepEqual(bot(s).at(-1), "Today's offer")

// ask step stores the answer and later messages can use {name}
const ask = n({ type: 'capture', message: 'Your name?', capture_key: 'name' })
const hi = n({ type: 'text', parent_id: ask.id, message: 'Thanks {name}! ({missing})' })
s = startTest([ask, hi])
assert.equal(s.awaiting, 'text')
s = stepTest(s, [ask, hi], { text: 'Asha' })
assert.deepEqual(bot(s), ['Your name?', 'Thanks Asha! ({missing})']); assert.equal(s.vars.name, 'Asha'); assert.equal(s.done, true)

// delay waits until skipped, then carries on
const wait = n({ type: 'delay', delay_seconds: 60 })
const after = n({ type: 'text', parent_id: wait.id, message: 'Still there?' })
s = startTest([wait, after])
assert.equal(s.awaiting, 'delay'); assert.match(s.messages.at(-1)!.text, /60/)
assert.equal(stepTest(s, [wait, after], { text: 'hello' }).awaiting, 'delay')   // chatter is ignored while waiting
s = stepTest(s, [wait, after], { skip: true })
assert.deepEqual(bot(s).at(-1), 'Still there?'); assert.equal(s.done, true)

// text → media → text chain runs straight through; a button node with no options ends; an empty flow says so
const t1 = n({ type: 'text', message: 'One' }); const m = n({ type: 'media', parent_id: t1.id, media_type: 'image', media_url: 'https://x/a.png', message: 'Look' }); const t2 = n({ type: 'text', parent_id: m.id, message: 'Two' })
s = startTest([t1, m, t2])
assert.deepEqual(bot(s), ['One', '🖼️ image: https://x/a.png\nLook', 'Two']); assert.equal(s.done, true)
assert.equal(startTest([n({ type: 'button', message: 'No options' })]).done, true)
assert.match(startTest([]).messages[0].text, /no steps/i)

// an option with no message just carries on to its own next step
const q = n({ type: 'button', message: 'Pick' }); const opt = n({ type: 'text', parent_id: q.id, title: 'Sales', reply_id: 'sales' }); const nxt = n({ type: 'text', parent_id: opt.id, message: 'Call us' })
s = stepTest(startTest([q, opt, nxt]), [q, opt, nxt], { replyId: 'sales' })
assert.deepEqual(bot(s), ['Pick', 'Call us'])

console.log('testFlow: all checks passed')
