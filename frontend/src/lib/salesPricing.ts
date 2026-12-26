// Teamzo sales price list: services, features, combos and the pricing rules.
// One source for the superadmin Pricing Calculator and Pricing Deck pages.
// Edit prices here. `yearly` = per-month rate on a yearly plan (billed once a year).

/** A service id. The built-in ones are crm, hrms, finance, wa_cloud, wa_chat, insta, widget, ai, ads, emi, chat — the superadmin can add more. */
export type ServiceId = string

export interface SalesService {
  id: ServiceId
  name: string
  /** List price per month (shown crossed out). */
  list: number
  /** Per-month rate on a yearly plan. */
  yearly: number
  included: string
  addon: string
  features: { name: string; desc: string }[]
}

export interface SalesCombo { id: string; name: string; bestFor: string; yearly: number; services: ServiceId[] }

/** GST added on top of every price. */
export const GST_RATE = 0.18
/** A monthly plan costs this much more than the yearly-plan rate. */
export const MONTHLY_MARKUP = 0.2

/** Bundle discount for a custom combo, by number of services picked (checked from the top). */
export const BUNDLE_TIERS: { min: number; discount: number; label: string }[] = [
  { min: 8, discount: 0.25, label: '8 or more' },
  { min: 5, discount: 0.2, label: '5–7 services' },
  { min: 3, discount: 0.15, label: '3–4 services' },
  { min: 2, discount: 0.1, label: '2 services' },
  { min: 1, discount: 0, label: '1 service' },
]

