import { extractReply } from '../inbound'
import { remember } from '../pending'

const key = (o: any = {}) => ({ remoteJid: '9198@s.whatsapp.net', id: 'M1', fromMe: false, ...o })
test('native buttons / list / template', () => {
  expect(extractReply('s', { key: key(), message: { buttonsResponseMessage: { selectedButtonId: 'b', selectedDisplayText: 'B' } } })).toMatchObject({ buttonId: 'b', via: 'native' })
  expect(extractReply('s', { key: key(), message: { listResponseMessage: { title: 'L', singleSelectReply: { selectedRowId: 'r' } } } })).toMatchObject({ buttonId: 'r', title: 'L' })
  expect(extractReply('s', { key: key(), message: { templateButtonReplyMessage: { selectedId: 't', selectedDisplayText: 'T' } } })).toMatchObject({ buttonId: 't' })
})
test('typed number maps via pending; unrelated text and own messages ignored', () => {
  remember('s', '9198@s.whatsapp.net', [{ id: 'a', title: 'Today' }, { id: 'b', title: 'Tomorrow' }])
  expect(extractReply('s', { key: key(), message: { conversation: '2' } })).toMatchObject({ buttonId: 'b', via: 'text' })
  expect(extractReply('s', { key: key(), message: { conversation: 'hello' } })).toBeNull()
  expect(extractReply('s', { key: key({ fromMe: true }), message: { conversation: '1' } })).toBeNull()
  expect(extractReply('other', { key: key(), message: { conversation: '1' } })).toBeNull()
})
