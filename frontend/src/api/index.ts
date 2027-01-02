// src/api/index.ts
import api from './client'
import { takeLostCategory } from '@/lib/lostReason'

// ── Auth ──────────────────────────────────────────────────────────────────────
export const authApi = {
  login: (email: string, password: string, captcha_id: string, captcha: string) =>
    api.post('/auth/login', { email, password, captcha_id, captcha }),
  captcha: () => api.get<{ enabled: boolean; captcha_id: string; image: string; expires_in: number }>('/auth/captcha'),
  forgotPassword: (d: { email: string }) => api.post('/auth/forgot-password', d),
  register: (d: Record<string, string>) => api.post('/auth/register', d),
  me: () => api.get('/auth/me'),
  refresh: () => api.post('/auth/refresh'),
  logout: (fcmToken?: string | null) => api.post('/auth/logout', fcmToken ? { fcm_token: fcmToken } : {}),
  removeWebSession: (limit_token: string, device_id: number) => api.post('/auth/web-sessions/remove', { limit_token, device_id }),
  updateProfile: (d: { name: string; phone: string; language: string; department: string }) =>
    api.put('/auth/profile', d),
  changePassword: (d: { current_password: string; password: string; password_confirmation: string }) =>
    api.post('/auth/change-password', d),
  resetPassword: (d: { token: string; email: string; password: string; password_confirmation: string }) =>
    api.post('/auth/reset-password', d),
}

// ── Company ───────────────────────────────────────────────────────────────────
export const companyApi = {
  show: () => api.get('/company'),
  update: (d: Record<string, unknown>) => api.put('/company', d),
  updateWa: (d: Record<string, string>) => api.post('/company/wa-credentials', d),
  regenerateToken: () => api.post('/company/regenerate-token'),
}

// ── Staff ─────────────────────────────────────────────────────────────────────
export const staffApi = {
  list: (p?: Record<string, unknown>) => api.get('/staff', { params: p }),
  show: (id: number) => api.get(`/staff/${id}`),
  roles: () => api.get('/roles'),
  performance: () => api.get('/staff/performance'),
  departments: () => api.get('/staff/departments'),
  create: (d: Record<string, unknown>) => api.post('/staff', d),
  update: (id: number, d: Record<string, unknown>) => api.put(`/staff/${id}`, d),
  toggle: (id: number) => api.patch(`/staff/${id}/toggle-active`),
  avatar: (id: number, file: File) => { const fd = new FormData(); fd.append('avatar', file); return api.post(`/staff/${id}/avatar`, fd, { headers: { 'Content-Type': 'multipart/form-data' } }) },
  resetPwd: (id: number, d: Record<string, string>) => api.patch(`/staff/${id}/reset-password`, d),
  delete: (id: number, plan?: Record<string, unknown>) => api.delete(`/staff/${id}`, plan ? { data: plan } : undefined),
}

// ── Staff Account Access (WA sessions / WA Cloud numbers / Instagram accounts) ─
export const staffAccountAccessApi = {
  options: () => api.get('/staff/account-access/options'),
  show: (userId: number) => api.get(`/staff/${userId}/account-access`),
  update: (userId: number, d: { account_type: string; account_ids: number[] }) =>
    api.put(`/staff/${userId}/account-access`, d),
}

export const staffAccessApi = {
  sections: () => api.get('/staff/access/sections'),
  show: (userId: number) => api.get(`/staff/${userId}/access`),
  update: (userId: number, d: { portal_access?: boolean; ai_access?: boolean; mobile_access?: boolean; main?: string | null; subs?: string[]; follow_role?: boolean; extra_permissions?: string[]; mobile_screens?: unknown; web_screens?: unknown }) =>
    api.put(`/staff/${userId}/access`, d),
}

// ── Contacts ──────────────────────────────────────────────────────────────────
export const contactApi = {
  list: (p?: Record<string, unknown>) => api.get('/contacts', { params: p }),
  show: (id: number) => api.get(`/contacts/${id}`),
  create: (d: Record<string, unknown>) => api.post('/contacts', d),
  update: (id: number, d: Record<string, unknown>) => api.put(`/contacts/${id}`, d),
  /** The leads this contact has referred. */
  referrals: (id: number) => api.get(`/contacts/${id}/referrals`),
  /** The contact's WhatsApp labels, one block per WA Chat number it has a chat on. */
  waLabels: (id: number) => api.get(`/contacts/${id}/wa-labels`),
  /** Make the chat on one number carry exactly these labels (new names are created first); the change goes to WhatsApp. */
  setWaLabels: (id: number, d: { session_id: number; label_ids: string[]; new_names?: string[] }) => api.post(`/contacts/${id}/wa-labels`, d),
  /** Two contacts side by side (e.g. an @lid contact and the existing one that owns the real number). */
  compare: (id: number, otherId: number) => api.get(`/contacts/${id}/compare/${otherId}`),
  /** Fold this contact into another: leads, chats, tasks, labels… move over and this one is removed. */
  merge: (id: number, intoContactId: number) => api.post(`/contacts/${id}/merge`, { into_contact_id: intoContactId }),
  blacklist: (phone: string, reason?: string) => api.post('/blacklist', { phone, reason }),
  leads: (id: number) => api.get(`/contacts/${id}/leads`),
  campaigns: (id: number) => api.get(`/contacts/${id}/campaigns`),
  messages: (id: number, p?: Record<string, unknown>) => api.get(`/contacts/${id}/messages`, { params: p }),
  delete: (id: number, confirmLinked = false) => api.delete(`/contacts/${id}`, confirmLinked ? { data: { confirm_linked: true } } : undefined),
  block: (id: number) => api.post(`/contacts/${id}/block`),
  unblock: (id: number) => api.post(`/contacts/${id}/unblock`),
  /** Delete the given contacts, or (allMatching) every contact the list filters match. */
  bulkDelete: (d: { ids?: number[]; all_matching?: boolean } & Record<string, unknown>) => api.post('/contacts/bulk-delete', d),
  optIn: (id: number) => api.patch(`/contacts/${id}/opt-in`),
  optOut: (id: number) => api.patch(`/contacts/${id}/opt-out`),
  syncLabels: (id: number, labelIds: number[]) => api.post(`/contacts/${id}/labels`, { label_ids: labelIds }),
  import: (file: File, labelIds: number[], skipDupes: boolean) => {
    const form = new FormData()
    form.append('file', file)
    labelIds.forEach((l) => form.append('label_ids[]', String(l)))
    form.append('skip_duplicates', skipDupes ? '1' : '0')
    return api.post('/contacts/import', form, { headers: { 'Content-Type': 'multipart/form-data' } })
  },
  export: (p?: Record<string, unknown>) =>
    api.get('/contacts/export', { params: p, responseType: 'blob' }),
}

// ── Labels ────────────────────────────────────────────────────────────────────
export const labelApi = {
  list: () => api.get('/labels'),
  show: (id: number) => api.get(`/labels/${id}`),
  create: (d: { name: string; color: string }) => api.post('/labels', d),
  update: (id: number, d: { name?: string; color?: string }) => api.put(`/labels/${id}`, d),
  /** deleteContacts: also delete every contact that has this label (otherwise they just lose it). */
  delete: (id: number, deleteContacts = false) => api.delete(`/labels/${id}`, { params: deleteContacts ? { delete_contacts: 1 } : undefined }),
  addContacts: (id: number, contactIds: number[]) => api.post(`/labels/${id}/contacts`, { contact_ids: contactIds }),
  removeContacts: (id: number, contactIds: number[]) => api.post(`/labels/${id}/contacts/remove`, { contact_ids: contactIds }),

}

// ── Flow ──────────────────────────────────────────────────────────────────────
export const flowApi = {
  tree: () => api.get('/flow'),
  flat: () => api.get('/flow/flat'),
  show: (id: number) => api.get(`/flow/${id}`),
  create: (d: Record<string, unknown>) => api.post('/flow', d),
  update: (id: number, d: Record<string, unknown>) => api.put(`/flow/${id}`, d),
  toggle: (id: number) => api.patch(`/flow/${id}/toggle`),
  delete: (id: number) => api.delete(`/flow/${id}`),
  reorder: (items: number[]) => api.post('/flow/reorder', { items }),
  duplicate: (id: number) => api.post(`/flow/duplicate/${id}`),
  analytics: () => api.get('/flow/analytics'),
}

// ── Wallet ────────────────────────────────────────────────────────────────────
export interface WalletBilling {
  wa_chat: { mode: 'wallet' | 'included'; credits_per_message: number; this_month: { source: string; messages: number; credits: number; unbilled: number }[]; credits_this_month: number; unbilled_this_month: number }
  wa_cloud: { mode: 'wallet' | 'own_account' }
}

export const walletApi = {
  index: () => api.get('/wallet'),
  transactions: (p?: Record<string, unknown>) => api.get('/wallet/transactions', { params: p }),
  packages: () => api.get('/wallet/packages'),
  billing: () => api.get<{ data: WalletBilling }>('/wallet/billing'),
  updateSettings: (d: Record<string, unknown>) => api.put('/wallet/settings', d),
  createOrder: (pkg: number, couponCode?: string | null) => api.post('/wallet/create-order', { package: pkg, coupon_code: couponCode || undefined }),
  quote: (pkg: number, couponCode: string) => api.post<CouponQuote>('/wallet/coupon/quote', { package: pkg, coupon_code: couponCode }),
  verifyPayment: (d: Record<string, string>) => api.post('/wallet/verify-payment', d),
}

// ── Campaigns ─────────────────────────────────────────────────────────────────
export const campaignApi = {
  list: (p?: Record<string, unknown>) => api.get('/campaigns', { params: p }),
  show: (id: number) => api.get(`/campaigns/${id}`),
  stats: (id: number) => api.get(`/campaigns/${id}/stats`),
  create: (d: FormData) => api.post('/campaigns', d, { headers: { 'Content-Type': 'multipart/form-data' } }),
  update: (id: number, d: FormData) => {
    d.append('_method', 'PUT')
    return api.post(`/campaigns/${id}`, d, { headers: { 'Content-Type': 'multipart/form-data' } })
  },
  delete: (id: number) => api.delete(`/campaigns/${id}`),
  launch: (id: number) => api.post(`/campaigns/${id}/launch`),
  pause: (id: number) => api.post(`/campaigns/${id}/pause`),
  resume: (id: number) => api.post(`/campaigns/${id}/resume`),
  /** Several failed numbers (or all, when items is left out), queued one by one. The optional overrides are the same
   *  inputs a single retry takes; left out, each number is sent with the campaign's own template / number / variables. */
  resendFailed: (id: number, items?: { id: number; phone?: string }[],
                 overrides?: { template_id?: number; wa_phone_number_id?: number; variables?: string[]; coupon_code?: string }) =>
    api.post(`/campaigns/${id}/resend-failed`, { ...(items ? { items } : {}), ...(overrides ?? {}) }),
  /** Everything still waiting to be sent in the background (queued retries + unsent campaign messages). */
  backgroundQueue: () => api.get('/campaigns/background-queue'),
  /** Turn the automatic retry of marketing-capped (131049) failures on / off for one campaign. */
  autoRetry: (id: number, enabled: boolean) => api.post(`/campaigns/${id}/auto-retry`, { enabled }),
  contacts: (id: number, p?: Record<string, unknown>) => api.get(`/campaigns/${id}/contacts`, { params: p }),
  testSend: (d: { template_id: number; wa_phone_number_id: number; phone: string; variables?: string[]; coupon_code?: string }) =>
    api.post('/campaigns/test-send', d),
  /** Send ONE failed contact of a campaign right now. Same inputs as testSend plus the campaign; template / number /
   *  variables may be left out (the campaign's own are used). Updates that contact, the campaign counts and the message log. */
  retry: (d: { campaign_id: number; campaign_contact_id?: number; phone: string; template_id?: number; wa_phone_number_id?: number; variables?: string[]; coupon_code?: string }) =>
    api.post('/campaigns/retry', d),
}

  

// ── Role ─────────────────────────────────────────────────────────────────────

export const roleApi = {
  list: () => api.get('/roles'),
  allPermissions: () => api.get('/roles/permissions'),
  create: (d: Record<string, unknown>) => api.post('/roles', d),
  update: (id: number, d: Record<string, unknown>) => api.put(`/roles/${id}`, d),
  delete: (id: number) => api.delete(`/roles/${id}`),
  resetPermissions: (id: number) => api.post(`/roles/${id}/reset-permissions`),
  syncCatalogue: () => api.post('/roles/sync-catalogue'),
  // Legacy aliases kept so existing callers don't break
  companyRoles: () => api.get('/roles'),
  createCompanyRole: (d: { label: string; permissions: string[] }) => api.post('/roles', d),
  updateCompanyRole: (id: number, d: { label: string; permissions: string[] }) => api.put(`/roles/${id}`, d),
  deleteCompanyRole: (id: number) => api.delete(`/roles/${id}`),
}

// ── Flow Builder ─────────────────────────────────────────────────────────────────────

// export const flowBuilderApi = {
//   list: () => api.get('/flow-builders'),
//   show: (id: number) => api.get(`/flow-builders/${id}`),
//   create: (d: Record<string, unknown>) => api.post('/flow-builders', d),
//   update: (id: number, d: Record<string, unknown>) => api.put(`/flow-builders/${id}`, d),
//   activate: (id: number) => api.post(`/flow-builders/${id}/activate`),
//   delete: (id: number) => api.delete(`/flow-builders/${id}`),
// }


// ── Flow Builder ─────────────────────────────────────────────────────────────
export const flowBuilderApi = {
  seedSamples: () => api.post('/flow-builders/seed-samples'),
  list: () => api.get('/flow-builders'),
  show: (id: number) => api.get(`/flow-builders/${id}`),
  create: (d: Record<string, unknown>) => api.post('/flow-builders', d),
  update: (id: number, d: Record<string, unknown>) => api.put(`/flow-builders/${id}`, d),
  activate: (id: number) => api.post(`/flow-builders/${id}/activate`),
  deactivate: (id: number) => api.post(`/flow-builders/${id}/deactivate`),
  duplicate: (id: number) => api.post(`/flow-builders/${id}/duplicate`),
  delete: (id: number) => api.delete(`/flow-builders/${id}`),

  // ── Import / Export ────────────────────────────────────────────────────
  // Export: returns a blob (JSON file download)
  export: (id: number) =>
    api.get(`/flow-builders/${id}/export`, { responseType: 'blob' }),

  // Import: multipart/form-data with file + optional activate flag
  import: (file: File, activate = false) => {
    const fd = new FormData()
    fd.append('file', file)
    if (activate) fd.append('activate', '1')
    return api.post('/flow-builders/import', fd, {
      headers: { 'Content-Type': 'multipart/form-data' },
    })
  },

}



// Per-flow bot messages & timings (resolved check, no-response follow-up, session timeout)
export const flowSettingsApi = {
  get: (builderId: number) => api.get(`/flow-builders/${builderId}/settings`),
  update: (builderId: number, d: Record<string, unknown>) => api.put(`/flow-builders/${builderId}/settings`, d),
}