export const SERVICES: SalesService[] = [
  {
    "id": "crm",
    "name": "CRM",
    "list": 1599,
    "yearly": 1099,
    "included": "5 users, unlimited contacts and leads",
    "addon": "Extra user ₹199/month",
    "features": [
      {
        "name": "Leads – table and Kanban",
        "desc": "Every lead with stage, source and owner; drag between stages."
      },
      {
        "name": "Lead queues",
        "desc": "Unassigned, new, pending, today’s and missed follow-ups, each with a live count."
      },
      {
        "name": "To Review",
        "desc": "Unclear contacts are checked before they become leads; the reasons are counted."
      },
      {
        "name": "Review & Approvals",
        "desc": "Verify converted, closed and deleted leads; held contacts, follow-up cover and switch requests."
      },
      {
        "name": "Leads Settings",
        "desc": "Stages, priorities, categories, sources, action buttons, WhatsApp replies and ignored numbers."
      },
      {
        "name": "Lead sources & API",
        "desc": "WhatsApp, Instagram, website, Meta ads, CSV import or the API; export any list."
      },
      {
        "name": "Assignment rules",
        "desc": "New leads shared out automatically, with a live list of who can take the next one."
      },
      {
        "name": "Lead chat",
        "desc": "Chat inside the lead: files, voice notes, replies, reactions and WhatsApp labels."
      },
      {
        "name": "Enrolment & payment",
        "desc": "Product, value and lead cost; paid in full or in instalments."
      },
      {
        "name": "Follow-ups & Team Day",
        "desc": "My Day, reminders, team overview and end-of-day reports."
      },
      {
        "name": "Reports, segments & deals",
        "desc": "Lead reports and dashboard, smart segments and a deals pipeline."
      },
      {
        "name": "Catalog",
        "desc": "Products, courses or listings for staff and the AI agent."
      },
      {
        "name": "Lead roles & transfer history",
        "desc": "The original owner never changes. Follow-up staff, admission closer and payment receiver are kept apart, with a full journey on each lead."
      },
      {
        "name": "Leave cover & temporary assignment",
        "desc": "Cover a leave evenly or by workload, hand back automatically, by admin approval or keep, and optional owner approval. A Temporary assignments page lists what is pending, active and past."
      },
      {
        "name": "Admission split approval",
        "desc": "When several staff worked a lead, the admin splits target credit, points and commission between them, each to 100%, with notes and a kept history."
      }
    ]
  },
  {
    "id": "hrms",
    "name": "HRMS",
    "list": 1299,
    "yearly": 899,
    "included": "Up to 30 employees",
    "addon": "Extra employee ₹30/month",
    "features": [
      {
        "name": "Employee directory & staff setup",
        "desc": "Each person's details, shift, check-in method, salary and target."
      },
      {
        "name": "Attendance",
        "desc": "Clock in by GPS geofence or selfie; daily log and monthly register."
      },
      {
        "name": "Shifts & late marks",
        "desc": "Office hours, grace minutes, weekly off and overtime."
      },
      {
        "name": "Leave & comp-off",
        "desc": "Leave types, balances, holidays, leave calendar and comp-off claims."
      },
      {
        "name": "Approvals",
        "desc": "Leave, corrections, overtime, missed clock-outs and expense claims."
      },
      {
        "name": "Payroll & payslips",
        "desc": "Monthly payroll from attendance, leave, salary and claims; release payslips."
      },
      {
        "name": "Loans & advances",
        "desc": "Money lent to staff, taken back from salary."
      },
      {
        "name": "PF / ESI / PT",
        "desc": "Statutory deductions and report."
      },
      {
        "name": "Expense claims",
        "desc": "Staff claim costs with a receipt; approved claims go into pay."
      },
      {
        "name": "Onboarding & exits",
        "desc": "Joiner and leaver steps, with final settlement."
      },
      {
        "name": "Goals & reviews",
        "desc": "Set goals and run performance reviews."
      },
      {
        "name": "Self-service app",
        "desc": "Staff see their own attendance, leave, payslips and expenses on web and mobile."
      }
    ]
  },
  {
    "id": "finance",
    "name": "Finance",
    "list": 1599,
    "yearly": 1099,
    "included": "3 users, 1 company",
    "addon": "Extra user ₹149/month",
    "features": [
      {
        "name": "Quotations & invoices",
        "desc": "GST invoices, credit notes, customer advances and recurring invoices."
      },
      {
        "name": "Payment reminders",
        "desc": "Reminders for invoices falling due."
      },
      {
        "name": "Purchases",
        "desc": "Suppliers, purchase orders, bills, debit notes and expenses."
      },
      {
        "name": "Receipts & payments",
        "desc": "Receivables, payables, ageing, cheques / PDC and petty cash."
      },
      {
        "name": "Approvals",
        "desc": "Vouchers above a set amount wait for a second person."
      },
      {
        "name": "Bank import & reconciliation",
        "desc": "Import the bank statement and match entries."
      },
      {
        "name": "Accounting",
        "desc": "Vouchers, chart of accounts, adjusting entries, fixed assets, items and budgets."
      },
      {
        "name": "GST & TDS",
        "desc": "GSTR-1 and GSTR-3B figures, e-invoice data, TDS and a returns calendar."
      },
      {
        "name": "Reports",
        "desc": "Profit and loss, balance sheet, trial balance and cash flow."
      },
      {
        "name": "Payroll books",
        "desc": "Post and pay each month's salaries after HR releases them."
      },
      {
        "name": "Export to Excel / Tally",
        "desc": "A workbook or Tally XML for your accountant."
      },
      {
        "name": "Year end",
        "desc": "Opening balances, financial year close and profit carried forward."
      }
    ]
  },
  {
    "id": "wa_cloud",
    "name": "WhatsApp Cloud API",
    "list": 1299,
    "yearly": 899,
    "included": "1 official number, 5 agents",
    "addon": "Extra number ₹699/month; Meta message charges at cost",
    "features": [
      {
        "name": "Official WhatsApp number",
        "desc": "Business number through Meta's official API."
      },
      {
        "name": "Templates",
        "desc": "Create templates and send them to Meta for approval."
      },
      {
        "name": "Campaigns",
        "desc": "Send approved templates to labels or segments, with a test first."
      },
      {
        "name": "Shared inbox",
        "desc": "The whole team replies from one number."
      },
      {
        "name": "Flow Builder",
        "desc": "Menu chatbots with lists, buttons and text."
      },
      {
        "name": "Survey forms",
        "desc": "Questions the bot asks one by one; answers are saved."
      },
      {
        "name": "Agent automations",
        "desc": "Auto-replies, trigger rules and the hours when AI may answer."
      },
      {
        "name": "CRM sync",
        "desc": "Every chatter becomes a contact; leads created automatically."
      },
      {
        "name": "Analytics & message logs",
        "desc": "Inbox speed, campaign results and every message sent."
      },
      {
        "name": "API & webhooks",
        "desc": "Send messages from your own software."
      }
    ]
  },
  {
    "id": "wa_chat",
    "name": "WhatsApp Business (WA Chat)",
    "list": 1299,
    "yearly": 699,
    "included": "1 linked number (QR), unlimited agents",
    "addon": "Extra number ₹499/month",
    "features": [
      {
        "name": "Link your WhatsApp by QR",
        "desc": "Use your existing WhatsApp numbers inside Teamzo."
      },
      {
        "name": "Shared chats",
        "desc": "The team works the same chats from the portal."
      },
      {
        "name": "Bulk campaigns",
        "desc": "Send to contacts, groups, CSV lists or CRM labels, paced to lower the risk of a block."
      },
      {
        "name": "Templates & media library",
        "desc": "Saved messages and files, no Meta approval needed."
      },
      {
        "name": "Auto-replies & AI schedule",
        "desc": "Rules and AI replies per number."
      },
      {
        "name": "CRM sync",
        "desc": "Chatters saved as contacts and leads."
      },
      {
        "name": "Data export",
        "desc": "Chats, contacts, groups and labels to CSV."
      },
      {
        "name": "Inbox analytics & audit log",
        "desc": "Reply speed and who did what."
      }
    ]
  },
  {
    "id": "insta",
    "name": "Instagram & Messenger",
    "list": 499,
    "yearly": 299,
    "included": "1 Instagram account + 1 Facebook page",
    "addon": "Extra account or page ₹199/month",
    "features": [
      {
        "name": "DM inbox",
        "desc": "Instagram and Facebook page messages in one place."
      },
      {
        "name": "Auto-DM",
        "desc": "Reply to DMs and keywords automatically."
      },
      {
        "name": "Comment replies",
        "desc": "Answer comments on posts and move people to DM."
      },
      {
        "name": "Flows & rules",
        "desc": "Menu flows and auto-DM rules for each account."
      },
      {
        "name": "Leads",
        "desc": "People who message become leads in the CRM."
      },
      {
        "name": "Insights",
        "desc": "Reach and results for your account."
      }
    ]
  },
  {
    "id": "widget",
    "name": "Website Widget",
    "list": 299,
    "yearly": 99,
    "included": "1 website",
    "addon": "Extra website ₹49/month",
    "features": [
      {
        "name": "Chat box on your website",
        "desc": "Visitors chat with you from any page."
      },
      {
        "name": "Visitors become leads",
        "desc": "Contact and lead saved in the CRM."
      },
      {
        "name": "Bot or AI replies",
        "desc": "Answer common questions automatically."
      },
      {
        "name": "Website chat report",
        "desc": "Chats and leads from the website."
      }
    ]
  },
  {
    "id": "ai",
    "name": "AI Agents",
    "list": 1199,
    "yearly": 699,
    "included": "1,000 AI replies a month",
    "addon": "Extra 1,000 replies ₹399",
    "features": [
      {
        "name": "Knowledge base",
        "desc": "Teach the AI your answers, documents and FAQs."
      },
      {
        "name": "Catalog",
        "desc": "Suggests products, courses or listings from the Sales catalog."
      },
      {
        "name": "Agents & playbook",
        "desc": "Set how each agent talks and when it hands over."
      },
      {
        "name": "Pipelines",
        "desc": "Steps the AI follows to qualify a lead."
      },
      {
        "name": "Lead intelligence",
        "desc": "Spots hot leads and alerts your team."
      },
      {
        "name": "Chat tester & logs",
        "desc": "Try the agent before going live; see every reply."
      },
      {
        "name": "Works on every channel",
        "desc": "WhatsApp, Instagram, Messenger and website."
      }
    ]
  },
  {
    "id": "ads",
    "name": "Meta Ads",
    "list": 1199,
    "yearly": 799,
    "included": "1 ad account",
    "addon": "Extra ad account ₹399/month; ad spend paid to Meta",
    "features": [
      {
        "name": "Ad accounts",
        "desc": "Connect your own Meta ad account."
      },
      {
        "name": "Campaigns & audiences",
        "desc": "Create and track campaigns and audience sets."
      },
      {
        "name": "Lead ads",
        "desc": "Instant-form leads go straight into the CRM and get assigned."
      },
      {
        "name": "Creative studio & media",
        "desc": "Make and store ad creatives."
      },
      {
        "name": "Ads insights",
        "desc": "Spend, reach and results."
      }
    ]
  },
  {
    "id": "emi",
    "name": "Payment Installments & Incentives",
    "list": 999,
    "yearly": 499,
    "included": "Unlimited plans and rules",
    "addon": "Works with CRM",
    "features": [
      {
        "name": "Instalment plans",
        "desc": "Made when a lead is enrolled on instalments, with due dates."
      },
      {
        "name": "Overdue & promises",
        "desc": "Who is overdue, who promised to pay, and who is following up."
      },
      {
        "name": "Reminders",
        "desc": "Instalment reminder rules."
      },
      {
        "name": "Sales & targets",
        "desc": "Record sales against each person's monthly target."
      },
      {
        "name": "Incentive rules",
        "desc": "Percentage or fixed incentive per product, course or service."
      },
      {
        "name": "Earnings into payroll",
        "desc": "Approved incentives are added to the next pay."
      },
      {
        "name": "Points, commission or both",
        "desc": "Choose the mode; switching never changes what was already calculated. Every change is saved as a new policy version."
      },
      {
        "name": "Fair credit by contribution",
        "desc": "Default 60 / 20 / 20 between owner, follow-up staff and closer, set by the company and saved per admission."
      },
      {
        "name": "Commission on money collected",
        "desc": "Per instalment, on fee, or fixed; course-wise and staff-wise rules; refunds and cancelled payments are reversed."
      },
      {
        "name": "Ledger, payouts & leaderboard",
        "desc": "Pending, earned, approved and paid for every staff member, payouts with authorization, a leaderboard and each person's own dashboard."
      },
      {
        "name": "Twelve admin reports",
        "desc": "Staff, course, instalment, attribution, ownership, payout, refund and audit reports, filtered and exported to CSV or Excel."
      }
    ]
  },
  {
    "id": "chat",
    "name": "Team Chat",
    "list": 399,
    "yearly": 99,
    "included": "Up to 25 users",
    "addon": "Extra 25 users ₹99/month",
    "features": [
      {
        "name": "One-to-one & group chat",
        "desc": "Internal chat, separate from customer chats."
      },
      {
        "name": "Mentions & unread",
        "desc": "See where you were mentioned."
      }
    ]
  }
]

