/** Sample commands for the MCP guide and the Features page. `tool` is the connector tool Claude will call; people never type it. */
export interface GuideCommand { say: string; tool: string; note?: string }
export interface GuideSection { id: string; icon: string; title: string; needs: string; intro: string; steps?: string[]; columns?: string; commands: GuideCommand[] }

export const GUIDE_SECTIONS: GuideSection[] = [
  { id: 'start', icon: '🚀', title: 'Getting started', needs: 'Any connected person', intro: 'Ask what the connection can do before anything else. Claude only offers what your role, your plan and the switches on the Features page allow.',
    commands: [
      { say: 'Who am I in Teamzo and what can you do for me here?', tool: 'whoami' },
      { say: "Give me this week's dashboard summary.", tool: 'get_dashboard_summary' },
    ] },
  { id: 'leads', icon: '🎯', title: 'Leads', needs: 'Leads: view / manage', intro: 'Find, create and move leads. "Assign" is company-wide, so only owners, admins and people who can see every lead may do it.',
    commands: [
      { say: "Show today's new leads from WA Chat that are still unassigned.", tool: 'search_leads' },
      { say: 'Open lead 482 and summarise what happened so far.', tool: 'get_lead' },
      { say: 'Create a lead for Rahul, 9847012345, interested in the Python course.', tool: 'create_lead' },
      { say: 'Move lead 482 to Follow-up.', tool: 'update_lead_stage' },
      { say: 'Mark lead 482 as lost because the fee was too high.', tool: 'update_lead_stage', note: 'Closing or reopening a lead needs a reason.' },
      { say: 'Assign lead 482 to Priya.', tool: 'assign_lead' },
      { say: 'Add a note to lead 482: called, will decide by Friday.', tool: 'add_lead_note' },
    ] },
  { id: 'crm', icon: '🗂️', title: 'Contacts & deals', needs: 'CRM: view / manage', intro: 'Look people up, add contacts and move deals through your pipeline.',
    commands: [
      { say: 'Find the contact with phone 9847012345.', tool: 'search_contacts' },
      { say: 'Show everything we know about contact 120.', tool: 'get_contact' },
      { say: 'Add a contact: Meera, 9895012345, from the website.', tool: 'create_contact' },
      { say: 'List open deals worth more than 50,000.', tool: 'list_deals' },
      { say: 'Move deal 31 to the Proposal stage.', tool: 'move_deal_stage' },
    ] },
  { id: 'tasks', icon: '✅', title: 'Tasks & calendar', needs: 'Tasks: view / manage', intro: 'Keep follow-ups and meetings in order.',
    commands: [
      { say: 'What tasks are due today?', tool: 'list_tasks' },
      { say: 'Create a task "Call Rahul about the fee" for tomorrow 11 AM.', tool: 'create_task' },
      { say: 'Mark task 55 as done.', tool: 'complete_task' },
      { say: 'What is on my calendar tomorrow?', tool: 'list_events' },
      { say: 'Book a meeting "Demo for Meera" on Friday at 4 PM.', tool: 'create_event' },
    ] },
  { id: 'wa-numbers', icon: '📱', title: 'WA Chat: numbers & status', needs: 'WA Chat: sessions view / manage', intro: 'Check which WhatsApp numbers are connected, and bring a disconnected one back.',
    commands: [
      { say: 'List my WhatsApp numbers and tell me which are disconnected.', tool: 'list_sessions' },
      { say: 'Reconnect the Support line number.', tool: 'reconnect_session', note: 'Starts the number; it never logs it out.' },
      { say: 'Give me the QR to link the Sales line again.', tool: 'get_session_qr', note: 'Anyone with the QR can link the number. Only share it with the phone\'s owner.' },
    ] },
  { id: 'wa-messages', icon: '💬', title: 'WA Chat: messages & media', needs: 'WA Chat: chats view / manage · Send permission to send', intro: 'Read chats and send text, images, PDFs, voice notes or documents. Sending needs the "Send" permission when you connect.',
    commands: [
      { say: 'Show unread WhatsApp conversations on the Sales line.', tool: 'list_conversations' },
      { say: 'Read the last 20 messages with Asha.', tool: 'get_conversation_messages' },
      { say: 'Reply to Asha: "Thanks, the fee is 18,000 and the batch starts Monday."', tool: 'send_whatsapp_message' },
      { say: 'Send this brochure PDF to 9847012345: https://example.com/brochure.pdf', tool: 'send_whatsapp_media', note: 'Public https link, up to 16 MB. Images, video, audio / voice notes and documents work.' },
      { say: 'Mark my conversation with Asha as read.', tool: 'mark_conversation_read' },
      { say: 'Route my chat with Asha to Priya.', tool: 'assign_conversation', note: 'Assigns the customer\'s open lead. Owners, admins and people who see every lead only.' },
    ] },
  { id: 'wa-groups', icon: '👥', title: 'WA Chat: groups', needs: 'WA Chat: chats view / manage · your number must be a group admin', intro: 'Inspect groups and fix a group invite link that says "can\'t join".',
    commands: [
      { say: 'List the WhatsApp groups on the Sales line.', tool: 'list_groups' },
      { say: 'Who is in the "Pachavellam Malayalam 2" group and who are the admins?', tool: 'get_group' },
      { say: 'People cannot join "Pachavellam Malayalam 2". Reset its invite link and give me the new one.', tool: 'group_invite_link', note: 'Resetting kills the old link.' },
      { say: 'Change that group\'s description to: Weekly class updates only.', tool: 'set_group_description' },
    ] },
  { id: 'wa-api', icon: '🔌', title: 'WA Chat: API service', needs: 'WA Chat: API keys view / manage', intro: 'Check and control the OTP, Utility and Invoice Share APIs. The API token and signing secret are never shown here.',
    commands: [
      { say: 'Is my WhatsApp API service on, and what is my wallet balance?', tool: 'get_api_service_status' },
      { say: 'List my Auth OTP APIs and how many each sent in the last 30 days.', tool: 'list_api_configs' },
      { say: 'Show the API logs from today and any failures.', tool: 'get_api_service_logs' },
      { say: 'Limit the API to 60 requests per minute and allow only IP 203.0.113.0/24.', tool: 'update_api_service_settings' },
      { say: 'Send a test OTP to 9847012345.', tool: 'test_api_send', note: 'Sends a real message and costs wallet credits. The OTP code is not shown.' },
      { say: 'Show my past data exports.', tool: 'list_export_history' },
    ] },
  { id: 'wa-insights', icon: '📈', title: 'WA Chat: analytics & audit log', needs: 'WA Chat: chats view (analytics) · sessions view (audit log)', intro: 'Ask questions about activity and problems instead of opening the pages.',
    commands: [
      { say: 'How many WhatsApp messages did we send and receive today? Which number is busiest?', tool: 'get_inbox_analytics' },
      { say: 'What are our busiest hours?', tool: 'get_inbox_analytics' },
      { say: 'Any errors on my WhatsApp numbers today? Why did the Support line disconnect?', tool: 'get_wa_chat_audit_log' },
    ] },
  { id: 'wa-export', icon: '📤', title: 'WA Chat: data export', needs: 'Reports: manage (the same permission as the Data Export page) · your AI connection must allow changes', intro: 'Export chats, contacts, groups, one label or one group as a CSV, then ask for the download link. One export runs at a time per company.',
    steps: [
      'Say "Export my chats". Claude lists your WhatsApp numbers first and asks which to export.',
      'Reply with one number ("Sales line") or several ("Sales line and Support line", or "all"). Several numbers go into one combined file.',
      'Claude starts the export. Hidden chats (the ones that show a long id ending in @lid instead of a phone number) are looked up live, so you get their real numbers. Say "without looking up hidden numbers" to skip that.',
      'For a label export, ask "List the labels on the Sales line" first. Labels exist only on WhatsApp Business accounts. For one group, ask "List the groups on the Sales line".',
      'Wait a minute, then ask "Is my export finished?". Claude checks the export history.',
      'When it says done, ask "Give me the download link for that export". The file has customer phone numbers, so share the link only with people who may see them.',
    ],
    columns: 'Chats file columns: session, chat_id, name, type (person / group / other), number_status (visible = a normal number; resolved = a hidden chat whose real number was found; hidden = real number not available), real_number (digits with country code), hidden_id (the @lid id, kept separate), unreadCount, lastMessage.',
    commands: [
      { say: 'Export my chats.', tool: 'export_wa_data', note: 'Claude lists your numbers and asks which one or several to use.' },
      { say: 'Export all chats of the Sales line and the Support line, with real numbers for the hidden ones.', tool: 'export_wa_data' },
      { say: 'Export the contacts of the Sales line.', tool: 'export_wa_data' },
      { say: 'Export all groups of the Sales line.', tool: 'export_wa_data' },
      { say: 'Export every member of every group on the Sales line.', tool: 'export_wa_data', note: 'One row per member, so it can be large and slow.' },
      { say: 'Export all chats that have the label "Paid" on the Sales line.', tool: 'export_wa_data', note: 'Claude first looks the label up with list_labels.' },
      { say: 'Export the members of the "Pachavellam Malayalam 2" group.', tool: 'export_wa_data' },
      { say: 'List the labels on the Sales line.', tool: 'list_labels' },
      { say: 'Is my last export finished? Show my export history.', tool: 'list_export_history' },
      { say: 'Give me the download link for export 42.', tool: 'get_export_file' },
    ] },
  { id: 'campaigns', icon: '📢', title: 'Campaigns', needs: 'WA Cloud: campaigns view', intro: 'See how your WhatsApp campaigns performed.',
    commands: [
      { say: 'List my campaigns from this month.', tool: 'list_campaigns' },
      { say: 'How did the December offer campaign do? Delivered, read and replies.', tool: 'get_campaign_stats' },
    ] },
  { id: 'hr', icon: '👥', title: 'HR', needs: 'HR: view', intro: 'Quick checks on attendance and leave.',
    commands: [
      { say: 'Who is absent or late today?', tool: 'get_attendance_today' },
      { say: 'Show pending leave requests.', tool: 'list_leave_requests' },
    ] },
  { id: 'meta', icon: '📣', title: 'Meta Ads', needs: 'Meta Ads: view / manage', intro: 'Review and run your Facebook and Instagram ads.',
    commands: [
      { say: 'List my ad accounts and active campaigns.', tool: 'list_meta_campaigns' },
      { say: 'How did the "Python course" campaign do this week? Spend, leads and cost per lead.', tool: 'get_campaign_insights' },
      { say: 'Pause the "Python course" campaign.', tool: 'set_meta_campaign_status' },
      { say: 'Plan a lead campaign for the new batch with a 20,000 budget.', tool: 'plan_campaign_with_ai' },
      { say: 'Show the latest leads from my lead ad forms.', tool: 'list_recent_leads' },
    ] },
]

/** First sample command written for a tool, or undefined. */
export function exampleFor(tool: string): string | undefined {
  for (const s of GUIDE_SECTIONS) { const c = s.commands.find(c => c.tool === tool); if (c) return c.say }
  return undefined
}