export const flowNodeApi = {
  list: (builderId: number) => api.get(`/flow-builders/${builderId}/nodes`),
  create: (builderId: number, d: Record<string, unknown>) => api.post(`/flow-builders/${builderId}/nodes`, d),
  update: (builderId: number, id: number, d: Record<string, unknown>) =>
    api.put(`/flow-builders/${builderId}/nodes/${id}`, d),
  delete: (builderId: number, id: number) => api.delete(`/flow-builders/${builderId}/nodes/${id}`),
  activate: (builderId: number, id: number) => api.post(`/flow-builders/${builderId}/nodes/${id}/activate`),
  deactivate: (builderId: number, id: number) => api.post(`/flow-builders/${builderId}/nodes/${id}/deactivate`),
  move: (builderId: number, nodeId: number, payload: { parent_id: number | null; before_id?: number; after_id?: number }) =>
    api.post(`/flow-builders/${builderId}/nodes/${nodeId}/move`, payload),

  // Drag-and-drop canvas: remember where nodes sit
  savePositions: (builderId: number, positions: { id: number; x: number; y: number }[]) =>
    api.post(`/flow-builders/${builderId}/nodes/positions`, { positions }),

  reorder: (builderId: number, order: { id: number; sort_order: number }[]) =>
    api.post(`/flow-builders/${builderId}/nodes/reorder`, { order }),

  // Live reply_id uniqueness check — { reply_id, exclude_id? } → { exists: boolean }
  checkReplyId: (builderId: number, params: { reply_id: string; exclude_id?: number }) =>
    api.get(`/flow-builders/${builderId}/nodes/check-reply-id`, { params }),

  // Upload a media file for a multi-message block — returns { url, size, mime_type, asset_id }
  // Server enforces the company's storage quota; a 422 here means quota exceeded.
  uploadMedia: (builderId: number, formData: FormData) =>
    api.post(`/flow-builders/${builderId}/nodes/upload-media`, formData, {
      headers: { 'Content-Type': 'multipart/form-data' },
    }),
  toggle: (builderId: number, id: number) => api.post(`/flow-builders/${builderId}/nodes/${id}/toggle`),

}

/** Assignment Rules → Lead sheet: also append every new lead to a Google Sheet as it arrives. */
export interface LeadSheetState { enabled: boolean; url: string | null; available: boolean; in_plan: boolean; connected: boolean; email: string | null; reason: string | null }
export const leadSheetApi = {
  get: () => api.get<{ data: LeadSheetState }>('/lead-assignment-rules/sheet'),
  set: (enabled: boolean) => api.put<{ message: string; data: LeadSheetState }>('/lead-assignment-rules/sheet', { enabled }),
}

// ── Lead sources (switch incoming channels on / off) and the leads held while one is off ─
export const leadChannelApi = {
  list: () => api.get('/lead-assignment-rules/sources'),
  set: (source: string, enabled: boolean, review_mode?: 'off' | 'smart' | 'all') => api.put('/lead-assignment-rules/sources', { source, enabled, review_mode }),
  /** Switch ONE account of a source (a WA Chat session, a WhatsApp Cloud number, an Instagram account, a widget, an ad account). */
  /** The campaigns of one Meta ad account — searchable and paged (state: all | off | held). */
  campaigns: (p: Record<string, unknown>) => api.get('/lead-assignment-rules/sources/campaigns', { params: p }),
  /** Switch many campaigns at once: the ticked ones ({ids}) or everything the current search / filter shows ({all_matching, search, state}). */
  bulkCampaigns: (body: Record<string, unknown>) => api.put('/lead-assignment-rules/sources/campaigns/bulk', body),
  /** Switch ONE Meta ad campaign by hand — its new leads are held while it is off. */
  setCampaign: (campaignId: number, enabled: boolean) => api.put('/lead-assignment-rules/sources/campaigns', { campaign_id: campaignId, enabled }),
  setAccount: (source: string, accountId: number, enabled: boolean) => api.put('/lead-assignment-rules/sources/accounts', { source, account_id: accountId, enabled }),
}
export const heldLeadApi = {
  list: (p?: Record<string, unknown>) => api.get('/leads/held', { params: p }),
  move: (d: Record<string, unknown>) => api.post('/leads/held/move', d),
  discard: (d: Record<string, unknown>) => api.post('/leads/held/discard', d),
  related: (id: number) => api.get(`/leads/held/${id}/related`),
  rejectDiscard: (ids: number[]) => api.post('/leads/held/reject-discard', { ids }),
  assign: (ids: number[], staff_id: number | null) => api.post('/leads/held/assign', { ids, staff_id }),
  // the contacts handed to me to check
  mine: (status: 'held' | 'moved' | 'discarded' = 'held') => api.get('/leads/held/mine', { params: { status } }),
  mineMove: (ids: number[]) => api.post('/leads/held/mine/move', { ids }),
  mineDiscard: (ids: number[], reason: string) => api.post('/leads/held/mine/discard', { ids, reason }),
}

// ── Lead verification (converted / closed leads) ─
export const leadVerificationApi = {
  list: (p?: Record<string, unknown>) => api.get('/leads/verification', { params: p }),
  approve: (d: Record<string, unknown>) => api.post('/leads/verification/approve', d),
  revoke: (d: Record<string, unknown>) => api.post('/leads/verification/revoke', d),
  reject: (d: { lead_ids: number[]; reason: string }) => api.post('/leads/verification/reject', d),
}

// ── Sales activity (calls / follow-ups / conversions vs targets) ─
export const leadActivityApi = {
  campaigns: (leadId: number) => api.get(`/leads/${leadId}/campaigns`),
  list: (leadId: number) => api.get(`/leads/${leadId}/activities`),
  log: (leadId: number, d: Record<string, unknown>) => api.post(`/leads/${leadId}/activities`, d),
  setCost: (leadId: number, cost: number | null) => api.put(`/leads/${leadId}/cost`, { cost }),
}
export const salesActivityApi = {
  team: (date?: string) => api.get('/hr/sales-activity/team', { params: { date } }),
  staff: (id: number, date?: string) => api.get(`/hr/sales-activity/staff/${id}`, { params: { date } }),
  me: (date?: string) => api.get('/hr/sales-activity/me', { params: { date } }),
  targets: () => api.get('/hr/sales-activity/targets'),
  saveTargets: (d: Record<string, unknown>) => api.put('/hr/sales-activity/targets', d),
  resetTargets: (userId: number) => api.delete(`/hr/sales-activity/targets/${userId}`),
}

// ── Leads ─────────────────────────────────────────────────────────────────────
export const installmentApi = {
  bulkAssign: (ids: number[], assigned_to: number | null, nobody = false) => api.post('/installments/bulk-assign', { ids, assigned_to, nobody }),
  settings: () => api.get('/installments/settings'),
  saveSettings: (d: Record<string, unknown>) => api.put('/installments/settings', d),
  list: (p?: Record<string, unknown>) => api.get('/installments', { params: p }),
  forLead: (leadId: number) => api.get(`/leads/${leadId}/installments`),
  createPlan: (leadId: number, d: Record<string, unknown>) => api.post(`/leads/${leadId}/installments/plan`, d),
  pay: (id: number, d: Record<string, unknown>) => api.post(`/installments/${id}/pay`, d),
  followup: (id: number, d: Record<string, unknown>) => api.post(`/installments/${id}/followup`, d),
  edit: (id: number, d: Record<string, unknown>) => api.patch(`/installments/${id}`, d),
  waive: (id: number, reason: string) => api.post(`/installments/${id}/waive`, { reason }),
  reverse: (paymentId: number, reason: string) => api.post(`/installments/payments/${paymentId}/reverse`, { reason }),
}

export const leadApi = {
  list: (p?: Record<string, unknown>) => api.get('/leads', { params: p }),
  show: (id: number) => api.get(`/leads/${id}`),
  create: (d: Record<string, unknown>) => api.post('/leads', d),
  origins: () => api.get('/leads/origins'),
  claim: (id: number) => api.post(`/leads/${id}/claim`),
  star: (id: number, starred: boolean) => api.put(`/leads/${id}/star`, { starred }),
  update: (id: number, d: Record<string, unknown>) => {
    const cat = d.stage === 'lost' ? takeLostCategory() : null   // picked in the Mark-as-lost dialog
    return api.put(`/leads/${id}`, cat ? { ...d, lost_reason_category: cat } : d)
  },
  assign: (id: number, userId: number) => api.post(`/leads/${id}/assign`, { user_id: userId }),
  bulkAssign: (leadIds: number[], userIds: number[]) => api.post('/leads/bulk-assign', { lead_ids: leadIds, user_ids: userIds, mode: 'round_robin' }),
  autoAssign: (strategy: 'algorithm' | 'round_robin', leadIds: number[] = [], pool?: { staff_scope: string; staff_ids: number[] }, notify?: boolean) =>
    api.post('/leads/auto-assign', { strategy, lead_ids: leadIds, ...(pool ?? {}), ...(notify === undefined ? {} : { notify }) }),
  recall: (p: { lead_ids?: number[]; only_untouched?: boolean; staff_id?: number | null; older_than_hours?: number | null; preview?: boolean; confirm_all?: boolean }) =>
    api.post('/leads/recall', p),
  bulkReassign: (fromUserId: number, toUserId: number, includeClosed = false) =>
    api.post('/leads/bulk-reassign', { from_user_id: fromUserId, to_user_id: toUserId, include_closed: includeClosed }),
  bulkDelete: (leadIds: number[], confirmUnpaid = false) => api.post('/leads/bulk-delete', { lead_ids: leadIds, ...(confirmUnpaid ? { confirm_unpaid: true } : {}) }),
  /** Instagram + website-widget threads for the lead (channel + conversation → their messages). */
  chats: (id: number, p?: Record<string, unknown>) => api.get(`/leads/${id}/chats`, { params: p }),
  /** Referred by: { contact_id } | { name, phone } | { contact_id: null } to clear */
  setReferrer: (id: number, d: Record<string, unknown>) => api.put(`/leads/${id}/referrer`, d),
  /** The lead's WhatsApp Chat conversation, read live from the chat gateway (+ the real number behind an @lid id, when it can be resolved). */
  waChat: (id: number, limit = 100) => api.get(`/leads/${id}/wa-chat`, { params: { limit } }),
  waChatSend: (id: number, body: { text: string; chat_id: string; session_id: number; reply_to?: string | null }) => api.post(`/leads/${id}/wa-chat/send`, body),
  waChatSendMedia: (id: number, file: File, o: { chat_id: string; session_id: number; voice?: boolean; reply_to?: string | null; caption?: string }) => {
    const fd = new FormData(); fd.append('file', file); fd.append('chat_id', o.chat_id); fd.append('session_id', String(o.session_id)); if (o.caption) fd.append('caption', o.caption)
    if (o.voice) fd.append('voice', '1'); if (o.reply_to) fd.append('reply_to', o.reply_to)
    return api.post(`/leads/${id}/wa-chat/send-media`, fd, { headers: { 'Content-Type': 'multipart/form-data' } })
  },
  /** The real file of a WhatsApp Chat message the thread list left out (big or old) — an object URL ready for <audio>/<video>/<img>/<a>. */
  waChatMedia: async (id: number, p: { chat_id: string; session_id: number; message_id: string }): Promise<{ url: string; mimetype: string }> => {
    const r = await api.get(`/leads/${id}/wa-chat/media`, { params: p, responseType: 'blob' })
    return { url: URL.createObjectURL(r.data as Blob), mimetype: (r.data as Blob).type }
  },
  waChatReact: (id: number, body: { chat_id: string; session_id: number; message_id: string; emoji: string }) => api.post(`/leads/${id}/wa-chat/react`, body),
  setCategories: (id: number, categories: string[]) => api.put(`/leads/${id}/categories`, { categories }),
  bulkStatus: (leadIds: number[], d: { stage?: string; reason?: string; priority?: string; category?: string; clear_category?: boolean; categories?: string[]; category_mode?: 'add' | 'replace' | 'remove' }) => api.post('/leads/bulk-status', { lead_ids: leadIds, ...d }),
  delete: (id: number, reason?: string, confirmUnpaid = false) => api.delete(`/leads/${id}`, reason || confirmUnpaid ? { data: { reason, ...(confirmUnpaid ? { confirm_unpaid: true } : {}) } } : undefined),
  crmSync: (id: number) => api.post(`/leads/${id}/crm-sync`),
  analytics: (staffId?: string | number) => api.get('/leads/analytics', { params: staffId ? { staff_id: staffId } : undefined }),
  logs: (p?: Record<string, unknown>) => api.get('/leads/logs', { params: p }),
  sources: () => api.get('/leads/sources'),
  staffOverview: () => api.get('/leads/staff-overview'),
  staffDetail: (id: number) => api.get(`/leads/staff-overview/${id}`),
  staffSummary: (p?: { from?: string; to?: string }) => api.get('/leads/staff-overview/summary', { params: p }),
  staffWork: (id: number, p?: { from?: string; to?: string }) => api.get(`/leads/staff-overview/${id}/work`, { params: p }),
  notes: (id: number) => api.get(`/leads/${id}/notes`),
  addNote: (id: number, content: string) => api.post(`/leads/${id}/notes`, { content }),
}

// ── Lead Categories ─────────────────────────────────────────────────────────
export const leadCategoryApi = {
  list: (p?: Record<string, unknown>) => api.get('/lead-categories', { params: p }),
  create: (d: Record<string, unknown>) => api.post('/lead-categories', d),
  update: (id: number, d: Record<string, unknown>) => api.put(`/lead-categories/${id}`, d),
  delete: (id: number) => api.delete(`/lead-categories/${id}`),
  /** Contacts that have a lead in this category (with labels, latest lead, campaigns, last chat) + stage counts. */
  contacts: (id: number, p?: Record<string, unknown>) => api.get(`/lead-categories/${id}/contacts`, { params: p }),
  /** Put contacts into the category: an open lead is moved in, a contact without one gets a new lead. */
  addContacts: (id: number, contact_ids: number[]) => api.post(`/lead-categories/${id}/contacts`, { contact_ids }),
  removeContact: (id: number, contactId: number) => api.delete(`/lead-categories/${id}/contacts/${contactId}`),
  /** Set (name) or clear (null) ONE lead's category. */
  assign: (lead_id: number, category: string | null) => api.post('/lead-categories/assign', { lead_id, category }),
  /** Flow clicks: customers who reached the flow nodes tagged with this category (filters: from, to, status, node_id, handler, search). */
  flowHits: (id: number, p?: Record<string, unknown>) => api.get(`/lead-categories/${id}/flow-hits`, { params: p }),
  /** Turn customers who clicked but are not a lead yet into leads — { ids } or { all_not_created: true, …filters }. */
  convertFlowHits: (id: number, d: Record<string, unknown>) => api.post(`/lead-categories/${id}/flow-hits/convert`, d),
  /** Hand leads of this category to staff (one person, or shared round-robin) — { user_ids, hit_ids | lead_ids | scope, only_unassigned }. */
  assignLeads: (id: number, d: Record<string, unknown>) => api.post(`/lead-categories/${id}/assign-leads`, d),
}

// ── Lead Sources ─────────────────────────────────────────────────────────────
export const leadSourceApi = {
  list: () => api.get('/lead-sources'),
  create: (d: Record<string, unknown>) => api.post('/lead-sources', d),
  update: (id: number, d: Record<string, unknown>) => api.put(`/lead-sources/${id}`, d),
  delete: (id: number) => api.delete(`/lead-sources/${id}`),
}

// ── Analytics ─────────────────────────────────────────────────────────────────
/** `quiet`: a 403 only fails that call (a dashboard widget) rather than showing the full-page Access Denied screen. */
const quietCfg = (quiet?: boolean) => (quiet ? ({ _quiet403: true } as any) : undefined)
export const analyticsApi = {
  overview: (quiet?: boolean) => api.get('/analytics/overview', quietCfg(quiet)),
  campaigns: (quiet?: boolean) => api.get('/analytics/campaigns', quietCfg(quiet)),
  flows: (quiet?: boolean) => api.get('/analytics/flows', quietCfg(quiet)),
  staff: (quiet?: boolean) => api.get('/analytics/staff', quietCfg(quiet)),
  wallet: (quiet?: boolean) => api.get('/analytics/wallet', quietCfg(quiet)),
  leads: (quiet?: boolean) => api.get('/analytics/leads', quietCfg(quiet)),
  messages: (quiet?: boolean) => api.get('/analytics/messages', quietCfg(quiet)),
  // every member's own figures for the HR / CRM / Lead dashboards (company admin or team head only; 403 otherwise)
  teamMembers: (section: 'hr' | 'crm' | 'leads') => api.get('/analytics/team-members', { params: { section }, _quiet403: true } as any),
}

