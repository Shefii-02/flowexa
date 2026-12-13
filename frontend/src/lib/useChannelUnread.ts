import { createBackgroundCounts } from './useBackgroundCounts'

export type ChannelUnread = { wa_cloud?: number | null; instagram?: number | null; messenger?: number | null; website?: number | null }

/** Sidebar unread badges per channel (WA Cloud, Instagram, Messenger, Website chat) — loaded in the background. */
export const useChannelUnread = createBackgroundCounts<ChannelUnread>('/inbox/counts')
