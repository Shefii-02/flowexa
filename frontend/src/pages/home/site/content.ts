// All words shown on the public home page live here, so copy can change without touching the layout.
export type Team = 'sales' | 'marketing' | 'hr' | 'accounts' | 'admin'

export interface Step { team: Team; title: string; text: string; points: string[]; bubble: string }

/** The working day: one step per app screen (same order as MOBILE and DESKTOP in screens.tsx). */
export const STEPS: Step[] = [
  { team: 'sales', title: 'Start the day with a plan', bubble: 'Good morning, Anu',
    text: 'Anu opens Teamzo and sees her target, new leads and missed follow-ups before anything else.',
    points: ['Sales target with what is left', 'Hot leads and missed follow-ups up front', 'Each team gets its own home'] },
  { team: 'hr', title: 'Clock in from the phone', bubble: 'Clocked in at 9:04',
    text: 'A selfie and the office location confirm who is in. HR sees it on the web at the same moment.',
    points: ['Selfie and office radius check', 'Breaks, late minutes and leave', 'Monthly register ready for payroll'] },
  { team: 'marketing', title: 'Answer every chat in one inbox', bubble: '5 chats waiting',
    text: 'WhatsApp, Instagram, Messenger and website chats wait in one list, so nobody has to swap phones.',
    points: ['Assign a chat or claim it', 'Labels, notes and quick replies', 'Photos, files and voice notes'] },
  { team: 'sales', title: 'Move the lead forward', bubble: 'Call Anita at 5 pm',
    text: 'Every call, message and note stays on the lead. The next follow-up is always written down.',
    points: ['Call or chat from the lead', 'Follow-up with date and note', 'Drag deals across the pipeline on desktop'] },
  { team: 'admin', title: 'Let the AI agent take the first question', bubble: 'AI answered 34 chats',
    text: 'It answers from your own knowledge base and hands the chat to a person when the customer asks.',
    points: ['Answers from your knowledge base', 'Creates leads from conversations', 'Hands off to your staff'] },
  { team: 'accounts', title: 'Collect in instalments', bubble: '₹4,000 received',
    text: 'Split a deal into parts. Teamzo tracks what is paid, what is due and who should follow up.',
    points: ['Paid, due and overdue at a glance', 'Follow-up date for each instalment', 'Incentives linked to collections'] },
  { team: 'hr', title: 'Close the month with payday', bubble: 'Payslip released',
    text: 'Attendance, incentives and deductions meet in one payroll run. Staff get the payslip on their phone.',
    points: ['Payroll from real attendance', 'Accounts and HR check the same run', 'Payslips to download in the app'] },
]

export interface FlowNode { team: Team; name: string; does: string; bubble: string }

/** Powerful workflows: what happens after one comment. */
export const FLOW: FlowNode[] = [
  { team: 'marketing', name: 'Comment or message arrives', does: 'Someone writes “price pls” on your post.', bubble: 'New comment' },
  { team: 'marketing', name: 'Keyword & post matched', does: 'Teamzo finds the keyword on the post you picked.', bubble: 'Keyword: price' },
  { team: 'marketing', name: 'Public reply + first DM', does: 'It answers in public and opens a private chat.', bubble: 'DM sent' },
  { team: 'marketing', name: 'Follow check', does: 'It checks that they follow you before the link goes out.', bubble: 'They follow you' },
  { team: 'marketing', name: 'Email captured', does: 'The address is saved on the customer’s record.', bubble: 'Email saved' },
  { team: 'sales', name: 'Lead created in CRM', does: 'Anu gets the lead with the full chat attached.', bubble: 'New lead for Anu' },
  { team: 'sales', name: 'Timed follow-up', does: 'If they go quiet, Teamzo writes again on your schedule.', bubble: 'Follow-up sent' },
]

export const APPS: { name: string; does: string; color: string }[] = [
  { name: 'WhatsApp', does: 'Chats and campaigns', color: '#8fdcc0' },
  { name: 'Instagram', does: 'Comments and DMs', color: '#ffa9c0' },
  { name: 'Messenger', does: 'Facebook Page messages', color: '#9ccbff' },
  { name: 'Google Sheets', does: 'New leads as rows', color: '#bdebdd' },
  { name: 'Calendar', does: 'Bookings and visits', color: '#ffe08a' },
  { name: 'Email', does: 'Sent from your own address', color: '#ffb27a' },
  { name: 'Meta Ads', does: 'Leads from your ads', color: '#c9c4fb' },
  { name: 'Drive', does: 'Files and media', color: '#ffd3b3' },
]

export const FAQS: [string, string][] = [
  ['Do I need my own WhatsApp Business API access?', 'Teamzo connects to the WhatsApp Business Platform through Meta. You bring a verified Meta Business account and a phone number; we walk you through the connection and keep your tokens encrypted.'],
  ['Which Instagram accounts can I connect?', 'Instagram Business or Creator accounts. Personal accounts can’t be used for automation. While a Meta app is in development mode, only accounts with a role on the app can trigger automations.'],
  ['How are messages billed?', 'Plans cover the platform. WhatsApp messages run on a prepaid wallet, debited as campaigns and conversations send. Meta ad spend is billed by Meta to your own ad account.'],
  ['What happens if I send more DMs than Instagram allows?', 'Extra messages are queued, not dropped, and are sent oldest-first as soon as the limit frees up. Comment-based DMs must go out within 7 days of the comment.'],
  ['Can several teammates work one number?', 'Yes. Conversations are assigned to people or round-robined across a team, with notes, labels and a full history on every contact.'],
  ['Is each company’s data separated?', 'Every company runs in an isolated tenant. Staff only see their own company’s contacts, chats and campaigns.'],
  ['Is there a free trial?', 'Every new account starts with a 14-day trial and 1,000 free messages. No card is needed to begin.'],
]