// ── Settings ──────────────────────────────────────────────────────────────────
export const settingsApi = {
  index: () => api.get('/settings'),
  update: (d: Record<string, unknown>) => api.put('/settings', d),
  updateWa: (d: Record<string, string>) => api.post('/settings/wa-credentials', d),
  regenerateToken: () => api.post('/settings/regenerate-token'),
  messageLogs: (p?: Record<string, unknown>) => api.get('/message-logs', { params: p }),
  verifyWa: () => api.get('/settings/verify-wa'),
  testSend: (d: { phone: string; message?: string }) => api.post('/settings/test-send', d),
  webhookLogs: (p?: { limit?: number; status?: string }) => api.get('/settings/webhook-logs', { params: p }),
  getProfile: () => api.get('/auth/profile'),
  updateProfile: (d: Record<string, unknown>) => api.put('/auth/profile', d),
  updateAvatar: (file: File) => {
    const fd = new FormData()
    fd.append('avatar', file)
    fd.append('_method', 'PUT')
    return api.post('/auth/profile', fd, { headers: { 'Content-Type': 'multipart/form-data' } })
  },
  changePassword: (d: { current_password: string; password: string; password_confirmation: string }) =>
    api.post('/auth/change-password', d),
}


export const messageLogApi = {
  list: (p?: Record<string, unknown>) => api.get('/message-logs', { params: p }),
  stats: (p?: Record<string, unknown>) => api.get('/message-logs/stats', { params: p }),
}

// ── Linked devices (phone-app QR / PIN login) ─────────────────────────────────
export const deviceApi = {
  // my own devices
  mine: () => api.get('/devices'),
  // team overview / one staff member (needs devices.view or staff.view)
  staff: () => api.get('/devices/staff'),
  userDevices: (userId: number) => api.get(`/devices/user/${userId}`),
  // QR / PIN challenge
  createChallenge: (userId?: number) =>
    api.post('/devices/login-challenge', userId ? { user_id: userId } : {}),
  challengeStatus: (id: number) => api.get(`/devices/login-challenge/${id}`),
  cancelChallenge: (id: number) => api.post(`/devices/login-challenge/${id}/cancel`),
  revoke: (deviceId: number) => api.delete(`/devices/${deviceId}`),
  // history = devices that were already removed
  removeHistory: (deviceId: number) => api.delete(`/devices/history/${deviceId}`),
  clearHistory: () => api.delete('/devices/history'),
}

// ── SuperAdmin ────────────────────────────────────────────────────────────────
export const superadminApi = {
  dashboard: () => api.get('/superadmin/stats'),
  stats: () => api.get('/superadmin/stats'),
  billing: () => api.get('/superadmin/billing'),
  companies: (p?: Record<string, unknown>) => api.get('/superadmin/companies', { params: p }),
  showCompany: (id: number) => api.get(`/superadmin/companies/${id}`),
  createCompany: (d: Record<string, unknown>) => api.post('/superadmin/companies', d),
  // updateCompany: (id: number, data: any) => api.put(`/superadmin/companies/${id}`, data),
  updateCompany: (id: number, d: Record<string, unknown>) => api.put(`/superadmin/companies/${id}`, d),
  updateStatus: (id: number, status: string) => api.patch(`/superadmin/companies/${id}/status`, { status }),
  deleteCompany: (id: number) => api.delete(`/superadmin/companies/${id}`),
  topUp: (id: number, amount: number, description?: string) => api.post(`/superadmin/companies/${id}/top-up`, { amount, description }),
  resetApiKey: (id: number) => api.post(`/superadmin/companies/${id}/reset-api-key`),
  companyConfig: (id: number) => api.get(`/superadmin/companies/${id}/config`),
  updateCompanyConfig: (id: number, d: Record<string, unknown>) => api.put(`/superadmin/companies/${id}/config`, d),
  waChatStatus: (id: number) => api.get(`/superadmin/companies/${id}/wa-chat/status`),
  waChatProvision: (id: number) => api.post(`/superadmin/companies/${id}/wa-chat/provision`),
  companyAiSettings: (id: number) => api.get(`/superadmin/companies/${id}/ai-settings`),
  aiTest: (d: { company_id: number; query: string; ai_config?: Record<string, unknown>; use_rag?: boolean }) =>
    api.post('/superadmin/ai-test', d),
  failedJobs: (p?: Record<string, unknown>) => api.get('/superadmin/failed-jobs', { params: p }),
  cronOverview: () => api.get('/superadmin/cron'),
  usageAnalytics: (days = 7) => api.get('/superadmin/usage-analytics', { params: { days } }),
  usageCompany: (id: number, days = 7) => api.get(`/superadmin/usage-analytics/${id}`, { params: { days } }),
  cronRun: (task: string) => api.post('/superadmin/cron/run', { task }),
  cronHistory: (p?: Record<string, unknown>) => api.get('/superadmin/cron/history', { params: p }),
  cronClear: (p?: { older_than_days?: number; task?: string }) => api.delete('/superadmin/cron/history', { params: p }),
  retryFailedJob: (uuid: string) => api.post(`/superadmin/failed-jobs/${uuid}/retry`),
  deleteFailedJob: (uuid: string) => api.delete(`/superadmin/failed-jobs/${uuid}`),
  flushFailedJobs: () => api.delete('/superadmin/failed-jobs'),
  apiLogs: (p?: Record<string, unknown>) => api.get('/superadmin/api-logs', { params: p }),
  apiLogStats: (p?: Record<string, unknown>) => api.get('/superadmin/api-logs/stats', { params: p }),
  errorLogs: (p?: Record<string, unknown>) => api.get('/superadmin/errors', { params: p }),
  showError: (id: number) => api.get(`/superadmin/errors/${id}`),
  clearErrorLogs: (source: string) => api.delete('/superadmin/errors', { params: { source } }),
  systemLogFiles: () => api.get('/superadmin/system-log/files'),
  systemLog: (p?: Record<string, unknown>) => api.get('/superadmin/system-log', { params: p }),
  clearSystemLog: (file: string) => api.delete('/superadmin/system-log', { params: { file } }),
  impersonate: (id: number) => api.post(`/superadmin/companies/${id}/impersonate`),
  plans: () => api.get('/superadmin/plans'),
  planOverview: (id: number) => api.get(`/superadmin/companies/${id}/plan-overview`),
  invoicePdf: (companyId: number, orderId: number, params: { gst: number; rate: number }) => api.get(`/superadmin/companies/${companyId}/invoices/${orderId}/pdf`, { params, responseType: 'blob' }),
  invoiceDetails: (companyId: number, orderId: number, params: { gst: number; rate: number }) => api.get(`/superadmin/companies/${companyId}/invoices/${orderId}/details`, { params }),
  invoiceSettings: () => api.get('/superadmin/invoice-settings'),
  saveInvoiceSettings: (body: any) => api.put('/superadmin/invoice-settings', body),
  saveBillingDetails: (companyId: number, body: any) => api.put(`/superadmin/companies/${companyId}/billing-details`, body),
  toggleModule: (id: number, module: string, enabled: boolean) => api.post(`/superadmin/companies/${id}/module-toggle`, { module, enabled }),
  extendPlan: (id: number, d: { days?: number; months?: number; note?: string; action?: 'extend' | 'reduce' }) => api.post(`/superadmin/companies/${id}/extend-plan`, d),
  extendComplimentary: (id: number, d: { module: string; days?: number; months?: number; note?: string; action?: 'extend' | 'reduce' }) => api.post(`/superadmin/companies/${id}/extend-complimentary`, d),
  createPlan: (d: Record<string, unknown>) => api.post('/superadmin/plans', d),
  updatePlan: (id: number, d: Record<string, unknown>) => api.put(`/superadmin/plans/${id}`, d),
  users: (p?: Record<string, unknown>) => api.get('/superadmin/users', { params: p }),
  mobileModules: () => api.get('/superadmin/mobile-modules'),
  updateMobileModules: (hidden: string[], web_hidden?: string[]) => api.put('/superadmin/mobile-modules', { hidden, web_hidden }),
  companyPermissions: (id: number) => api.get(`/superadmin/companies/${id}/permissions`),
  updateCompanyRolePermissions: (id: number, roleId: number, permissions: string[]) =>
    api.put(`/superadmin/companies/${id}/roles/${roleId}/permissions`, { permissions }),
  resyncCompanyPermissions: (id: number) => api.post(`/superadmin/companies/${id}/permissions/resync`),
}

// ── SuperAdmin: prebuilt WhatsApp template library ────────────────────────────
export const prebuiltTemplateApi = {
  list:   (p?: Record<string, unknown>) => api.get('/superadmin/prebuilt-templates', { params: p }),
  create: (d: Record<string, unknown>) => api.post('/superadmin/prebuilt-templates', d),
  update: (id: number, d: Record<string, unknown>) => api.patch(`/superadmin/prebuilt-templates/${id}`, d),
  remove: (id: number) => api.delete(`/superadmin/prebuilt-templates/${id}`),
}



// ── Phone Numbers ─────────────────────────────────────────────────────────
// ── Baileys button gateway: the company's normal-WhatsApp number that sends flow buttons / lists ──
// Lead handover: temporary cover (with an end date and recall) and permanent transfers, kept as a history per lead
export interface HandoverPerson { id: number; name: string }
export interface HandoverItem {
  id: number; type: 'temporary' | 'permanent'; status: 'active' | 'recalled' | 'handed_on' | 'completed' | 'superseded' | 'permanent'; reason: string | null; notes: string | null; moved_lead: boolean
  from: HandoverPerson | null; to: HandoverPerson | null; by: HandoverPerson | null; tasks: number; starts_at: string | null; ends_at: string | null; ended_at: string | null
}
export interface HandoverCandidate { id: number; name: string; phone: string | null; stage: string; open_tasks: number; next_follow_up_at: string | null; created_at: string }
export interface SplitRow { user_id: number; role: string; target: number; points: number; commission: number; name?: string; commission_amount?: number | null; plan_commission?: number | null }
export interface ConvertedRow {
  lead_id: number; latest: TransferRow; moves: { source: string; type: string }[]; sale_value: number | string | null
  handled: { id: number; name: string; roles: string[] }[]; handled_count: number
  split: { status: 'suggested' | 'pending' | 'approved'; version: number | null; rows: SplitRow[] }
}
export interface TransferRow {
  id: number; key: string; source: 'handover' | 'assignment' | 'switch' | 'reassign'; lead_id: number; lead_name: string; type: 'temporary' | 'permanent'; status: string; reason: string | null; notes: string | null
  from: HandoverPerson | null; to: HandoverPerson | null; by: HandoverPerson | null; ended_by: HandoverPerson | null; original_owner: HandoverPerson | null; current_owner: HandoverPerson | null; lead_stage: string | null; sale_value: number | string | null; enrolled_at: string | null; admission_status: 'pending' | 'approved' | 'rejected' | null; closer: string | null; lead_phone: string | null; lead_created_at: string | null; next_follow_up_at: string | null; last_active_at: string | null; can_return_original: boolean; tasks: number
  created_at: string | null; starts_at: string | null; ends_at: string | null; ended_at: string | null; can_recall: boolean; can_rollback: boolean; can_open: boolean
}
export interface HandoverHistory { original_owner: HandoverPerson | null; current_handler: HandoverPerson | null; active: HandoverItem | null; history: HandoverItem[] }
export interface ActiveHandover { id: number; lead_id: number; lead_name: string; original_owner: HandoverPerson | null; to: HandoverPerson | null; reason: string | null; moved_lead: boolean; ends_at: string | null; due: boolean; tasks: number }
export type RoleHolder = { id: number; role: string; user_id: number; name: string | null; is_primary: boolean; since: string | null; reason: string | null; ended_at?: string }
export type LeadRoleSet = { roles: Record<'owner' | 'follow_up' | 'closer' | 'receiver', RoleHolder[]>; past: RoleHolder[] }
export const leadRolesApi = {
  get:      (leadId: number) => api.get<LeadRoleSet>(`/leads/${leadId}/roles`),
  add:      (leadId: number, d: { role: string; user_id: number; reason?: string }) => api.post(`/leads/${leadId}/roles`, d),
  reassign: (id: number, d: { user_id: number; reason: string }) => api.post(`/leads/roles/${id}/reassign`, d),
  remove:   (id: number, reason: string) => api.delete(`/leads/roles/${id}`, { data: { reason } }),
  primary:  (id: number) => api.post(`/leads/roles/${id}/primary`),
}
export const leadSplitApi = {
  apply: (leadId: number, rows: SplitRow[], note?: string) => api.post(`/leads/${leadId}/split/apply`, { rows: rows.map((r) => ({ user_id: r.user_id, role: r.role, target: r.target, points: r.points, commission: r.commission, commission_amount: r.commission_amount ?? null })), note }),
}
export const leadHandoverApi = {
  history: (leadId: number) => api.get<HandoverHistory>(`/leads/${leadId}/handovers`),
  create:  (leadId: number, d: { type: 'temporary' | 'permanent'; to_user_id: number; ends_on?: string; reason: string; notes?: string; move_lead?: boolean }) => api.post(`/leads/${leadId}/handovers`, d),
  recall:  (id: number) => api.post(`/leads/handovers/${id}/recall`),
  list:    (params?: { lead_stage?: string; user?: number; status?: string; type?: string; q?: string; from_user?: number; to_user?: number; reason?: string; date_from?: string; date_to?: string }) => api.get<{ can_act: boolean; summary: { sent_away: number; received: number; ordered: number } | null; data: TransferRow[] }>('/leads/handovers', { params }),
  candidates: (p: { from_user_id: number; stage?: string; q?: string; sort?: string; dir?: string }) => api.get<{ count: number; open_tasks: number; by_stage: Record<string, number>; data: HandoverCandidate[] }>('/leads/handover-candidates', { params: p }),
  bulk: (d: { lead_ids: number[]; to_user_id: number; type: 'temporary' | 'permanent'; ends_on?: string; reason: string; notes?: string; move_lead?: boolean }) => api.post<{ done: number; requested: number; tasks: number; skipped: { lead_id: number; why: string }[]; message: string }>('/leads/handover-bulk', d),
  bulkUndo: (ids: number[], reason?: string) => api.post<{ undone: number; skipped: { id: number; why: string }[]; message: string }>('/leads/handovers/bulk-undo', { ids, reason }),
  convertedSplits: (params?: { q?: string; user?: number; date_from?: string; date_to?: string }) => api.get<{ can_split: boolean; data: ConvertedRow[] }>('/leads/transferred-converted', { params }),
  returnToOriginalBulk: (lead_ids: number[], reason?: string) => api.post<{ done: number; skipped: { lead_id: number; why: string }[]; message: string }>('/leads/handovers/return-to-original-bulk', { lead_ids, reason }),
  returnToOriginal: (lead_id: number, reason?: string) => api.post('/leads/handovers/return-to-original', { lead_id, reason }),
  rollback: (id: number, reason?: string) => api.post(`/leads/handovers/${id}/rollback`, { reason }),
  extend:  (id: number, ends_on: string) => api.post(`/leads/handovers/${id}/extend`, { ends_on }),
  active:  (params?: { user_id?: number; status?: 'to_decide' }) => api.get<{ handovers: ActiveHandover[] }>('/leads/handovers/active', { params }),
  decide:  (id: number, choice: 'restore' | 'keep') => api.post(`/leads/handovers/${id}/return-decision`, { choice }),
  coverUser: (d: { from_user_id: number; to_user_id: number; until: string; reason?: string; move_lead?: boolean }) => api.post<{ covered: number; skipped: { lead_id: number; why: string }[]; message: string }>('/leads/handovers/cover-user', d),
}

