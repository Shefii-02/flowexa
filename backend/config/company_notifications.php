<?php

/**
 * Company-wide notifications whose audience the company admin chooses (Settings → Push → "Who gets which notification").
 * type => [service, label, description]. A type listed here reaches ONLY the staff ticked for it (push + bell); until an admin ticks
 * someone it goes to the people who can manage company settings — never to the whole team.
 */
return [
    'types' => [
        'template_status'     => ['WhatsApp Cloud', 'Template approved / rejected', 'Meta reviewed a message template (approved, rejected, flagged, paused).'],
        'template_quality'    => ['WhatsApp Cloud', 'Template quality alert',       'A template\'s quality dropped to yellow / red.'],
        'wa_session_inactive' => ['WhatsApp',       'WhatsApp number disconnected',  'A connected WhatsApp number went offline.'],
        'wa_session_restored' => ['WhatsApp',       'WhatsApp number reconnected',   'A disconnected WhatsApp number is back.'],
        'campaign_complete'   => ['Campaigns',      'Campaign finished',             'A campaign finished sending (with its delivery rate).'],
        'low_balance'         => ['Billing',        'Low wallet balance',            'The message wallet is running low.'],
        'new_lead'            => ['Leads',          'New lead from WhatsApp',        'A new lead came in through a flow.'],
        'lead_stage_change'   => ['Leads',          'Lead stage changed',            'Any lead moved to another stage.'],
    ],
];
