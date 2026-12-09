// The category picked in the "Mark as lost" dialog travels with the next stage update (see leadApi.update) — one place, so every page that
// closes a lead as lost records it the same way without each call site having to pass it along.
export const LOST_REASONS: [string, string][] = [
  ['price', 'Price too high'], ['competitor', 'Chose a competitor'], ['budget', 'No budget'], ['timing', 'Bad timing / not now'], ['not_interested', 'Not interested'],
  ['no_response', 'Could not reach / no response'], ['wrong_number', 'Wrong / invalid number'], ['duplicate', 'Duplicate lead'], ['other', 'Other'],
]
let pending: string | null = null
export const setLostCategory = (c: string | null) => { pending = c }
export const takeLostCategory = (): string | null => { const c = pending; pending = null; return c }