// Admissions: approved / awaiting / rejected per person, next to their target (team lead and admin view)
export interface AdmissionRow { user_id: number; name: string; approved: number; awaiting: number; rejected: number; incentive_waiting: number; target: number; achieved: number; progress: number | null }
export interface AdmissionTeam { month: string; counting_approved_only: boolean; rows: AdmissionRow[]; totals: { approved: number; awaiting: number; rejected: number; incentive_waiting: number } }
export const admissionApi = {
  team: (month?: string) => api.get<AdmissionTeam>('/leads/admissions/team', { params: { month } }),
}

export const baileysApi = {
  session:    () => api.get<{ channel: 'cloud' | 'baileys'; session?: string; state: string; qr: string | null; phone?: string | null; name?: string | null }>('/baileys/session'),
  connect:    () => api.post('/baileys/session'),
  setChannel: (channel: 'cloud' | 'baileys') => api.put('/baileys/channel', { channel }),
  disconnect: () => api.delete('/baileys/session'),
}

// Flow Chat Button: Baileys-based flows, surveys and their activity log
export interface BbNumber { id: number; label: string; phone: string | null; session_id: string; state: string; qr: string | null; pairing_code: string | null; name: string | null; flows_count: number; surveys_count: number }
export interface BbWebhookLog { id: number; number_id: number | null; session: string | null; type: string; chat_id: string | null; outcome: 'handled' | 'ignored' | 'failed'; detail: string | null; payload: Record<string, unknown> | null; created_at: string }
export interface BbChat { id: number; number_id: number | null; number_label: string | null; phone: string | null; contact_name: string | null; last_message_at: string | null; last_message_preview: string | null; unread_count: number }
export interface BbChatMessage { id: number; direction: 'in' | 'out'; sender: 'customer' | 'bot'; type: string; content: string | null; status: 'received' | 'sent' | 'failed'; failure: string | null; created_at: string }
export interface BbFlow { id: number; number_id?: number | null; name: string; trigger_type?: 'keyword' | 'any'; status: 'draft' | 'active'; trigger_keywords: string[]; nodes_count?: number }
export type BbNodeType = 'text' | 'button' | 'list' | 'media' | 'delay' | 'capture'
export interface BbNode {
  id: number; flow_id: number; parent_id: number | null; type: BbNodeType; title: string | null; message: string | null; reply_id: string | null
  media_type: 'image' | 'video' | 'document' | null; media_url: string | null; delay_seconds: number | null; capture_key: string | null; sort_order: number
}
export interface BbQuestion { key: string; text: string; type: 'text' | 'number' | 'choice'; options?: string[] | null; required?: boolean }
export interface BbSurvey { id: number; number_id?: number | null; name: string; status: 'draft' | 'active'; trigger_keywords: string[]; thank_you: string | null; questions?: BbQuestion[]; questions_count?: number; responses_count?: number }
export interface BbActivity { id: number; number_id: number | null; type: string; summary: string; user_id: number | null; created_at: string }

export const baileysButtonsApi = {
  numbers: {
    list:      () => api.get<{ numbers: BbNumber[]; limit: number }>('/baileys/numbers'),
    create:    (d: { label: string; phone: string }) => api.post<{ number: BbNumber }>('/baileys/numbers', d),
    get:       (id: number) => api.get<{ number: BbNumber }>(`/baileys/numbers/${id}`),
    rename:    (id: number, label: string) => api.put(`/baileys/numbers/${id}`, { label }),
    reconnect: (id: number) => api.post<{ number: BbNumber }>(`/baileys/numbers/${id}/reconnect`),
    remove:    (id: number) => api.delete(`/baileys/numbers/${id}`),
  },
  chats: {
    list:     (params: { number_id?: number; search?: string; page?: number }) => api.get<{ data: BbChat[]; current_page: number; last_page: number; unread_total: number }>('/baileys/chats', { params }),
    messages: (id: number, before?: number) => api.get<{ conversation: BbChat; messages: BbChatMessage[]; has_more: boolean }>(`/baileys/chats/${id}/messages`, { params: { before } }),
    read:     (id: number) => api.post(`/baileys/chats/${id}/read`),
  },
  webhookLog: (params: { number_id?: number; outcome?: string; page?: number }) => api.get<{ data: BbWebhookLog[]; current_page: number; last_page: number }>('/baileys/webhook-log', { params }),
  flows: {
    list:       (params?: { number_id?: number }) => api.get<{ flows: BbFlow[]; node_limit: number }>('/baileys/flows', { params }),
    create:     (d: { number_id: number; name: string; trigger_type?: 'keyword' | 'any'; trigger_keywords?: string[] }) => api.post<{ flow: BbFlow }>('/baileys/flows', d),
    seedSamples: (number_id: number) => api.post<{ flows: BbFlow[] }>('/baileys/flows/seed-samples', { number_id }),
    get:        (id: number) => api.get<{ flow: BbFlow; nodes: BbNode[]; node_limit: number }>(`/baileys/flows/${id}`),
    update:     (id: number, d: Partial<{ name: string; trigger_type: 'keyword' | 'any'; trigger_keywords: string[] }>) => api.put(`/baileys/flows/${id}`, d),
    remove:     (id: number) => api.delete(`/baileys/flows/${id}`),
    activate:   (id: number) => api.post(`/baileys/flows/${id}/activate`),
    deactivate: (id: number) => api.post(`/baileys/flows/${id}/deactivate`),
  },
  nodes: {
    create: (flowId: number, d: Partial<BbNode> & { type: BbNodeType }) => api.post<{ node: BbNode }>(`/baileys/flows/${flowId}/nodes`, d),
    update: (flowId: number, id: number, d: Partial<BbNode>) => api.put(`/baileys/flows/${flowId}/nodes/${id}`, d),
    remove: (flowId: number, id: number) => api.delete(`/baileys/flows/${flowId}/nodes/${id}`),
  },
  surveys: {
    list:       (params?: { number_id?: number }) => api.get<{ surveys: BbSurvey[] }>('/baileys/surveys', { params }),
    create:     (d: Partial<BbSurvey> & { number_id: number; name: string; questions: BbQuestion[] }) => api.post<{ survey: BbSurvey }>('/baileys/surveys', d),
    get:        (id: number) => api.get<{ survey: BbSurvey }>(`/baileys/surveys/${id}`),
    update:     (id: number, d: Partial<BbSurvey>) => api.put(`/baileys/surveys/${id}`, d),
    remove:     (id: number) => api.delete(`/baileys/surveys/${id}`),
    activate:   (id: number) => api.post(`/baileys/surveys/${id}/activate`),
    deactivate: (id: number) => api.post(`/baileys/surveys/${id}/deactivate`),
    responses:  (id: number, page = 1) => api.get<{ data: Array<{ id: number; phone: string; state: string; created_at: string; answers: Record<string, string> }>; last_page: number }>(`/baileys/surveys/${id}/responses`, { params: { page } }),
  },
  activity: (params: { number_id?: number; type?: string; from?: string; to?: string; page?: number }) => api.get<{ data: BbActivity[]; current_page: number; last_page: number }>('/baileys/activity', { params }),
}

export const phoneApi = {
  list: () => api.get('/phone-numbers'),
  create: (d: Record<string, unknown>) => api.post('/phone-numbers', d),
  update: (id: number, d: Record<string, unknown>) => api.put(`/phone-numbers/${id}`, d),
  delete: (id: number) => api.delete(`/phone-numbers/${id}`),
  setDefault: (id: number) => api.post(`/phone-numbers/${id}/set-default`),
  verify: (id: number) => api.post(`/phone-numbers/${id}/verify`),
  embeddedSignup: (d: { code: string; phone_number_id: string; waba_id?: string; label?: string }) => api.post('/phone-numbers/embedded-signup', d),
}

export const phoneNumberApi = {
  list: (p?: Record<string, unknown>) => api.get('/phone-numbers', { params: p }),
  show: (id: number) => api.get(`/phone-numbers/${id}`),
  create: (d: Record<string, unknown>) => api.post('/phone-numbers', d),
  update: (id: number, d: Record<string, unknown>) => api.put(`/phone-numbers/${id}`, d),
  delete: (id: number) => api.delete(`/phone-numbers/${id}`),
  setDefault: (id: number) => api.post(`/phone-numbers/${id}/set-default`),
  verify: (id: number) => api.post(`/phone-numbers/${id}/verify`),
}

// ── WA Templates ──────────────────────────────────────────────────────────
export const templateApi = {
  seedSamples: () => api.post('/templates/seed-samples'),
  list: (p?: Record<string, unknown>) => api.get('/templates', { params: p }),
  show: (id: number) => api.get(`/templates/${id}`),
  create: (d: Record<string, unknown>) => api.post('/templates', d),
  duplicate: (id: number) => api.post(`/templates/${id}/duplicate`),
  update: (id: number, d: Record<string, unknown>) => api.put(`/templates/${id}`, d, { timeout: 120_000 }), // an edit of a submitted template is re-pushed to Meta
  delete: (id: number) => api.delete(`/templates/${id}`),
  sync: (id: number) => api.post(`/templates/${id}/sync`),
  syncSingle: (id: number) => api.post(`/templates/${id}/sync`),
  // Submitting talks to Meta (and may wait on it), and a header sample is a real file upload — both can take well over 30 s
  submit: (id: number) => api.post(`/templates/${id}/submit`, undefined, { timeout: 120_000 }),
  syncFromMeta: (d?: { template_id?: string; language?: string }) =>
    api.post('/templates/sync-from-meta', d),
  // A File to upload, or { media_url } for a file already in the Media Library (the server reads it from
  // the company's own library, uploads it to Meta and stores the returned handle).
  uploadHeaderMedia: (id: number, source: File | { media_url: string }, headerFormat?: string) => {
    // headerFormat = the type the form is switching to; the sample is uploaded before the edit is saved
    if (source instanceof File) {
      const fd = new FormData(); fd.append('file', source)
      if (headerFormat) fd.append('header_format', headerFormat)
      return api.post(`/templates/${id}/upload-header-media`, fd, { headers: { 'Content-Type': 'multipart/form-data' }, timeout: 180_000 })
    }
    return api.post(`/templates/${id}/upload-header-media`, { ...source, ...(headerFormat ? { header_format: headerFormat } : {}) }, { timeout: 180_000 })
  },
  deleteHeaderMedia: (id: number) => api.delete(`/templates/${id}/delete-header-media`),
  // Carousel card sample (card addressed by its uid) — a File, or { media_url } from the Media Library
  uploadCarouselCardMedia: (id: number, uid: string, source: File | { media_url: string }, format?: string) => {
    if (source instanceof File) {
      const fd = new FormData(); fd.append('file', source)
      if (format) fd.append('format', format)
      return api.post(`/templates/${id}/carousel-cards/${uid}/upload-media`, fd, { headers: { 'Content-Type': 'multipart/form-data' }, timeout: 180_000 })
    }
    return api.post(`/templates/${id}/carousel-cards/${uid}/upload-media`, { ...source, ...(format ? { format } : {}) }, { timeout: 180_000 })
  },
  deleteCarouselCardMedia: (id: number, uid: string) => api.delete(`/templates/${id}/carousel-cards/${uid}/delete-media`),
  uploadFooterMedia: (id: number, file: File) => {
    const fd = new FormData(); fd.append('file', file)
    return api.post(`/templates/${id}/upload-footer-media`, fd, { headers: { 'Content-Type': 'multipart/form-data' } })
  },
  deleteFooterMedia: (id: number) => api.delete(`/templates/${id}/delete-footer-media`),
  uploadButtonMedia: (id: number, buttonId: number, file: File) => {
    const fd = new FormData(); fd.append('file', file)
    return api.post(`/templates/${id}/buttons/${buttonId}/upload-media`, fd, { headers: { 'Content-Type': 'multipart/form-data' } })
  },
  deleteButtonMedia: (id: number, buttonId: number) => api.delete(`/templates/${id}/buttons/${buttonId}/delete-media`),
}


// ── Sticky notes (floating personal notes on every page) ─────────────────────
export type StickyNote = {
  id: number; title: string | null; content: string | null; color: string
  x: number; y: number; width: number; height: number; minimized: boolean; sort_order: number
}
export type StickySettings = { bubble_x: number | null; bubble_y: number | null; notes_visible: boolean; default_color: string; todo_visible: boolean; todo_x: number | null; todo_y: number | null; todo_bubble_x: number | null; todo_bubble_y: number | null; notes_enabled: boolean; todo_enabled: boolean; assistant_enabled: boolean; sidebar_accordion: boolean; sidebar_hidden: string[] }
export const stickyApi = {
  list: () => api.get<{ notes: StickyNote[]; settings: StickySettings }>('/sticky-notes'),
  getSettings: () => api.get<{ settings: StickySettings }>('/sticky-notes/settings'),
  create: (d: Partial<StickyNote>) => api.post<{ note: StickyNote }>('/sticky-notes', d),
  update: (id: number, d: Partial<StickyNote> & { bring_to_front?: boolean }) => api.put<{ note: StickyNote }>(`/sticky-notes/${id}`, d),
  remove: (id: number) => api.delete(`/sticky-notes/${id}`),
  settings: (d: Partial<StickySettings>) => api.put<{ settings: StickySettings }>('/sticky-notes/settings', d),
}

export const conversationApi = {
  /** A contact's chats (one per WhatsApp number), newest first — for opening a contact's conversation from anywhere. */
  forContact: (contactId: number, phone?: string) => api.get(`/conversations/contact/${contactId}`, { params: phone ? { phone } : undefined }),
  // GET /conversations — inbox list, most recently active first.
  // filter: mine=1 (only conversations assigned to me), unassigned=1 (only unclaimed).
  list: (params?: { status?: string; mine?: number | boolean; lead_stage?: string; unassigned?: number | boolean; unread?: number | boolean; state?: 'unread' | 'read' | 'closed'; starred?: number | boolean; search?: string; page?: number; per_page?: number }) =>
    api.get('/conversations', { params }),

  // GET /conversations/{id}/messages — the newest page of the thread, oldest first, plus has_more. Marks the thread read.
  // Pass before_id (id of the oldest message you already have) to get the page before it.
  messages: (id: number, params?: { before_id?: number; limit?: number; peek?: number }) =>
    api.get(`/conversations/${id}/messages`, { params }),

  // POST /conversations/new — start a chat with an approved template (the only way WhatsApp allows a first message).
  startChat: (d: { wa_phone_number_id: number; phone: string; contact_id?: number | null; template_id: number; variables?: string[] }) =>
    api.post('/conversations/new', d),

  // POST /conversations/{id}/claim — atomic first-come-first-served assignment.
  // Returns 409 if someone else already claimed it (caller should surface that message).
  claim: (id: number) =>
    api.post(`/conversations/${id}/claim`),

  // POST /conversations/{id}/release — give an assigned conversation back to the unassigned pool.
  release: (id: number) =>
    api.post(`/conversations/${id}/release`),

  // PUT /conversations/{id}/star — my personal star on a chat · POST close / reopen — finish with a customer (a new message from them reopens it)
  star: (id: number, starred: boolean) => api.put(`/conversations/${id}/star`, { starred }),
  // POST /conversations/{id}/media — a photo, video, audio file or document (any time; after 24 h WhatsApp itself decides whether to accept it)
  sendMedia: (id: number, file: File, caption?: string, opts?: { voice?: boolean; reply_to?: number | null }) => {
    const fd = new FormData(); fd.append('file', file); if (caption) fd.append('caption', caption)
    if (opts?.voice) fd.append('voice', '1'); if (opts?.reply_to) fd.append('reply_to', String(opts.reply_to))
    return api.post(`/conversations/${id}/media`, fd, { headers: { 'Content-Type': 'multipart/form-data' } })
  },
  // POST /conversations/{id}/messages/{messageId}/react — an emoji reaction on a message; an empty emoji removes ours
  react: (id: number, messageId: number, emoji: string) => api.post(`/conversations/${id}/messages/${messageId}/react`, { emoji }),
  close: (id: number) => api.post(`/conversations/${id}/close`),
  reopen: (id: number) => api.post(`/conversations/${id}/reopen`),

  // POST /conversations/{id}/messages — send a reply. Backend enforces who's allowed
  // to reply (assigned agent, or admin/team_leader override) — a 403 here means
  // permission was denied server-side, not just a UI restriction.
  send: (id: number, payload: { body: string; reply_to?: number | null }) =>
    api.post(`/conversations/${id}/messages`, payload),
}

