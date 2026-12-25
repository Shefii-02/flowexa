import { matchReply, parseCloudInteractive, toNumberedText, TooManyButtons } from '../mapper'

const btn = (n: number) => ({ type: 'interactive', interactive: { type: 'button', body: { text: 'When?' }, action: { buttons: ['Today', 'Tomorrow', 'Cancel', 'Extra'].slice(0, n).map((t, i) => ({ type: 'reply', reply: { id: `id${i}`, title: t } })) } } })
const list = { type: 'interactive', interactive: { type: 'list', body: { text: 'Pick' }, action: { button: 'View', sections: [{ rows: [{ id: 'a', title: 'A', description: 'first' }, { id: 'b', title: 'B' }] }] } } }

test('parses reply buttons', () => { const p = parseCloudInteractive(btn(3)); expect(p.kind).toBe('buttons'); expect(p.options.map(o => o.id)).toEqual(['id0', 'id1', 'id2']) })
test('parses list', () => { const p = parseCloudInteractive(list); expect(p.kind).toBe('list'); expect(p.listButton).toBe('View'); expect(p.options[0].description).toBe('first') })
test('>3 buttons rejected, not truncated', () => { expect(() => parseCloudInteractive(btn(4))).toThrow(TooManyButtons) })
test('numbered text', () => { expect(toNumberedText(parseCloudInteractive(btn(2)))).toContain('\n1. Today\n2. Tomorrow') })
test('matchReply: number, case, whitespace, emoji', () => {
  const o = parseCloudInteractive(btn(3)).options
  expect(matchReply('2 ', o)?.id).toBe('id1')
  expect(matchReply('TODAY', o)?.id).toBe('id0')
  expect(matchReply('Cancel 👍', o)?.id).toBe('id2')
  expect(matchReply('Cancel!', o)?.id).toBe('id2')
  expect(matchReply('hello', o)).toBeNull()
  expect(matchReply('9', o)).toBeNull()
})
