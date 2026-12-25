<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    // chat-server (realtime staff sockets, team chat, website live chat) — InternalController authenticates with a
    // shared secret, not a per-company key. Must match INTERNAL_API_KEY in chat-server's own .env exactly.
    'chat' => [
        'url' => env('CHAT_SERVICE_URL', 'http://localhost:3005'),
        // Browser-reachable URL of the same service — used by the embeddable website-chat widget to open its
        // realtime socket. Leave empty to keep the widget on (adaptive) polling only.
        'public_url' => env('CHAT_PUBLIC_URL', ''),
    ],
    'internal' => [
        'key' => env('INTERNAL_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    'whatsapp' => [
        'verify_token' => env('WHATSAPP_VERIFY_TOKEN', 'your_webhook_verify_token'),
        'api_version'  => env('WHATSAPP_API_VERSION', 'v21.0'),
    ],
    'razorpay' => [
        'key'            => env('RAZORPAY_KEY'),
        'secret'         => env('RAZORPAY_SECRET'),
        'webhook_secret' => env('RAZORPAY_WEBHOOK_SECRET'),
    ],

    // The Baileys button gateway (button-gateway/ in this repo): sends real button / list messages from a normal WhatsApp number.
    'baileys_gateway' => [
        'url'            => env('BAILEYS_GATEWAY_URL', 'http://127.0.0.1:3100'),
        'key'            => env('BAILEYS_GATEWAY_KEY'),
        'webhook_secret' => env('BAILEYS_GATEWAY_WEBHOOK_SECRET'),
    ],

    'firebase' => [
        'project_id'       => env('FIREBASE_PROJECT_ID'),
        'credentials_path' => env('FIREBASE_CREDENTIALS_PATH'),
    ],

    // The wa-chat engine is open-wa, not "WAHA" — its REST API is
    // POST {origin}/api/sessions/{sessionId}/messages/send-{type}, authenticated per-company via
    // Company.wa_chat_token (X-API-Key), not a single shared key. The frontend already talks to
    // this same origin correctly (see frontend/.env's VITE_WA_CHAT_API_URL) — this is that same
    // origin, for the backend's own direct calls (OpenWaMessageService, used by
    // ProcessMessageSenderJob). Several other files (WahaSessionController, WaOtpServiceController,
    // WaOtpPublicController, SendAutomationMessage, WaExportController) still call a
    // config('services.waha...') that was never defined anywhere and use a single global
    // WAHA_API_KEY that doesn't match this per-company-token model — they need the same fix if
    // those features are also failing to send.
    'open_wa' => [
        // How many reverse proxies / load balancers sit between the internet and this app (0 = none, 1 = e.g. nginx, 2 = Cloudflare + nginx).
        // The WA Chat API's IP allowlist reads the caller's address from X-Forwarded-For counting from the RIGHT by this many hops, because
        // everything to the left is written by the caller and cannot be trusted. Wrong value = wrong IP seen: check Settings → API Service → "Your IP".
        'client_ip_hops' => (int) env('API_CLIENT_IP_HOPS', 1),
        // WA Chat files (voice replies, invoices, exports…) are hosted by the Node gateway and shared from there; set false to keep them on this server's disk.
        'files_on_node' => (bool) env('WA_FILES_ON_NODE', true),
        'base_url' => rtrim(env('WA_CHAT_API_ORIGIN', 'http://localhost:2785'), '/') . '/api',
        // Node gateway ADMIN key — used ONLY to mint / scope / revoke each
        // company's own key (Company.wa_chat_token). Resolution order:
        //   1. WA_CHAT_ADMIN_KEY env
        //   2. WA_CHAT_ADMIN_KEY_FILE — a path to read the key from (e.g. the
        //      node's own data/.api-key when both apps share a server), so the
        //      secret isn't duplicated.
        'admin_key' => env('WA_CHAT_ADMIN_KEY')
            ?: (is_readable((string) env('WA_CHAT_ADMIN_KEY_FILE'))
                ? trim((string) file_get_contents((string) env('WA_CHAT_ADMIN_KEY_FILE')))
                : null),
    ],

    'meta_ads' => [
        // Graph API version used for every Ads Manager call. Bump deliberately after checking the
        // changelog — field names on delivery_estimate / insights shift between versions.
        'graph_version'  => env('META_ADS_GRAPH_VERSION', 'v21.0'),
        // Verify token for the Meta webhook subscription (lead gen + ad review).
        'webhook_verify_token' => env('META_ADS_WEBHOOK_VERIFY_TOKEN'),
        // App secret — used to validate the X-Hub-Signature-256 on inbound webhooks.
        'app_secret'     => env('META_ADS_APP_SECRET'),
    ],

    // Facebook Messenger automation (a Facebook Page connected through the main Meta app).
    'messenger' => [
        'app_id'            => env('META_APP_ID', '1008186624886889'),
        'app_secret'        => env('META_APP_SECRET', env('META_ADS_APP_SECRET')),
        // WhatsApp Embedded Signup configuration ID (Meta App → WhatsApp → Embedded Signup → Configurations).
        'wa_config_id'      => env('META_WA_CONFIG_ID'),
        'subscribed_fields' => 'messages,messaging_postbacks,messaging_referrals,feed',
        // Messenger has no 200-DMs/hour rule like Instagram; this is only a safety valve.
        'dm_hourly_cap'     => (int) env('MESSENGER_DM_HOURLY_CAP', 1000),
    ],

    'google' => [
        // OAuth client for the per-company Google Sheets / Drive lead sync.
        // Create at console.cloud.google.com → APIs & Services → Credentials → OAuth client (Web).
        // Enable the "Google Sheets API" and "Google Drive API".
        'client_id'     => env('GOOGLE_CLIENT_ID'),
        'client_secret' => env('GOOGLE_CLIENT_SECRET'),
        'redirect_uri'  => env('GOOGLE_REDIRECT_URI', env('APP_URL') . '/api/v1/google/callback'),
    ],

    'instagram' => [
        // Graph API version for the Instagram Messaging + comments API.
        'graph_version'        => env('INSTAGRAM_GRAPH_VERSION', 'v21.0'),
        // Conversions API for business messaging (instagram_manage_events) — dataset + events endpoints.
        'events_graph_version' => env('INSTAGRAM_EVENTS_GRAPH_VERSION', 'v23.0'),
        // Verify token for the Instagram webhook subscription (comments + messages).
        'webhook_verify_token' => env('IG_WEBHOOK_VERIFY_TOKEN', env('INSTAGRAM_WEBHOOK_VERIFY_TOKEN')),
        // App secret for X-Hub-Signature-256 validation (falls back to the meta_ads one).
        'app_secret'           => env('IG_APP_SECRET', env('INSTAGRAM_APP_SECRET', env('META_ADS_APP_SECRET'))),

        // Every app secret a webhook may legitimately be signed with: the Instagram app's secret (Instagram Login
        // deliveries) and the main Meta app's secret (Page/Facebook-routed deliveries). Both are ours.
        'app_secrets'          => array_values(array_unique(array_filter([
            env('IG_APP_SECRET'), env('INSTAGRAM_APP_SECRET'), env('META_ADS_APP_SECRET'), env('META_APP_SECRET'),
        ]))),

        // "Instagram API with Instagram Login" (Business Login) — the AutoDM connect flow.
        'app_id'               => env('IG_APP_ID', '3017013418646493'),
        'ig_app_secret'        => env('IG_APP_SECRET'),   // the Instagram app's own secret (OAuth); distinct from the main Meta app secret
        'redirect_uri'         => env('IG_REDIRECT_URI', 'https://teamzo.io/instagram/accounts'),
        'ig_graph_version'     => env('IG_GRAPH_VERSION', 'v25.0'),
        // Set true only after Meta approves the "Human Agent" feature for the app (App Review). Until then,
        // replies outside the 24-hour window are blocked instead of being sent with the HUMAN_AGENT tag.
        'human_agent_enabled'  => (bool) env('IG_HUMAN_AGENT_ENABLED', false),
        'dm_hourly_cap'        => (int) env('IG_DM_HOURLY_CAP', 190),
        'scopes'               => 'instagram_business_basic,instagram_business_manage_messages,instagram_business_manage_comments',
        'subscribed_fields'    => 'comments,live_comments,messages,messaging_postbacks,messaging_seen,messaging_referral,message_reactions,message_edit',
    ],

];