export const surveyFormApi = {
  seedSamples: () => api.post('/survey-forms/seed-samples'),
  // GET /survey-forms — list forms, optionally filtered by name search
  list: (params?: { search?: string; page?: number; per_page?: number }) =>
    api.get('/survey-forms', { params }),

  // GET /survey-forms/{id}
  show: (id: number) =>
    api.get(`/survey-forms/${id}`),

  // POST /survey-forms
  create: (payload: {
    name: string
    description?: string
    is_active?: boolean
    fields: {
      key: string
      question_text: string
      type: 'text' | 'number' | 'choice'
      options?: string[]
      required?: boolean
    }[]
  }) => api.post('/survey-forms', payload),

  // PUT /survey-forms/{id}
  update: (id: number, payload: {
    name: string
    description?: string
    is_active?: boolean
    fields: {
      key: string
      question_text: string
      type: 'text' | 'number' | 'choice'
      options?: string[]
      required?: boolean
    }[]
  }) => api.put(`/survey-forms/${id}`, payload),

  // DELETE /survey-forms/{id}
  delete: (id: number) =>
    api.delete(`/survey-forms/${id}`),

  // GET /survey-forms/{id}/responses — submitted answers for this form
  responses: (id: number, params?: { status?: string; page?: number; per_page?: number }) =>
    api.get(`/survey-forms/${id}/responses`, { params }),

  duplicate: (id: number) => api.post(`/survey-forms/${id}/duplicate`),
  publishFlow: (id: number) => api.post(`/survey-forms/${id}/publish-flow`),
  analytics: (id: number) => api.get(`/survey-forms/${id}/analytics`),
  exportResponses: (id: number) =>
    api.get(`/survey-forms/${id}/responses/export`, { responseType: 'blob' }),
  responsesToLabel: (id: number, payload: {
    label_id?: number; new_label_name?: string; new_label_color?: string
    field_key?: string; field_value?: string; only_completed?: boolean
  }) => api.post(`/survey-forms/${id}/responses/to-label`, payload),
  responsesToLeads: (id: number, payload: {
    stage?: string; category?: string; assigned_to?: number
    field_key?: string; field_value?: string; only_completed?: boolean
  }) => api.post(`/survey-forms/${id}/responses/to-leads`, payload),
}


export type ModuleInfo = { key: string; label: string; icon: string; group: string; description: string }
export type Entitlements = { all: boolean; modules: string[]; from_plan: string[]; from_addons: string[]; from_complimentary?: string[]; complimentary?: Record<string, string>; locked: ModuleInfo[]; assign_methods: string[] }
export type CouponQuote = { subtotal: number; discount: number; final: number; coupon: { code: string; name: string; discount_type: string; discount_value: number } | null }
export type CartQuote = CouponQuote & { lines: { addon_id: number; name: string; cycle: string; price: number }[] }

// ── Plan Purchase ─────────────────────────────────────────────────────────
export const planApi = {
  list: () => api.get('/plans'),
  publicList: () => api.get('/plans/public'),
  current: () => api.get('/plans/current'),
  history: () => api.get('/plans/history'),
  previewChange: (planId: number, durationType: string) => api.post('/plans/preview-change', { plan_id: planId, duration_type: durationType }),
  createOrder: (planId: number, durationType: string, couponCode?: string | null) => api.post('/plans/create-order', { plan_id: planId, duration_type: durationType, coupon_code: couponCode || undefined }),
  planCouponQuote: (planId: number, durationType: string, couponCode: string) => api.post<CouponQuote>('/plans/coupon/quote', { plan_id: planId, duration_type: durationType, coupon_code: couponCode }),
  modules: () => api.get<{ modules: ModuleInfo[]; groups: Record<string, string>; entitlements: Entitlements }>('/plan/modules'),
  cartQuote: (addonIds: number[], cycle: 'monthly' | 'yearly', couponCode?: string | null) => api.post<CartQuote>('/addons/cart/quote', { addon_ids: addonIds, billing_cycle: cycle, coupon_code: couponCode || undefined }),
  cartOrder: (addonIds: number[], cycle: 'monthly' | 'yearly', couponCode?: string | null) => api.post('/addons/cart/create-order', { addon_ids: addonIds, billing_cycle: cycle, coupon_code: couponCode || undefined }),
  cartVerify: (d: Record<string, unknown>) => api.post('/addons/cart/verify-payment', d),
  verifyPayment: (d: Record<string, unknown>) => api.post('/plans/verify-payment', d),
  addons: () => api.get('/addons'),
  myAddons: () => api.get('/addons/mine'),
  invoices: () => api.get('/billing/invoices'),
  addonOrder: (addonId: number, billingCycle?: 'monthly' | 'yearly') => api.post(`/addons/${addonId}/create-order`, billingCycle ? { billing_cycle: billingCycle } : {}),
  notices: () => api.get<{ notices: PlanNotice[] }>('/plan/notices'),
  verifyAddon: (d: Record<string, unknown>) => api.post('/addons/verify-payment', d),
  // SuperAdmin
  saPlans: () => api.get('/superadmin/plans'),
  saCreatePlan: (d: Record<string, unknown>) => api.post('/superadmin/plans', d),
  saUpdatePlan: (id: number, d: Record<string, unknown>) => api.put(`/superadmin/plans/${id}`, d),
  saDeletePlan: (id: number) => api.delete(`/superadmin/plans/${id}`),
  saAssignCustom: (d: Record<string, unknown>) => api.post('/superadmin/plans/assign', d),
  saUpgradeQuote: (companyId: number, d: Record<string, unknown>) => api.post(`/superadmin/companies/${companyId}/plan-upgrade/quote`, d),
  saUpgradeOrder: (companyId: number, d: Record<string, unknown>) => api.post(`/superadmin/companies/${companyId}/plan-upgrade/order`, d),
  saUpgradeVerify: (companyId: number, d: Record<string, unknown>) => api.post(`/superadmin/companies/${companyId}/plan-upgrade/verify`, d),
  saUpgradeManual: (companyId: number, d: Record<string, unknown>) => api.post(`/superadmin/companies/${companyId}/plan-upgrade/manual`, d),
  saAddonQuote: (companyId: number, d: Record<string, unknown>) => api.post(`/superadmin/companies/${companyId}/addon-purchase/quote`, d),
  saAddonOrder: (companyId: number, d: Record<string, unknown>) => api.post(`/superadmin/companies/${companyId}/addon-purchase/order`, d),
  saAddonVerify: (companyId: number, d: Record<string, unknown>) => api.post(`/superadmin/companies/${companyId}/addon-purchase/verify`, d),
  saAddonManual: (companyId: number, d: Record<string, unknown>) => api.post(`/superadmin/companies/${companyId}/addon-purchase/manual`, d),
  saAddons: () => api.get('/superadmin/addons'),
  saCreateAddon: (d: Record<string, unknown>) => api.post('/superadmin/addons', d),
  saAddonResources: () => api.get<{ resources: { key: string; label: string; kind: string }[] }>('/superadmin/addons/resources'),
  saExpiries: (days: number) => api.get<{ days: number; companies: ExpiryRow[] }>('/superadmin/expiries', { params: { days } }),
  saMarkContacted: (companyId: number, d: { kind: 'plan' | 'trial' | 'addon'; reference_id?: number | null; note?: string }) => api.post(`/superadmin/expiries/${companyId}/contacted`, d),
  saPricingPdf: (scope: string, cycle: string) => api.get('/superadmin/pricing/pdf', { params: { scope, cycle }, responseType: 'blob' }),
  saUpdateAddon: (id: number, d: Record<string, unknown>) => api.put(`/superadmin/addons/${id}`, d),
  saDeleteAddon: (id: number) => api.delete(`/superadmin/addons/${id}`),
  saRestorePlan: (id: number) => api.post(`/superadmin/plans/${id}/restore`),
  saPlanCatalog: () => api.get<{ modules: ModuleInfo[]; groups: Record<string, string>; assign_methods: { key: string; label: string }[]; permissions?: Record<string, { key: string; label: string; type: string }[]>; complimentary_months?: number[] }>('/superadmin/plans/catalog'),
  // Coupons
  saCoupons: () => api.get('/superadmin/coupons'),
  saCreateCoupon: (d: Record<string, unknown>) => api.post('/superadmin/coupons', d),
  saUpdateCoupon: (id: number, d: Record<string, unknown>) => api.put(`/superadmin/coupons/${id}`, d),
  saDeleteCoupon: (id: number) => api.delete(`/superadmin/coupons/${id}`),
  saRestoreCoupon: (id: number) => api.post(`/superadmin/coupons/${id}/restore`),
  saCouponUsage: (id: number) => api.get(`/superadmin/coupons/${id}/usage`),
  saCouponAnalytics: () => api.get('/superadmin/coupons/analytics'),
  // Revenue / payments
  saRevenue: (months = 12) => api.get('/superadmin/revenue', { params: { months } }),
  saPayments: (params: Record<string, unknown>) => api.get('/superadmin/payments', { params }),
  saRecordPayment: (d: Record<string, unknown>) => api.post('/superadmin/payments/manual', d),
  saTopupPackages: () => api.get('/superadmin/topup-packages'),
  saCreateTopup: (d: Record<string, unknown>) => api.post('/superadmin/topup-packages', d),
  saUpdateTopup: (id: number, d: Record<string, unknown>) => api.put(`/superadmin/topup-packages/${id}`, d),
  saDeleteTopup: (id: number) => api.delete(`/superadmin/topup-packages/${id}`),
}

// ── Blacklist ─────────────────────────────────────────────────────────────
export const blacklistApi = {
  list: (p?: Record<string, unknown>) => api.get('/blacklist', { params: p }),
  add: (phone: string, reason?: string) => api.post('/blacklist', { phone, reason }),
  import: (file: File) => {
    const fd = new FormData(); fd.append('file', file)
    return api.post('/blacklist/import', fd, { headers: { 'Content-Type': 'multipart/form-data' } })
  },
  remove: (id: number) => api.delete(`/blacklist/${id}`),
  check: (phone: string) => api.get('/blacklist/check', { params: { phone } }),
}

// ── Lead Import / Export ──────────────────────────────────────────────────
export const leadImportExportApi = {
  import: (file: File, options?: Record<string, string | number | undefined>) => {
    const fd = new FormData(); fd.append('file', file)
    Object.entries(options ?? {}).forEach(([k, v]) => { if (v !== undefined && v !== '') fd.append(k, String(v)) })
    return api.post('/leads/import', fd, { headers: { 'Content-Type': 'multipart/form-data' } })
  },
  sample: (withCountryCode: boolean) => api.get('/leads/import/sample', { params: { with_country_code: withCountryCode ? 1 : 0 }, responseType: 'blob' }),
  export: (p?: Record<string, unknown>) =>
    api.get('/leads/export', { params: p, responseType: 'blob' }),
}

// ── Reports ───────────────────────────────────────────────────────────────
export const reportApi = {
  platform: (p?: Record<string, unknown>) => api.get('/superadmin/reports/platform', { params: p }),
  company: (id: number, p?: Record<string, unknown>) => api.get(`/superadmin/reports/company/${id}`, { params: p }),
  purchases: (p?: Record<string, unknown>) => api.get('/superadmin/reports/purchases', { params: p }),
}

// ── SuperAdmin Staff ──────────────────────────────────────────────────────
export const saStaffApi = {
  list: (p?: Record<string, unknown>) => api.get('/superadmin/staff', { params: p }),
  create: (d: Record<string, unknown>) => api.post('/superadmin/staff', d),
  update: (id: number, d: Record<string, unknown>) => api.put(`/superadmin/staff/${id}`, d),
  delete: (id: number) => api.delete(`/superadmin/staff/${id}`),
  toggle: (id: number) => api.patch(`/superadmin/staff/${id}/toggle`),
  // platform-staff linked devices (same QR / PIN feature)
  devices: (id: number) => api.get(`/superadmin/staff/${id}/devices`),
  deviceChallenge: (id: number) => api.post(`/superadmin/staff/${id}/device-challenge`),
  revokeDevice: (id: number, deviceId: number) =>
    api.delete(`/superadmin/staff/${id}/devices/${deviceId}`),
}

// ── Permissions Editor ────────────────────────────────────────────────────
export const permissionsApi = {
  list: () => api.get('/superadmin/permissions'),
  update: (roleId: number, permissions: string[]) => api.put(`/superadmin/permissions/${roleId}`, { permissions }),
}

// ── Wallet (updated for dynamic topup packages) ───────────────────────────
export const walletV2Api = {
  packages: () => api.get('/wallet/packages'), // now returns superadmin-managed list
}

// ── Exit impersonation ────────────────────────────────────────────────────
export const exitImpersonation = (originalToken: string) =>
  api.post('/superadmin/exit-impersonation', {}, { headers: { 'X-Original-Token': originalToken } })

// ── Lead Assignment ───────────────────────────────────────────────────────
export const leadAssignmentApi = {
  list: (p?: Record<string, unknown>) => api.get('/lead-assignments', { params: p }),
  show: (id: number) => api.get(`/lead-assignments/${id}`),
  stats: () => api.get('/lead-assignments/stats'),
  create: (d: Record<string, unknown>) => api.post('/lead-assignments', d),
  update: (id: number, d: Record<string, unknown>) => api.put(`/lead-assignments/${id}`, d),
  accept: (id: number) => api.post(`/lead-assignments/${id}/accept`),
  decline: (id: number) => api.post(`/lead-assignments/${id}/decline`),
  complete: (id: number) => api.post(`/lead-assignments/${id}/complete`),
  restore: (id: number) => api.post(`/lead-assignments/${id}/restore`),
  transferBulk: (lead_ids: number[], to_staff_id: number, reason?: string) => api.post<{ done: number; skipped: { lead_id: number; why: string }[]; message: string }>('/lead-assignments/transfer-bulk', { lead_ids, to_staff_id, reason }),
  transfer: (id: number, d: { to_staff_id: number; reason?: string }) =>
    api.post(`/lead-assignments/${id}/transfer`, d),
  getRule: () => api.get('/lead-assignment-rules'),
  saveRule: (d: Record<string, unknown>) => api.post('/lead-assignment-rules', d),
  runNow: () => api.post('/lead-assignment-rules/run-now'),
  staffLimits: (staffId: number, d: { max_leads?: number; lead_weight?: number }) => api.patch(`/lead-assignment-rules/staff/${staffId}/limits`, d),
  runs: () => api.get('/lead-assignment-rules/runs'),
  attend: () => api.get('/lead-assignment-rules/attend'),
  saveAttend: (rules: Record<string, unknown>) => api.put('/lead-assignment-rules/attend', { rules }),
  attendMoves: () => api.get('/lead-assignment-rules/attend/moves'),
  eligibility: () => api.get('/lead-assignment-rules/eligibility'),
  routingList: () => api.get('/lead-assignment-rules/routing'),
  routingSave: (d: Record<string, unknown>, id?: number) => id ? api.put(`/lead-assignment-rules/routing/${id}`, d) : api.post('/lead-assignment-rules/routing', d),
  routingDelete: (id: number) => api.delete(`/lead-assignment-rules/routing/${id}`),
  staffAvailability: () => api.get('/staff/availability'),
  toggleAvailability: () => api.post('/staff/availability/toggle'),
  getWorkingHours: () => api.get('/working-hours'),
  saveWorkingHours: (hours: unknown[]) => api.put('/working-hours', { hours }),
  addHoliday: (d: { date: string; name: string }) => api.post('/working-hours/holidays', d),
  removeHoliday: (id: number) => api.delete(`/working-hours/holidays/${id}`),
}