export const COMBOS: SalesCombo[] = [
  {
    "id": "small-business-starter",
    "name": "Small Business Starter",
    "bestFor": "Shops and small offices getting started",
    "yearly": 1499,
    "services": [
      "crm",
      "wa_chat",
      "widget",
      "chat"
    ]
  },
  {
    "id": "sales-growth",
    "name": "Sales Growth",
    "bestFor": "Sales teams selling on WhatsApp and Instagram",
    "yearly": 2299,
    "services": [
      "crm",
      "wa_cloud",
      "insta",
      "widget",
      "emi",
      "chat"
    ]
  },
  {
    "id": "one-inbox",
    "name": "One Inbox",
    "bestFor": "Every customer chat in one place, with AI",
    "yearly": 2099,
    "services": [
      "wa_cloud",
      "wa_chat",
      "insta",
      "widget",
      "ai",
      "chat"
    ]
  },
  {
    "id": "team-payroll",
    "name": "Team & Payroll",
    "bestFor": "HR and accounts together",
    "yearly": 1999,
    "services": [
      "hrms",
      "finance",
      "emi",
      "chat"
    ]
  },
  {
    "id": "lead-to-cash",
    "name": "Lead-to-Cash",
    "bestFor": "From first enquiry to money in the bank",
    "yearly": 3299,
    "services": [
      "crm",
      "wa_cloud",
      "ai",
      "emi",
      "finance",
      "chat"
    ]
  },
  {
    "id": "marketing-pro",
    "name": "Marketing Pro",
    "bestFor": "Ads, campaigns and bots feeding the CRM",
    "yearly": 3499,
    "services": [
      "crm",
      "wa_cloud",
      "wa_chat",
      "insta",
      "widget",
      "ai",
      "ads",
      "chat"
    ]
  },
  {
    "id": "full-teamzo",
    "name": "Full Teamzo",
    "bestFor": "Everything, for growing companies",
    "yearly": 4999,
    "services": [
      "crm",
      "hrms",
      "finance",
      "wa_cloud",
      "wa_chat",
      "insta",
      "widget",
      "ai",
      "ads",
      "emi",
      "chat"
    ]
  }
]

