// Only ONE top-level accordion is open at a time; the shell owns that state and every menu reads it from here.
import { createContext, useContext } from 'react'

export type AccordionId = 'wa-chat' | 'wa-cloud' | 'wa-agent' | 'meta-ads' | 'instagram' | 'messenger' | 'integrations' | null
export const AccordionCtx = createContext<{ openAccordion: AccordionId; toggle: (id: AccordionId) => void }>({ openAccordion: null, toggle: () => {} })
export const useAccordion = () => useContext(AccordionCtx)