// ── WA Chat analytics (company-scoped, aggregates gateway per-session stats) ──
export const waChatAnalyticsApi = {
  get: () => api.get('/wa-chat/analytics'),
}

// ── Short links (custom /s/{code} redirects) ──────────────────────────────
export const shortLinkApi = {
  list: (p?: Record<string, unknown>) => api.get('/short-links', { params: p }),
  checkCode: (code: string, ignoreId?: number) => api.get('/short-links/check-code', { params: { code, ignore_id: ignoreId } }),
  create: (d: Record<string, unknown>) => api.post('/short-links', d),
  update: (id: number, d: Record<string, unknown>) => api.put(`/short-links/${id}`, d),
  analytics: (id: number, days = 30) => api.get(`/short-links/${id}/analytics`, { params: { days } }),
  remove: (id: number) => api.delete(`/short-links/${id}`),
}

// ── Accounts (ledgers, vouchers, GST, reports) ────────────────────────────────
export const accountsApi = {
  settings: () => api.get('/accounts/settings'),
  saveSettings: (d: Record<string, unknown>) => api.put('/accounts/settings', d),
  dashboard: (p?: Record<string, unknown>) => api.get('/accounts/dashboard', { params: p }),
  ledgers: (p?: Record<string, unknown>) => api.get('/accounts/ledgers', { params: p }),
  createLedger: (d: Record<string, unknown>) => api.post('/accounts/ledgers', d),
  updateLedger: (id: number, d: Record<string, unknown>) => api.put(`/accounts/ledgers/${id}`, d),
  deleteLedger: (id: number) => api.delete(`/accounts/ledgers/${id}`),
  vouchers: (p?: Record<string, unknown>) => api.get('/accounts/vouchers', { params: p }),
  voucher: (id: number) => api.get(`/accounts/vouchers/${id}`),
  createVoucher: (d: Record<string, unknown>) => api.post('/accounts/vouchers', d),
  updateVoucher: (id: number, d: Record<string, unknown>) => api.put(`/accounts/vouchers/${id}`, d),
  deleteVoucher: (id: number) => api.delete(`/accounts/vouchers/${id}`),
  cancelVoucher: (id: number) => api.post(`/accounts/vouchers/${id}/cancel`),
  report: (name: string, p?: Record<string, unknown>) => api.get(`/accounts/reports/${name}`, { params: p }),
  gst: (p?: Record<string, unknown>) => api.get('/accounts/gst', { params: p }),
  items: (p?: Record<string, unknown>) => api.get('/accounts/items', { params: p }),
  createItem: (d: Record<string, unknown>) => api.post('/accounts/items', d),
  updateItem: (id: number, d: Record<string, unknown>) => api.put(`/accounts/items/${id}`, d),
  deleteItem: (id: number) => api.delete(`/accounts/items/${id}`),
  /** e-invoice JSON for the government portal: one voucher, or every B2B sale in a date range. */
  einvoiceCheck: (p: Record<string, unknown>) => api.get('/accounts/einvoice', { params: p }),
  gstReturn: (which: 'gstr1' | 'gstr3b', p: Record<string, unknown>) => api.get(`/accounts/gst/returns/${which}`, { params: p }),
  gstReturnDownload: async (which: 'gstr1' | 'gstr3b', p: Record<string, unknown>, filename: string) => {
    const r = await api.get(`/accounts/gst/returns/${which}`, { params: { ...p, download: 1 }, responseType: 'blob' })
    const a = document.createElement('a')
    a.href = URL.createObjectURL(r.data); a.download = filename; a.click(); URL.revokeObjectURL(a.href)
  },
  customerFromLead: (lead_id: number) => api.post('/accounts/customers/from-lead', { lead_id }),
  bankImport: (ledgerId: number, file: File, map?: Record<string, number>) => {
    const f = new FormData(); f.append('ledger_id', String(ledgerId)); f.append('file', file); if (map) f.append('map', JSON.stringify(map))
    return api.post('/accounts/bank/import', f)
  },
  bankLines: (p: Record<string, unknown>) => api.get('/accounts/bank/lines', { params: p }),
  bankCandidates: (ledger_id: number) => api.get('/accounts/bank/candidates', { params: { ledger_id } }),
  bankAccept: (ledger_id: number, line_ids?: number[]) => api.post('/accounts/bank/accept', { ledger_id, line_ids }),
  bankSuggest: (ledger_id: number) => api.post('/accounts/bank/suggest', { ledger_id }),
  bankMatch: (id: number, entry_id: number) => api.post(`/accounts/bank/lines/${id}/match`, { entry_id }),
  bankUnmatch: (id: number) => api.post(`/accounts/bank/lines/${id}/unmatch`),
  bankIgnore: (id: number, ignore = true) => api.post(`/accounts/bank/lines/${id}/ignore`, { ignore }),
  bankDeleteBatch: (batch: string) => api.delete(`/accounts/bank/batches/${batch}`),
  budgets: (p?: Record<string, unknown>) => api.get('/accounts/budgets', { params: p }),
  saveBudgets: (d: { from: string; rows: { ledger_id: number; amounts: number[] }[] }) => api.put('/accounts/budgets', d),
  budgetReport: (p?: Record<string, unknown>) => api.get('/accounts/budget-report', { params: p }),
  einvoiceDownload: async (params: Record<string, unknown>, filename: string) => {
    const r = await api.get('/accounts/einvoice', { params, responseType: 'blob' })
    const a = document.createElement('a')
    a.href = URL.createObjectURL(r.data); a.download = filename; a.click(); URL.revokeObjectURL(a.href)
  },
  reconcile: (entryIds: number[], date: string | null) => api.post('/accounts/reconcile', { entry_ids: entryIds, date }),
  // Fiscal years (closed in order; closing locks the books)
  fiscalYears: () => api.get('/accounts/fiscal-years'),
  fiscalYearPreview: (id: number) => api.get(`/accounts/fiscal-years/${id}/preview`),
  closeFiscalYear: (id: number) => api.post(`/accounts/fiscal-years/${id}/close`),
  reopenFiscalYear: (id: number) => api.post(`/accounts/fiscal-years/${id}/reopen`),
  // Sales workflow: quotation → invoice, customer credit
  quotations: (p?: Record<string, unknown>) => api.get('/accounts/quotations', { params: p }),
  quotation: (id: number) => api.get(`/accounts/quotations/${id}`),
  createQuotation: (d: Record<string, unknown>) => api.post('/accounts/quotations', d),
  updateQuotation: (id: number, d: Record<string, unknown>) => api.put(`/accounts/quotations/${id}`, d),
  quotationStatus: (id: number, status: string) => api.post(`/accounts/quotations/${id}/status`, { status }),
  convertQuotation: (id: number, d?: Record<string, unknown>) => api.post(`/accounts/quotations/${id}/convert`, d ?? {}),
  duplicateQuotation: (id: number) => api.post(`/accounts/quotations/${id}/duplicate`),
  deleteQuotation: (id: number) => api.delete(`/accounts/quotations/${id}`),
  credit: () => api.get('/accounts/credit'),
  // Payments hub
  paymentDocs: (kind: 'receivable' | 'payable', p?: Record<string, unknown>) => api.get(`/accounts/payments/${kind}`, { params: p }),
  ageing: (kind: 'receivable' | 'payable', p?: Record<string, unknown>) => api.get(`/accounts/payments/${kind}/ageing`, { params: p }),
  advances: (kind: 'receivable' | 'payable', p?: Record<string, unknown>) => api.get(`/accounts/payments/${kind}/advances`, { params: p }),
  applyAdvance: (d: Record<string, unknown>) => api.post('/accounts/payments/apply-advance', d),
  unapplyAdvance: (allocationId: number) => api.delete(`/accounts/payments/allocations/${allocationId}`),
  paymentReport: (p?: Record<string, unknown>) => api.get('/accounts/payments/report', { params: p }),
  // Adjusting entries, fixed assets
  adjusting: (p?: Record<string, unknown>) => api.get('/accounts/adjusting', { params: p }),
  createAdjusting: (d: Record<string, unknown>) => api.post('/accounts/adjusting', d),
  cancelReversal: (id: number) => api.delete(`/accounts/adjusting/${id}/reversal`),
  assets: () => api.get('/accounts/assets'),
  createAsset: (d: Record<string, unknown>) => api.post('/accounts/assets', d),
  updateAsset: (id: number, d: Record<string, unknown>) => api.put(`/accounts/assets/${id}`, d),
  deleteAsset: (id: number) => api.delete(`/accounts/assets/${id}`),
  disposeAsset: (id: number, d: Record<string, unknown>) => api.post(`/accounts/assets/${id}/dispose`, d),
  depreciationPreview: (p?: Record<string, unknown>) => api.get('/accounts/assets/depreciation/preview', { params: p }),
  runDepreciation: (d?: Record<string, unknown>) => api.post('/accounts/assets/depreciation', d ?? {}),
  undoDepreciation: (period: string) => api.delete(`/accounts/assets/depreciation/${period}`),
  // Sample data
  demoStatus: () => api.get('/accounts/demo'),
  loadDemo: () => api.post('/accounts/demo'),
  removeDemo: () => api.delete('/accounts/demo'),
  // Petty cash
  pettyCash: (p?: Record<string, unknown>) => api.get('/accounts/petty-cash', { params: p }),
  pettyTopUp: (d: Record<string, unknown>) => api.post('/accounts/petty-cash/top-up', d),
  pettySpend: (d: Record<string, unknown>) => api.post('/accounts/petty-cash/spend', d),
  // Payroll (separate permission: accounts.payroll)
  employees: () => api.get('/accounts/payroll/employees'),
  createEmployee: (d: Record<string, unknown>) => api.post('/accounts/payroll/employees', d),
  updateEmployee: (id: number, d: Record<string, unknown>) => api.put(`/accounts/payroll/employees/${id}`, d),
  deleteEmployee: (id: number) => api.delete(`/accounts/payroll/employees/${id}`),
  staffCandidates: () => api.get('/accounts/payroll/staff-candidates'),
  employeeAdvances: (employeeId?: number) => api.get('/accounts/payroll/employee-advances', { params: { employee_id: employeeId } }),
  giveAdvance: (d: Record<string, unknown>) => api.post('/accounts/payroll/employee-advances', d),
  deleteAdvance: (id: number) => api.delete(`/accounts/payroll/employee-advances/${id}`),
  tdsEstimate: (employeeId: number) => api.get(`/accounts/payroll/employees/${employeeId}/tds-estimate`),
  payslipsPdf: (runId: number, lineId?: number) => api.get(`/accounts/payroll/runs/${runId}/payslips`, { params: { line: lineId }, responseType: 'blob' }),
  salaryRegister: (runId: number) => api.get(`/accounts/payroll/runs/${runId}/register`, { responseType: 'blob' }),
  employeesFromStaff: (userIds: number[]) => api.post('/accounts/payroll/employees/from-staff', { user_ids: userIds }),
  settlementQuote: (id: number, date?: string) => api.get(`/accounts/payroll/employees/${id}/settlement`, { params: { date } }),
  settleEmployee: (id: number, d: Record<string, unknown>) => api.post(`/accounts/payroll/employees/${id}/settle`, d),
  payrollRuns: () => api.get('/accounts/payroll/runs'),
  payrollRun: (id: number) => api.get(`/accounts/payroll/runs/${id}`),
  createPayrollRun: (period: string) => api.post('/accounts/payroll/runs', { period }),
  updatePayrollLine: (runId: number, lineId: number, d: Record<string, unknown>) => api.put(`/accounts/payroll/runs/${runId}/lines/${lineId}`, d),
  refreshPayrollRun: (id: number) => api.post(`/accounts/payroll/runs/${id}/refresh`),
  postPayrollRun: (id: number) => api.post(`/accounts/payroll/runs/${id}/post`),
  unpostPayrollRun: (id: number) => api.post(`/accounts/payroll/runs/${id}/unpost`),
  payPayrollRun: (id: number, d: Record<string, unknown>) => api.post(`/accounts/payroll/runs/${id}/pay`, d),
  unpayPayrollRun: (id: number) => api.post(`/accounts/payroll/runs/${id}/unpay`),
  deletePayrollRun: (id: number) => api.delete(`/accounts/payroll/runs/${id}`),
  /** CSV export — fetched with the auth header, then saved as a file. */
  download: async (url: string, params: Record<string, unknown>, filename: string) => {
    const r = await api.get(url, { params: { ...params, format: 'csv' }, responseType: 'blob' })
    const a = document.createElement('a')
    a.href = URL.createObjectURL(r.data); a.download = filename; a.click(); URL.revokeObjectURL(a.href)
  },
}

// ── Flow builder: pickers for the AI-agent button / node (existing AI Agent data) ─────────────
export const flowAiApi = {
  /** existing AI agents (AI Agent → playbooks) */
  agents: () => api.get('/wa-agent/playbook'),
  /** existing knowledge-base documents */
  knowledge: () => api.get('/wa-agent/knowledge-base'),
}

// ── Demo requests (public "Book a demo" form + superadmin lead management) ───
export const demoApi = {
  book: (d: Record<string, unknown>) => api.post('/auth/demo-requests', d),
  list: (params: Record<string, unknown>) => api.get('/superadmin/demo-requests', { params }),
  update: (id: number, d: Record<string, unknown>) => api.put(`/superadmin/demo-requests/${id}`, d),
  remove: (id: number) => api.delete(`/superadmin/demo-requests/${id}`),
}

// ── Support tickets ───────────────────────────────────────────────────────────
const blobGet = (url: string) => api.get(url, { responseType: 'blob' })
const multipart = { headers: { 'Content-Type': 'multipart/form-data' } }

/** Company side: raise tickets to the platform team and follow them. */
export const supportApi = {
  meta: () => api.get('/support-tickets/meta'),
  list: (params?: Record<string, unknown>) => api.get('/support-tickets', { params }),
  show: (id: number) => api.get(`/support-tickets/${id}`),
  create: (d: FormData) => api.post('/support-tickets', d, multipart),
  reply: (id: number, d: FormData) => api.post(`/support-tickets/${id}/reply`, d, multipart),
  close: (id: number) => api.post(`/support-tickets/${id}/close`),
  reopen: (id: number) => api.post(`/support-tickets/${id}/reopen`),
  rate: (id: number, rating: number, feedback?: string) => api.post(`/support-tickets/${id}/rate`, { rating, feedback }),
  download: (id: number, attId: number) => blobGet(`/support-tickets/${id}/attachments/${attId}`),
}