/** Sections every plan gets, whatever is bought (not sold separately). */
export const INCLUDED_IN_EVERY_PLAN: { name: string; desc: string }[] = [
  {
    "name": "Dashboard & home",
    "desc": "Today’s numbers, alerts and shortcuts."
  },
  {
    "name": "Contacts & labels",
    "desc": "One customer list shared by every service."
  },
  {
    "name": "Calendar, tasks & notes",
    "desc": "Bookings, to-dos and sticky notes."
  },
  {
    "name": "Notifications & search",
    "desc": "Alerts for new work; find any lead or contact."
  },
  {
    "name": "Users, roles & access",
    "desc": "Add staff and choose what each person sees."
  },
  {
    "name": "Company settings",
    "desc": "Profile, branches, departments and preferences."
  },
  {
    "name": "Web and mobile app",
    "desc": "Use Teamzo on a computer or phone."
  },
  {
    "name": "Help & Ask in portal",
    "desc": "Setup guide and plain-word questions."
  }
]

export const ADD_ONS: { name: string; price: string }[] = [
  { name: 'Extra CRM user', price: '₹199 /month' },
  { name: 'Extra employee in HRMS (above 30)', price: '₹30 /month' },
  { name: 'Extra Finance user', price: '₹149 /month' },
  { name: 'Extra WhatsApp Cloud API number', price: '₹699 /month' },
  { name: 'Extra linked WhatsApp number', price: '₹499 /month' },
  { name: 'Extra Instagram account or Facebook page', price: '₹199 /month' },
  { name: 'Extra website for the widget', price: '₹49 /month' },
  { name: 'Extra 1,000 AI replies', price: '₹399' },
  { name: 'Extra Meta ad account', price: '₹399 /month' },
  { name: 'Extra 25 Team Chat users', price: '₹99 /month' },
  { name: 'WhatsApp message charges and ad spend', price: 'Paid to Meta, at cost' },
]

