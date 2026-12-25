import { Option } from './mapper'

// The options last offered to a chat, so a typed "2" / "Tomorrow" can be turned back into a button id.
const pending = new Map<string, Option[]>()
const key = (session: string, chat: string) => `${session}|${chat.split('@')[0]}`

export function remember(session: string, chat: string, options: Option[]) {
  pending.delete(key(session, chat))
  pending.set(key(session, chat), options)
  if (pending.size > 5000) pending.delete(pending.keys().next().value as string)
}
export function recall(session: string, chat: string): Option[] { return pending.get(key(session, chat)) ?? [] }