/** Platform side (superadmin + platform staff): the support desk. */
export const supportAdminApi = {
  meta: () => api.get('/superadmin/support/meta'),
  stats: () => api.get('/superadmin/support/stats'),
  list: (params?: Record<string, unknown>) => api.get('/superadmin/support/tickets', { params }),
  show: (id: number) => api.get(`/superadmin/support/tickets/${id}`),
  reply: (id: number, d: FormData) => api.post(`/superadmin/support/tickets/${id}/reply`, d, multipart),
  update: (id: number, d: Record<string, unknown>) => api.patch(`/superadmin/support/tickets/${id}`, d),
  remove: (id: number) => api.delete(`/superadmin/support/tickets/${id}`),
  download: (id: number, attId: number) => blobGet(`/superadmin/support/tickets/${id}/attachments/${attId}`),
  departments: () => api.get('/superadmin/support/departments'),
  createDepartment: (d: Record<string, unknown>) => api.post('/superadmin/support/departments', d),
  updateDepartment: (id: number, d: Record<string, unknown>) => api.put(`/superadmin/support/departments/${id}`, d),
  removeDepartment: (id: number) => api.delete(`/superadmin/support/departments/${id}`),
}

export type PlanNotice = {
  id: string; type: 'plan_expiring' | 'plan_expired' | 'addon_expiring' | 'addon_expired' | 'over_limit'
  severity: 'info' | 'warning' | 'critical'; title: string; message: string; days_left: number | null
  cta: { label: string; url: string }
}
export type ExpiryRow = {
  company_id: number; name: string; status: string; email: string | null; phone: string | null
  owner: { name: string; email: string | null; phone: string | null } | null
  plan: { kind: 'plan' | 'trial'; name: string | null; ends_at: string | null; days_left: number | null }
  addons: { id: number; name: string; resource: string | null; amount: number | null; cycle: string; expires_at: string; days_left: number }[]
  last_followup: { kind: string; note: string | null; contacted_at: string; by: string | null } | null
}

// ── Deleted leads, lead reports, staff extras, package panel ──────────────
export const leadDeletedApi = {
  verify: (ids: number[]) => api.post('/leads/deleted/verify', { ids }),
  list: (p?: Record<string, unknown>) => api.get('/leads/deleted', { params: p }),
  show: (id: number) => api.get(`/leads/deleted/${id}`),
  restore: (ids: number[]) => api.post('/leads/deleted/restore', { ids }),
  purge: (ids: number[]) => api.post('/leads/deleted/purge', { ids }),
}
export const expenseClaimApi = {
  list: (p?: Record<string, unknown>) => api.get('/expense-claims', { params: p }),
  create: (d: FormData) => api.post('/expense-claims', d),
  review: (id: number, d: { decision: 'approved' | 'rejected'; approved_amount?: number; expense_ledger_id?: number | null; note?: string }) => api.post(`/expense-claims/${id}/review`, d),
  cancel: (id: number) => api.post(`/expense-claims/${id}/cancel`),
  receiptBlob: (id: number, n: number) => api.get(`/expense-claims/${id}/receipts/${n}`, { responseType: 'blob' }),
}
export const leadSwitchApi = {
  targets: () => api.get('/leads/switch-targets'),
  list: (status?: string | { status?: string; q?: string; from_user?: number; to_user?: number; date_from?: string; date_to?: string }) => api.get('/leads/switch-requests', { params: typeof status === 'string' ? { status } : (status ?? {}) }),
  staffOptions: (withInactive = false) => api.get<{ data: { id: number; name: string; active?: boolean }[] }>('/leads/staff-options', { params: withInactive ? { with_inactive: 1 } : {} }),
  request: (d: { lead_ids: number[]; to_user_id: number; reason: string; from_user_id?: number }) => api.post('/leads/switch-requests', d),
  review: (id: number, decision: 'approved' | 'rejected', note?: string) => api.post(`/leads/switch-requests/${id}/review`, { decision, note }),
  cancel: (id: number) => api.delete(`/leads/switch-requests/${id}`),
  rebalance: (user_id: number) => api.post('/leads/rebalance', { user_id }),
  handOver: (from_user_id: number, reason?: string) => api.post('/leads/hand-over', { from_user_id, reason }),
}
export const leadReportApi = {
  scheduled: (p?: Record<string, unknown>) => api.get('/leads/reports/scheduled', { params: p }),
  sources: (p?: Record<string, unknown>) => api.get('/leads/reports/sources', { params: p }),
  staff: (p?: Record<string, unknown>) => api.get('/leads/reports/staff', { params: p }),
  rejected: (p?: Record<string, unknown>) => api.get('/leads/reports/rejected', { params: p }),
  summary: (p?: Record<string, unknown>) => api.get('/leads/reports/summary', { params: p }),
  campaigns: (p?: Record<string, unknown>) => api.get('/leads/reports/campaigns', { params: p }),
  funnel: (p?: Record<string, unknown>) => api.get('/leads/reports/funnel', { params: p }),
  lostReasons: (p?: Record<string, unknown>) => api.get('/leads/reports/lost-reasons', { params: p }),
  discipline: (p?: Record<string, unknown>) => api.get('/leads/reports/discipline', { params: p }),
  performance: (p?: Record<string, unknown>) => api.get('/leads/reports/performance', { params: p }),
  sourceRevenue: (p?: Record<string, unknown>) => api.get('/leads/reports/source-revenue', { params: p }),
  trends: (p?: Record<string, unknown>) => api.get('/leads/reports/trends', { params: p }),
  channels: (p?: Record<string, unknown>) => api.get('/leads/reports/channels', { params: p }),
  verification: (p?: Record<string, unknown>) => api.get('/leads/reports/verification', { params: p }),
  deleted: (p?: Record<string, unknown>) => api.get('/leads/reports/deleted', { params: p }),
}
export const staffExtrasApi = {
  designations: () => api.get('/staff/extras/designations'),
  addDesignation: (name: string) => api.post('/staff/extras/designations', { name }),
  documentTypes: () => api.get('/staff/extras/document-types'),
  addDocumentType: (name: string) => api.post('/staff/extras/document-types', { name }),
  show: (id: number) => api.get(`/staff/${id}/extras`),
  update: (id: number, d: { designation?: string | null; joined_on?: string | null; accessible_user_ids?: number[]; languages?: string[] }) => api.put(`/staff/${id}/extras`, d),
  documents: (id: number) => api.get(`/staff/${id}/documents`),
  upload: (id: number, type: string, file: File, title?: string) => {
    const fd = new FormData(); fd.append('type', type); fd.append('file', file); if (title) fd.append('title', title)
    return api.post(`/staff/${id}/documents`, fd, { headers: { 'Content-Type': 'multipart/form-data' } })
  },
  leadsSummary: (id: number, month?: string) => api.get(`/staff/${id}/leads`, { params: { month } }),
  performance: (id: number, months = 6) => api.get(`/staff/${id}/performance`, { params: { months } }),
  activity: (id: number) => api.get(`/staff/${id}/activity`),
  salary: (id: number) => api.get(`/staff/${id}/salary`),
  updateSalary: (id: number, d: { monthly_salary: number | null; hourly_rate: number | null; effective_from?: string; note?: string; pf_applicable?: boolean; pf_cap_wage?: boolean; esi_applicable?: boolean; professional_tax?: number; basic_percent?: number }) => api.put(`/staff/${id}/salary`, d),
  targets: (id: number, month?: string) => api.get(`/staff/${id}/targets`, { params: { month } }),
  setTarget: (id: number, d: { month: string | null; monthly_target: number }) => api.put(`/staff/${id}/targets`, d),
  removeTarget: (id: number, rowId: number) => api.delete(`/staff/${id}/targets/${rowId}`),
  setCategoryTarget: (id: number, d: { category: string; month: string | null; target_amount: number; incentive_percent: number }) => api.put(`/staff/${id}/category-targets`, d),
  removeCategoryTarget: (id: number, rowId: number, month?: string) => api.delete(`/staff/${id}/category-targets/${rowId}`, { params: { month } }),
  personal: (id: number) => api.get(`/staff/${id}/personal`),
  updatePersonal: (id: number, d: Record<string, any>) => api.put(`/staff/${id}/personal`, d),
  overview: (id: number, month?: string) => api.get(`/staff/${id}/overview`, { params: { month } }),
  loginAs: (id: number, readOnly = true) => api.post(`/staff/${id}/login-as`, { read_only: readOnly }),
  removeDocument: (id: number, docId: number) => api.delete(`/staff/${id}/documents/${docId}`),
}
export const notificationApi = {
  list: (p?: { category?: string; unread?: boolean; per_page?: number }) => api.get('/notifications', { params: p }),
  counts: () => api.get('/notifications/unread-count'),
  read: (ids?: number[]) => api.post('/notifications/read', ids ? { ids } : {}),
  clear: (p: { ids?: number[]; category?: string }) => api.post('/notifications/clear', p),
}
export const companyPackageApi = { get: () => api.get('/company-package') }

// ── Per-channel "Leads" pages: Instagram, Messenger (same endpoints, ?channel=) and the website widget ─────────
export const channelLeadsApi = {
  list: (channel: 'instagram' | 'facebook', p: { tab: string; search?: string; page?: number }) => api.get('/instagram/leads', { params: { channel, ...p } }),
  move: (channel: 'instagram' | 'facebook', id: number, d: { name?: string; phone: string }) => api.post(`/instagram/leads/${id}/move`, d, { params: { channel } }),
}
export const widgetLeadsApi = {
  list: (p: { tab: string; search?: string; page?: number }) => api.get('/widgets/live/leads', { params: p }),
  move: (id: number, d: { name?: string; phone?: string }) => api.post(`/widgets/live/leads/${id}/move`, d),
}

// ── Settings → Data cleanup: back up, clear and restore parts of the company's data ──
export const dataManagementApi = {
  sections: () => api.get('/data-management/sections'),
  exportBackup: (sections: string[], password: string) => api.post('/data-management/export', { sections, password }, { responseType: 'blob' }),
  clear: (sections: string[], password: string, confirm: string) => api.post('/data-management/clear', { sections, password, confirm }),
  validateImport: (file: File) => { const fd = new FormData(); fd.append('file', file); return api.post('/data-management/import/validate', fd, { headers: { 'Content-Type': 'multipart/form-data' } }) },
  importBackup: (file: File, password: string) => { const fd = new FormData(); fd.append('file', file); fd.append('password', password); return api.post('/data-management/import', fd, { headers: { 'Content-Type': 'multipart/form-data' } }) },
}

// ── Settings → Access denied: the 403s staff hit, for the company owner / admin ──
export const permissionDenialApi = {
  list: (params: Record<string, unknown>) => api.get('/permission-denials', { params }),
  setStatus: (ids: number[], status: 'pending' | 'solved') => api.post('/permission-denials/status', { ids, status }),
  remove: (ids: number[]) => api.post('/permission-denials/bulk-delete', { ids }),
  removeSolved: () => api.post('/permission-denials/bulk-delete', { all_solved: true }),
}

// ── Leads → API Integration: bearer tokens other systems use to push / read leads ──
export const leadApiTokenApi = {
  list: () => api.get('/leads/api-tokens'),
  create: (d: Record<string, unknown>) => api.post('/leads/api-tokens', d),
  update: (id: number, d: Record<string, unknown>) => api.patch(`/leads/api-tokens/${id}`, d),
  regenerate: (id: number) => api.post(`/leads/api-tokens/${id}/regenerate`),
  remove: (id: number) => api.delete(`/leads/api-tokens/${id}`),
  logs: (id: number) => api.get(`/leads/api-tokens/${id}/logs`),
  /** Leads that arrived through an access token (filters: from, to, assigned, stage, token_id, search). */
  leads: (p?: Record<string, unknown>) => api.get('/leads/api-tokens/leads', { params: p }),
}

// ── Incentive & Commission ──────────────────────────────────────────────────
export type PayoutPolicy = { id: number; version: number; effective_from: string; mode: 'points' | 'commission' | 'both' | 'off'; [k: string]: any }
export type LedgerRow = { id: number; user_id: number; user_name: string | null; lead_id: number | null; role: string | null; txn_type: string; points: string; amount: string | null; base_amount: string | null; payment_ref: string | null; policy_version: number | null; mode: string | null; txn_date: string; status: string; payout_id: number | null; reverses_id: number | null; note: string | null }
export type StaffNumbers = { engine_on?: boolean; user_id: number; period: string; assigned_leads: number; active_leads: number; follow_ups_done: number; admissions: Record<'total' | 'owner' | 'follow_up' | 'closer' | 'receiver', number>; points: number; target_credit: number; target: number; target_percent: number | null; commission: Record<'pending' | 'earned' | 'approved' | 'paid', number> | null; monthly: { month: string; points: number; commission: number | null }[] }
export type ReportResult = { title: string; columns: string[]; rows: (string | number | boolean)[][] }
export const payoutApi = {
  policy:       () => api.get<{ current: PayoutPolicy | null; history: PayoutPolicy[]; defaults: Record<string, any> }>('/leads/payout/policy'),
  publish:      (config: Record<string, unknown>) => api.post<{ policy: PayoutPolicy }>('/leads/payout/policy', { config }),
  leaderboard:  (period: string) => api.get<{ rows: { user_id: number; name: string; points: number; admissions: number; commission: Record<string, number> }[] }>('/leads/payout/leaderboard', { params: { period } }),
  me:           (period = 'monthly') => api.get<StaffNumbers>('/leads/payout/me', { params: { period } }),
  staff:        (id: number, period = 'monthly') => api.get<StaffNumbers>(`/leads/payout/staff/${id}`, { params: { period } }),
  ledger:       (p: Record<string, unknown>) => api.get<{ rows: LedgerRow[]; total: number }>('/leads/payout/ledger', { params: p }),
  entryHistory: (id: number) => api.get<{ events: { from_status: string | null; to_status: string; by: number | null; note: string | null; created_at: string }[] }>(`/leads/payout/ledger/${id}/history`),
  move:         (id: number, to: 'earned' | 'approved') => api.post(`/leads/payout/ledger/${id}/status`, { to }),
  reverse:      (id: number, reason: string, amount?: number) => api.post(`/leads/payout/ledger/${id}/reverse`, { reason, amount }),
  adjust:       (d: { user_id: number; points?: number; amount?: number; reason: string }) => api.post('/leads/payout/adjust', d),
  payouts:      () => api.get<{ payouts: { id: number; reference: string; status: string; total: string; period_from: string | null; period_to: string | null }[] }>('/leads/payout/payouts'),
  createPayout: (entry_ids: number[]) => api.post('/leads/payout/payouts', { entry_ids }),
  authorize:    (id: number) => api.post(`/leads/payout/payouts/${id}/authorize`),
  pay:          (id: number) => api.post(`/leads/payout/payouts/${id}/paid`),
  audit:        (p: Record<string, unknown>) => api.get<{ total: number; rows: { lead_id: number; name: string; enrolled_at: string | null; sale_value: string | null; status: 'approved' | 'awaiting' | 'rejected'; approved_at: string | null; roles: Record<string, string[]>; allocation_versions: number; reversals: number }[] }>('/leads/payout/audit-history', { params: p }),
  contribution: (leadId: number) => api.get<{ versions: { id: number; version: number; policy_version: number | null; override_reason: string | null; created_at: string; created_by: string | null; rows: { user_id: number; name: string | null; role: string; percent: number }[] }[] }>(`/leads/${leadId}/contribution`),
  override:     (leadId: number, reason: string, rows: { user_id: number; role: string; percent: number }[]) => api.post(`/leads/${leadId}/contribution/override`, { reason, rows }),
  report:       (key: string, p: Record<string, unknown>) => api.get<ReportResult>(`/leads/payout/reports/${key}`, { params: p }),
  download:     (key: string, p: Record<string, unknown>, format: 'csv' | 'xls') => api.get(`/leads/payout/reports/${key}`, { params: { ...p, format }, responseType: 'blob' }),
}