export interface PricingData { services: SalesService[]; combos: SalesCombo[]; add_ons: { name: string; price: string }[]; included: { name: string; desc: string }[] }

const clone = <T,>(v: T): T => JSON.parse(JSON.stringify(v))
const BUILT_IN: PricingData = clone({ services: SERVICES, combos: COMBOS, add_ons: ADD_ONS, included: INCLUDED_IN_EVERY_PLAN })

/** The price list written in this file. */
export const builtInPricing = (): PricingData => clone(BUILT_IN)

/** Swap the live price list (null = the built-in one). The lists are changed in place, so every page that reads them sees the new prices on its next render. */
export function applyPricing(data: Partial<PricingData> | null): void {
  const d = { ...clone(BUILT_IN), ...(data ? clone(data) : {}) } as PricingData
  SERVICES.splice(0, SERVICES.length, ...d.services)
  COMBOS.splice(0, COMBOS.length, ...d.combos)
  ADD_ONS.splice(0, ADD_ONS.length, ...(d.add_ons ?? []))
  INCLUDED_IN_EVERY_PLAN.splice(0, INCLUDED_IN_EVERY_PLAN.length, ...(d.included ?? []))
}

export const serviceById = (id: ServiceId): SalesService => SERVICES.find(s => s.id === id) ?? ({ id, name: id, list: 0, yearly: 0, included: '', addon: '', features: [] } as SalesService)

/** Monthly-plan price from a yearly-plan rate: +20%, rounded to end in 49/99, at least ₹30 more. */
export const monthlyFromYearly = (yearly: number) =>
  Math.max(Math.round((yearly * (1 + MONTHLY_MARKUP)) / 50) * 50 - 1, yearly + 30)

export const withGst = (n: number) => Math.round(n * (1 + GST_RATE))

export const bundleDiscount = (count: number) => BUNDLE_TIERS.find(t => count >= t.min)?.discount ?? 0

export const inr = (n: number) => '₹' + Math.round(n).toLocaleString('en-IN')

export interface CustomQuote {
  count: number
  discount: number
  separateYearly: number
  separateMonthly: number
  yearly: number
  monthly: number
  yearTotalYearly: number
  yearTotalMonthly: number
  yearTotalYearlyGst: number
  yearTotalMonthlyGst: number
  yearlySaving: number
}

/** Custom combo: sum of the picked services × (1 − bundle discount), for each plan. */
export function quoteCustom(ids: ServiceId[]): CustomQuote {
  const picked = SERVICES.filter(s => ids.includes(s.id))
  const count = picked.length
  const discount = bundleDiscount(count)
  const separateYearly = picked.reduce((a, s) => a + s.yearly, 0)
  const separateMonthly = picked.reduce((a, s) => a + monthlyFromYearly(s.yearly), 0)
  const yearly = Math.round(separateYearly * (1 - discount))
  const monthly = Math.round(separateMonthly * (1 - discount))
  const yearTotalYearly = yearly * 12
  const yearTotalMonthly = monthly * 12
  const yearTotalYearlyGst = withGst(yearTotalYearly)
  const yearTotalMonthlyGst = withGst(yearTotalMonthly)
  return { count, discount, separateYearly, separateMonthly, yearly, monthly, yearTotalYearly, yearTotalMonthly,
    yearTotalYearlyGst, yearTotalMonthlyGst, yearlySaving: yearTotalMonthlyGst - yearTotalYearlyGst }
}

/** A ready-made combo's numbers. */
export function quoteCombo(c: SalesCombo) {
  const separate = c.services.reduce((a, id) => a + serviceById(id).yearly, 0)
  return { separate, saving: 1 - c.yearly / separate, monthly: monthlyFromYearly(c.yearly), yearTotal: c.yearly * 12 }
}