// ── Lead Details: the whole lifecycle in one read, and the admission split decision ──
export type JourneyPerson = { id: number; name: string } | null
export type LeadJourney = {
  overview: { original_owner: JourneyPerson; current_handler: JourneyPerson; assignment_type: 'original' | 'temporary' | 'permanent'; since: string | null; expected_end: string | null; transfers: number; stage: string; next_follow_up_at: string | null; admission_status: 'not_admitted' | 'awaiting' | 'approved' | 'rejected'; active_handover_id: number | null }
  timeline: { id: number; from: JourneyPerson; to: JourneyPerson; at: string | null; starts_at: string | null; ends_at: string | null; ended_at: string | null; type: 'temporary' | 'permanent'; reason: string | null; notes: string | null; by: JourneyPerson; status: string; tasks: number }[]
  followups: { kind: string; staff: JourneyPerson; at: string | null; method: string | null; notes: string | null; outcome: string | null; next_follow_up_at: string | null; handover_id: number | null }[]
  contributors: { user_id: number; name: string; roles: string[]; follow_ups: number; last_activity: string | null; periods: number }[]
  split: { id: number; status: 'pending' | 'approved' | 'rejected'; note: string | null; decided_by: string | null; decided_at: string | null; requested_at: string | null; rows: { user_id: number; role: string; name: string | null; target: number; points: number; commission: number }[]; events: { event: string; by: string | null; note: string | null; at: string | null }[] } | null
}
export const leadJourneyApi = {
  get:     (leadId: number) => api.get<LeadJourney>(`/leads/${leadId}/journey`),
  approve: (leadId: number, rows: { user_id: number; role: string; target: number; points: number; commission: number }[], note?: string) => api.post(`/leads/${leadId}/split/approve`, { rows, note }),
  reject:  (leadId: number, note: string) => api.post(`/leads/${leadId}/split/reject`, { note }),
  again:   (leadId: number) => api.post(`/leads/${leadId}/split/request`),
  queue:   (status = 'pending') => api.get<{ splits: { id: number; lead_id: number; status: string; created_at: string; lead_name: string | null; sale_value: string | null }[] }>('/leads/payout/splits', { params: { status } }),
}

// ── Temporary assignments: pending approval / active / history, kept apart ──
export type CoverRow = { kind: 'request' | 'handover'; id: number; lead_id: number; lead_name: string; original_owner: { id: number; name: string } | null; from: { id: number; name: string } | null; to: { id: number; name: string } | null; type: 'temporary' | 'permanent'; status: string; reason: string | null; notes: string | null; starts_at: string | null; ends_at: string | null; ended_at: string | null; requested_by: { id: number; name: string } | null; decided_by: { id: number; name: string } | null; decision_note: string | null; at: string; due?: boolean }
export const coverListApi = {
  list:    (tab: 'pending' | 'active' | 'history', p?: Record<string, unknown>) => api.get<{ tab: string; rows: CoverRow[]; can_approve: boolean; counts: { pending: number } }>('/leads/temporary-assignments', { params: { tab, ...p } }),
  approve: (id: number, note?: string) => api.post(`/leads/cover-requests/${id}/approve`, { note }),
  reject:  (id: number, note: string) => api.post(`/leads/cover-requests/${id}/reject`, { note }),
}

// ── Superadmin price list: saved versions of the services, combos, add-ons and included lines ──
export type PricingVersion = { id: number; note: string | null; by: string | null; at: string | null; built_in: boolean; services: number | null; combos: number | null }
export const pricingApi = {
  get:     () => api.get<{ data: import('@/lib/salesPricing').PricingData | null; version: number; note: string | null; updated_at: string | null; updated_by: string | null }>('/superadmin/pricing'),
  save:    (data: import('@/lib/salesPricing').PricingData, note?: string) => api.put<{ version: number }>('/superadmin/pricing', { data, note }),
  history: () => api.get<{ versions: PricingVersion[] }>('/superadmin/pricing/history'),
  restore: (id: number) => api.post<{ version: number }>(`/superadmin/pricing/restore/${id}`),
  reset:   () => api.post<{ version: number }>('/superadmin/pricing/reset'),
}

// ── Services & Pricing: a company's owner/admin browses the price list and sends a request; the platform team works them in Service Requests ──
export type ServiceRequestRow = { id: number; kind: 'service' | 'combo' | 'addon'; item_id: string | null; item_name: string; billing: 'yearly' | 'monthly' | null; quoted_price: number | null; preferred_time: string | null; message: string | null; status: string; created_at: string }
// ── Superadmin → Workspaces & Roles: what each workspace gives, and the default roles every company starts with ──
export type WorkspaceSection = { key: string; label: string; icon: string; color: string | null; description: string; all_permissions: boolean; is_custom: boolean; hidden: boolean; can_hide: boolean; permissions: string[] }
export type DefaultRole = { name: string; description: string; color: string; is_custom: boolean; enabled: boolean; can_disable: boolean; permissions: string[] }
export type PermissionGroup = { module: string | null; label: string; permissions: { key: string; label: string; type: string; group: string | null }[] }
export const workspaceAdminApi = {
  get:          () => api.get<{ sections: WorkspaceSection[]; roles: DefaultRole[]; catalogue: PermissionGroup[]; companies: number }>('/superadmin/workspaces'),
  saveSection:  (key: string, permissions: string[]) => api.put(`/superadmin/workspaces/sections/${key}`, { permissions }),
  resetSection: (key: string) => api.delete(`/superadmin/workspaces/sections/${key}`),
  saveRole:     (name: string, permissions: string[]) => api.put(`/superadmin/workspaces/roles/${encodeURIComponent(name)}`, { permissions }),
  resetRole:    (name: string) => api.delete(`/superadmin/workspaces/roles/${encodeURIComponent(name)}`),
  setSectionHidden: (key: string, hidden: boolean) => api.put(`/superadmin/workspaces/sections/${key}/visibility`, { hidden }),
  setRoleEnabled:   (name: string, enabled: boolean) => api.put(`/superadmin/workspaces/roles/${encodeURIComponent(name)}/enabled`, { enabled }),
  applyRoles:   () => api.post<{ companies: number }>('/superadmin/workspaces/apply-roles'),
}

// ── Superadmin → what one company shows in its mobile app and web menu, per workspace (moved here from the company's Settings → Mobile App) ──
export type AppLayout = { tabs: Record<string, boolean>; profile_items: Record<string, boolean>; hidden_modules: string[]; hidden_sections: string[] }
export type AppLayoutTarget = { key: string; label: string; kind: 'default' | 'workspace'; icon: string | null; is_custom: boolean; layout: AppLayout }
export type AppLayoutConfig = { company: { id: number; name: string }; targets: AppLayoutTarget[]; tab_labels: Record<string, string>; profile_item_labels: Record<string, string>; catalogue: { id: string; title: string; group: string }[]; web_sections: { id: string; label: string }[] }
export const companyAppLayoutApi = {
  get:   (companyId: number) => api.get<AppLayoutConfig>(`/superadmin/companies/${companyId}/app-layout`),
  save:  (companyId: number, target: string, layout: AppLayout) => api.put<AppLayoutConfig>(`/superadmin/companies/${companyId}/app-layout/${target}`, layout),
  reset: (companyId: number, target: string) => api.delete<AppLayoutConfig>(`/superadmin/companies/${companyId}/app-layout/${target}`),
}

// ── Customer reviews after a lead is enrolled: admin's form, the one-time share link, the reviews table ──
export type ReviewQuestion = { key: string; type: 'rating' | 'text' | 'long_text' | 'choice' | 'yes_no'; label: string; required: boolean; scale?: 5 | 10; low_label?: string; high_label?: string; options?: string[] }
export type ReviewForm = { version: number; questions: ReviewQuestion[]; message_template: string; expiry_days: number }
export type ReviewLink = { id: number; status: 'sent' | 'opened' | 'submitted' | 'expired'; url: string; message: string; customer_phone: string | null; opened_at: string | null; submitted_at: string | null; expires_at: string | null }
export type ReviewRow = { id: number; customer_name: string | null; course: string | null; staff_id: number | null; staff: string | null; overall_rating: number | null; comment: string | null; submitted_at: string; answers: { label: string; type: string; scale: number | null; answer: string | number | null }[] }
export type ReviewStaffRow = { staff_id: number; name: string; sent: number; submitted: number; response_rate: number; avg_rating: number | null; low_count: number }
export type ReviewPending = { lead_id: number; customer_name: string | null; customer_phone: string | null; enrolled_at: string | null; staff: string | null; request_status: string | null }
export const reviewApi = {
  form:        () => api.get<{ form: ReviewForm; is_default: boolean }>('/reviews/form'),
  saveForm:    (d: Omit<ReviewForm, 'version'>) => api.put<{ version: number }>('/reviews/form', d),
  leadLink:    (leadId: number) => api.get<{ request: ReviewLink | null }>(`/reviews/leads/${leadId}/request`),
  makeLink:    (leadId: number, renew = false) => api.post<{ request: ReviewLink }>(`/reviews/leads/${leadId}/request`, null, { params: renew ? { renew: 1 } : {} }),
  list:        (params: Record<string, unknown>) => api.get<{ reviews: { data: ReviewRow[]; current_page: number; last_page: number; total: number; per_page: number }; stats: { count: number; avg_rating: number | null } }>('/reviews', { params }),
  summary:     () => api.get<{ staff: ReviewStaffRow[] }>('/reviews/summary'),
  notReviewed: () => api.get<{ leads: ReviewPending[] }>('/reviews/not-reviewed'),
}

export const serviceRequestApi = {
  catalog: () => api.get<{ data: import('@/lib/salesPricing').PricingData | null }>('/service-catalog'),
  mine:    () => api.get<{ requests: ServiceRequestRow[] }>('/service-requests'),
  send:    (d: Record<string, unknown>) => api.post<{ message: string; duplicate?: boolean }>('/service-requests', d),
  list:    (params: Record<string, unknown>) => api.get('/superadmin/service-requests', { params }),
  update:  (id: number, d: Record<string, unknown>) => api.put(`/superadmin/service-requests/${id}`, d),
  remove:  (id: number) => api.delete(`/superadmin/service-requests/${id}`),
}

// ── Accounts: what the sales team converted, and what customers still owe on it ─
export interface DueInstallment { seq: number; due_date: string; amount: number; balance: number; status: string; overdue: boolean; promised_on: string | null; last_followup_at: string | null }
export interface CustomerDue {
  lead_id: number; customer: string | null; phone: string | null; product: string | null; staff: string | null; enrolled_at: string | null; deal_value: number; plan_total: number; paid: number; balance: number
  overdue_amount: number; days_overdue: number; next_due: { date: string; amount: number; seq: number } | null; installments: DueInstallment[]; promised_on: string | null
  last_followup_at: string | null; next_followup_at: string | null; confirmation: 'pending' | 'approved' | 'rejected'
}
export interface LeadSaleRow {
  lead_id: number; customer: string | null; phone: string | null; product: string | null; staff_id: number | null; staff: string | null; enrolled_at: string | null; deal_value: number; lead_cost: number | null
  mode: 'full' | 'installment'; collected: number; balance: number; overdue: number; next_due: { date: string; amount: number; seq: number } | null; next_followup_at: string | null; last_followup_at: string | null
  confirmation: 'pending' | 'approved' | 'rejected'
}
export interface StaffSales { staff_id: number | null; staff: string; admissions: number; deal_value: number; collected: number; balance: number; overdue: number; pending: number; approved: number }
export const accountsLeadSalesApi = {
  report: (p?: { from?: string; to?: string; staff_id?: number; status?: string }) => api.get<{ from: string; to: string; totals: Record<string, number>; by_staff: StaffSales[]; data: LeadSaleRow[] }>('/accounts/lead-sales', { params: p }),
  dues: (p?: { view?: string; staff_id?: number }) => api.get<{ summary: Record<string, number>; view: string; data: CustomerDue[] }>('/accounts/customer-dues', { params: p }),
}

// ── Sales Tracker (CRM): monthly sales sheets built from an admin-chosen template ──
export type TrackerColumn = { key: string; label: string; type: string; options?: string[]; required?: boolean; total: 'none' | 'sum' | 'count' | 'avg'; dup_key: boolean; computed: boolean; preset: boolean }
export type TrackerTemplate = { id: number; name: string; industry: string | null; is_default: boolean; columns: TrackerColumn[] }
export type TrackerRow = {
  id: number; user_id: number | null; lead_id: number | null; origin: 'lead' | 'manual'; status: string; verification: 'pending' | 'verified' | 'rejected'
  verified_by: number | null; verification_note: string | null; duplicate_of: number | null; data: Record<string, any>
}
export type TrackerStaffTotals = {
  user_id: number; sales: number; collected: number; balance: number; total_due: number; incentive: number; target: number; achieved_pct: number
  remaining_target: number; converted: number; leads: number; pending_verification: number; rows: number
}
export type TrackerTotals = { grand: TrackerStaffTotals; per_staff: TrackerStaffTotals[]; columns: Record<string, number> }
export type TrackerSheet = { id: number; month: string; columns: TrackerColumn[]; google_url?: string | null; template_id?: number | null }
export type TrackerFilters = Partial<Record<'user_id' | 'status' | 'payment_method' | 'payment_type' | 'verification' | 'duplicates' | 'from' | 'to' | 'product' | 'q', string>>
export const salesTrackerApi = {
  catalogue: () => api.get<{ presets: TrackerColumn[]; industries: Record<string, { label: string; columns: TrackerColumn[] }> }>('/sales-tracker/catalogue'),
  templates: () => api.get<{ templates: TrackerTemplate[] }>('/sales-tracker/templates'),
  createTemplate: (b: any) => api.post<{ template: TrackerTemplate }>('/sales-tracker/templates', b),
  updateTemplate: (id: number, b: any) => api.put<{ template: TrackerTemplate }>(`/sales-tracker/templates/${id}`, b),
  deleteTemplate: (id: number) => api.delete(`/sales-tracker/templates/${id}`),
  makeDefault: (id: number) => api.post(`/sales-tracker/templates/${id}/default`),
  month: (m: string) => api.get<{ sheet: TrackerSheet; targets: Record<string, number>; staff: { id: number; name: string }[] }>(`/sales-tracker/months/${m}`),
  chooseTemplate: (m: string, template_id: number) => api.put<{ sheet: TrackerSheet }>(`/sales-tracker/months/${m}/template`, { template_id }),
  updateToLatest: (m: string) => api.post<{ sheet: TrackerSheet }>(`/sales-tracker/months/${m}/update-template`),
  setTarget: (m: string, userId: number, amount: number) => api.put(`/sales-tracker/months/${m}/targets/${userId}`, { amount }),
  entries: (m: string, p?: TrackerFilters) => api.get<{ sheet: TrackerSheet; entries: TrackerRow[]; totals: TrackerTotals; staff: Record<string, string> }>(`/sales-tracker/months/${m}/entries`, { params: p }),
  addEntry: (m: string, b: { data: Record<string, any>; user_id?: number | null; status?: string; allow_duplicate?: boolean }) => api.post<{ entry: TrackerRow; totals: TrackerTotals }>(`/sales-tracker/months/${m}/entries`, b),
  updateEntry: (id: number, b: { data?: Record<string, any>; status?: string; allow_duplicate?: boolean }) => api.put<{ entry: TrackerRow; totals: TrackerTotals }>(`/sales-tracker/entries/${id}`, b),
  deleteEntry: (id: number) => api.delete(`/sales-tracker/entries/${id}`),
  verify: (id: number, decision: 'verified' | 'rejected', note?: string) => api.post(`/sales-tracker/entries/${id}/verify`, { decision, note }),
  notDuplicate: (id: number) => api.post(`/sales-tracker/entries/${id}/not-duplicate`),
  google: () => api.get<{ available: boolean; connected: boolean; email: string | null; reason: string | null; enabled: boolean }>('/sales-tracker/google'),
  saveGoogle: (enabled: boolean) => api.put('/sales-tracker/google', { enabled }),
  resync: (m: string) => api.post<{ google_url: string | null }>(`/sales-tracker/months/${m}/resync`),
}
