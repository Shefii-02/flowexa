<?php

namespace App\Mcp\Registry;

/**
 * Which portal API routes the AI connector may reach, resource by resource. Only what is listed here is reachable.
 *
 * Each resource has `base` (a portal route prefix), `ops` and `actions`. An op is [HTTP method, path under base, scope]; scopes are
 * read | write | send | delete. `{id}` in a path is the item id. The portal's own route middleware (plan, permission, validation …) still
 * runs on every call, so a role that cannot do this in the portal cannot do it here either.
 *
 * Keys named like secrets (token, secret, password, api_key …) are removed from everything that comes back.
 */
class Resources
{
    public const OPS = ['list', 'get', 'create', 'update', 'delete'];

    /** Tests swap the registry for a probe one. */
    private static ?array $fake = null;

    public static function fake(?array $resources): void
    {
        self::$fake = $resources;
    }

    /** @return array<string,array> */
    public static function all(): array
    {
        if (self::$fake !== null) {
            return self::$fake;
        }

        $crud = fn (string $m = 'PUT') => [
            'list' => ['GET', '/', 'read'], 'get' => ['GET', '/{id}', 'read'], 'create' => ['POST', '/', 'write'],
            'update' => [$m, '/{id}', 'write'], 'delete' => ['DELETE', '/{id}', 'delete'],
        ];

        return [
            'wa_cloud.phone_numbers' => [
                'label' => 'WA Cloud phone numbers', 'module' => 'wa_cloud', 'base' => '/api/v1/phone-numbers',
                'ops' => ['list' => ['GET', '/', 'read'], 'create' => ['POST', '/', 'write'], 'update' => ['PUT', '/{id}', 'write'], 'delete' => ['DELETE', '/{id}', 'delete']],
                'actions' => ['set_default' => ['POST', '/{id}/set-default', 'write'], 'verify' => ['POST', '/{id}/verify', 'write']],
                'hint' => 'The WhatsApp Cloud API numbers connected to your company.',
            ],
            'wa_cloud.baileys_session' => [
                'label' => 'Baileys button session', 'module' => 'wa_cloud', 'base' => '/api/v1/baileys',
                'ops' => ['list' => ['GET', '/session', 'read'], 'create' => ['POST', '/session', 'write']],
                'hint' => 'The normal-WhatsApp (Baileys) number that sends flow buttons and lists: its connection state and QR.',
            ],
            'wa_cloud.templates' => [
                'label' => 'WA Cloud templates', 'module' => 'wa_cloud', 'base' => '/api/v1/templates',
                'ops' => $crud('PUT'),
                'actions' => [
                    'duplicate' => ['POST', '/{id}/duplicate', 'write'], 'submit' => ['POST', '/{id}/submit', 'write'],
                    'sync' => ['POST', '/{id}/sync', 'write'], 'sync_from_meta' => ['POST', '/sync-from-meta', 'write', 'collection'],
                    'upload_header_media' => ['POST', '/{id}/upload-header-media', 'write'], 'delete_header_media' => ['DELETE', '/{id}/delete-header-media', 'write'],
                    'upload_footer_media' => ['POST', '/{id}/upload-footer-media', 'write'], 'delete_footer_media' => ['DELETE', '/{id}/delete-footer-media', 'write'],
                    'upload_button_media' => ['POST', '/{id}/buttons/{button}/upload-media', 'write'], 'delete_button_media' => ['DELETE', '/{id}/buttons/{button}/delete-media', 'write'],
                    'upload_carousel_media' => ['POST', '/{id}/carousel-cards/{card}/upload-media', 'write'], 'delete_carousel_media' => ['DELETE', '/{id}/carousel-cards/{card}/delete-media', 'write'],
                ],
                'uploads' => ['upload_header_media' => ['file'], 'upload_footer_media' => ['file'], 'upload_button_media' => ['file'], 'upload_carousel_media' => ['file']],
                'path' => ['button' => 'the button id, for the button media actions', 'card' => 'the carousel card id, for the carousel media actions'],
                'hint' => 'Message templates. To publish one with an image, do it all through the connector: create_item (set header_format to IMAGE / VIDEO / DOCUMENT), then upload_header_media with the image, then submit (sends it to Meta for review), then sync later to read the approval status — a template stays Draft until submit has run. The media actions attach or remove the sample image, video or document of a header, footer, button or carousel card: pass the file as files {"file": "https://…"} (a public https link, up to 16 MB), or — for an image on the person’s computer or attached in the chat — call request_file_upload, PUT the file to its upload_url, and pass files {"file": "upload:<token>"}. Choose the header type (IMAGE / VIDEO / DOCUMENT) first, and note that a template under review at Meta cannot have its header changed. "submit" sends one to Meta for approval; "sync" refreshes its approval status.',
            ],
            'wa_cloud.campaigns' => [
                'choices' => ['template_id' => 'wa_cloud.templates', 'wa_phone_number_id' => 'wa_cloud.phone_numbers'],
                'label' => 'WA Cloud campaigns', 'module' => 'wa_cloud', 'base' => '/api/v1/campaigns',
                'ops' => $crud('PUT'),
                'actions' => [
                    'stats' => ['GET', '/{id}/stats', 'read'], 'contacts' => ['GET', '/{id}/contacts', 'read'],
                    'launch' => ['POST', '/{id}/launch', 'send'], 'pause' => ['POST', '/{id}/pause', 'write'], 'resume' => ['POST', '/{id}/resume', 'send'],
                    'resend_failed' => ['POST', '/{id}/resend-failed', 'send'], 'auto_retry' => ['POST', '/{id}/auto-retry', 'write'],
                    'test_send' => ['POST', '/test-send', 'send', 'collection'], 'retry' => ['POST', '/retry', 'send', 'collection'],
                ],
                'hint' => 'Broadcast campaigns. launch / resume / resend_failed / test_send send real WhatsApp messages and cost wallet credits, so they need the Send permission.',
            ],
            'wa_cloud.survey_forms' => [
                'label' => 'Survey forms', 'module' => 'wa_cloud', 'base' => '/api/v1/survey-forms',
                'ops' => $crud('PUT'),
                'actions' => [
                    'duplicate' => ['POST', '/{id}/duplicate', 'write'], 'publish_flow' => ['POST', '/{id}/publish-flow', 'write'],
                    'analytics' => ['GET', '/{id}/analytics', 'read'], 'responses' => ['GET', '/{id}/responses', 'read'],
                    'responses_to_leads' => ['POST', '/{id}/responses/to-leads', 'write'], 'responses_to_label' => ['POST', '/{id}/responses/to-label', 'write'],
                ],
                'hint' => 'WhatsApp survey forms and their responses.',
            ],
            'wa_cloud.automations' => [
                'choices' => ['wa_phone_number_id' => 'wa_cloud.phone_numbers'],
                'label' => 'WA Cloud agent automations', 'module' => 'wa_cloud', 'base' => '/api/v1/wa-cloud/automations',
                'ops' => $crud('PATCH'),
                'actions' => ['toggle' => ['POST', '/{id}/toggle', 'write'], 'logs' => ['GET', '/logs', 'read', 'collection']],
                'hint' => 'Automation rules that act on incoming WhatsApp Cloud messages.',
            ],
            'wa_cloud.reply_routes' => [
                'choices' => ['wa_phone_number_id' => 'wa_cloud.phone_numbers'],
                'label' => 'WA Cloud reply routes', 'module' => 'wa_cloud', 'base' => '/api/v1/wa-cloud/reply-routes',
                'ops' => ['list' => ['GET', '/', 'read'], 'create' => ['POST', '/', 'write'], 'update' => ['PATCH', '/{id}', 'write'], 'delete' => ['DELETE', '/{id}', 'delete']],
                'actions' => ['toggle' => ['POST', '/{id}/toggle', 'write'], 'options' => ['GET', '/options', 'read', 'collection'], 'analytics' => ['GET', '/analytics', 'read', 'collection']],
                'hint' => 'Rules that route replies from each WhatsApp number to staff.',
            ],
            'wa_cloud.api_configs' => [
                'label' => 'WA Cloud API service: named APIs', 'module' => 'wa_cloud', 'base' => '/api/v1/wa-cloud/otp-service/configs',
                'ops' => ['list' => ['GET', '/', 'read'], 'create' => ['POST', '/', 'write'], 'update' => ['PATCH', '/{id}', 'write'], 'delete' => ['DELETE', '/{id}', 'delete']],
                'actions' => [
                    'stats' => ['GET', '/{id}/stats', 'read'], 'submit' => ['POST', '/{id}/submit', 'write'], 'sync' => ['POST', '/{id}/sync', 'write'],
                    'upload_header_media' => ['POST', '/{id}/upload-header-media', 'write'], 'delete_header_media' => ['DELETE', '/{id}/delete-header-media', 'write'],
                ],
                'uploads' => ['upload_header_media' => ['file']],
                'hint' => 'The Auth OTP, Utility and Invoice Share APIs of the WA Cloud API service. For an Invoice Share API, upload_header_media attaches its sample document: pass files {"file": "https://…"}.',
            ],
            'wa_cloud.api_service' => [
                'label' => 'WA Cloud API service: settings and logs', 'module' => 'wa_cloud', 'base' => '/api/v1/wa-cloud/otp-service', 'singleton' => true,
                'ops' => ['get' => ['GET', '/', 'read'], 'update' => ['POST', '/', 'write']],
                'actions' => [
                    'logs' => ['GET', '/logs', 'read', 'collection'], 'test_send' => ['POST', '/test-send', 'send', 'collection'],
                    'reset_token' => ['POST', '/reset-token', 'write', 'collection'], 'stop_token' => ['POST', '/stop-token', 'delete', 'collection'],
                ],
                'hint' => 'The service switch and access rules, its logs and Test Send. "reset_token" makes a NEW API token and the old one stops working at once, so every app using it breaks until it gets the new one; the new token is never shown here, copy it from the portal. "stop_token" revokes the token and switches the service off. Both need a clear yes from the person first.',
            ],
            'wa_cloud.inbox_analytics' => [
                'label' => 'WA Cloud inbox analytics', 'module' => 'wa_cloud', 'base' => '/api/v1/wa-cloud/inbox-analytics', 'singleton' => true,
                'ops' => ['get' => ['GET', '/', 'read']],
                'actions' => ['agents' => ['GET', '/agents', 'read', 'collection']],
                'hint' => 'Inbox statistics, and per-agent figures with "agents".',
            ],

            // ── WA Cloud: Inbox, Message Logs, Audit Log, Dashboard ───────────────────────────────────────────
            'wa_cloud.inbox' => [
                'label' => 'WA Cloud inbox', 'module' => 'wa_cloud', 'base' => '/api/v1/conversations',
                'ops' => ['list' => ['GET', '/', 'read']],
                'actions' => [
                    'messages' => ['GET', '/{id}/messages', 'read'], 'send' => ['POST', '/{id}/messages', 'send'], 'send_media' => ['POST', '/{id}/media', 'send'],
                    'claim' => ['POST', '/{id}/claim', 'write'], 'release' => ['POST', '/{id}/release', 'write'], 'close' => ['POST', '/{id}/close', 'write'], 'reopen' => ['POST', '/{id}/reopen', 'write'],
                    'star' => ['PUT', '/{id}/star', 'write'], 'start_chat' => ['POST', '/new', 'send', 'collection'],
                    'for_contact' => ['GET', '/contact/{contact}', 'read', 'collection'],
                    'counts' => ['GET', '^/inbox/counts', 'read', 'collection'], 'all_channels' => ['GET', '^/inbox/conversations', 'read', 'collection'],
                ],
                'uploads' => ['send_media' => ['file']],
                'path' => ['contact' => 'the contact id, for "for_contact"'],
                'hint' => 'WhatsApp Cloud conversations. A reply can only be sent after you claim the chat (or if you can see every chat). "send" replies with text (body); "send_media" sends a file from a public https link: files {"file": "https://…"} plus an optional caption in data. WhatsApp\'s 24-hour window still applies. "all_channels" is the combined inbox across channels.',
            ],
            'wa_cloud.message_logs' => [
                'label' => 'WA Cloud message logs', 'module' => 'wa_cloud', 'base' => '/api/v1/message-logs',
                'ops' => ['list' => ['GET', '/', 'read'], 'get' => ['GET', '/{id}', 'read']],
                'actions' => ['stats' => ['GET', '/stats', 'read', 'collection']],
                'hint' => 'Every message sent and received, with its delivery status. Filter in params (status, channel, direction, phone, date).',
            ],
            'wa_cloud.audit_log' => [
                'label' => 'WA Cloud audit log', 'module' => 'wa_cloud', 'base' => '/api/v1/settings/webhook-logs', 'singleton' => true,
                'ops' => ['get' => ['GET', '/', 'read']],
                'hint' => 'The incoming webhook and delivery events from Meta, newest first. Filter with params limit and status. Needs the settings permission in your role.',
            ],
            'wa_cloud.dashboard' => [
                'label' => 'WA Cloud dashboard', 'module' => 'wa_cloud', 'base' => '/api/v1/analytics', 'singleton' => true,
                'ops' => ['get' => ['GET', '/overview', 'read']],
                'actions' => [
                    'home' => ['GET', '/wa-cloud-home', 'read', 'collection'], 'messages' => ['GET', '/messages', 'read', 'collection'], 'campaigns' => ['GET', '/campaigns', 'read', 'collection'],
                    'flows' => ['GET', '/flows', 'read', 'collection'], 'leads' => ['GET', '/leads', 'read', 'collection'], 'wallet' => ['GET', '/wallet', 'read', 'collection'],
                    'staff' => ['GET', '/staff', 'read', 'collection'],
                ],
                'hint' => 'The WA Cloud dashboard: overview, messages, campaigns, flows, leads, wallet and staff figures. Pass a date range in params. Numbers, API service, automations and AI schedule have their own resources.',
            ],

            // ── Instagram ────────────────────────────────────────────────────────────────────────────────────
            'instagram.accounts' => [
                'query' => ['channel' => 'instagram'],
                'label' => 'Instagram accounts', 'module' => 'social_dm', 'base' => '/api/v1/instagram/accounts',
                'ops' => ['list' => ['GET', '/', 'read'], 'create' => ['POST', '/', 'write'], 'update' => ['PUT', '/{id}', 'write'], 'delete' => ['DELETE', '/{id}', 'delete']],
                'actions' => [
                    'setup_status' => ['GET', '/{id}/setup-status', 'read'], 'insights' => ['GET', '/{id}/insights', 'read'], 'media' => ['GET', '/{id}/media', 'read'],
                    'conversion_events' => ['GET', '/{id}/conversion-events', 'read'], 'sync' => ['POST', '/{id}/sync', 'write'], 'resubscribe' => ['POST', '/{id}/resubscribe', 'write'],
                    'disconnect' => ['POST', '/{id}/disconnect', 'write'], 'import_listings' => ['POST', '/{id}/import-listings', 'write'],
                    'discover_pages' => ['POST', '/discover-pages', 'write', 'collection'],
                ],
                'hint' => 'Connected Instagram business accounts. Their access tokens are never shown. Connecting a new account is done by logging in through Meta in the portal.',
            ],
            'instagram.autodm' => [
                'choices' => ['instagram_account_id' => 'instagram.accounts'],
                'query' => ['channel' => 'instagram'],
                'label' => 'Instagram AutoDM', 'module' => 'social_dm', 'base' => '/api/v1/instagram/autodm',
                'ops' => $crud('PUT'),
                'actions' => [
                    'toggle' => ['POST', '/{id}/toggle', 'write'], 'duplicate' => ['POST', '/{id}/duplicate', 'write'], 'runs' => ['GET', '/{id}/runs', 'read'],
                    'stats' => ['GET', '/stats', 'read', 'collection'], 'link_sources' => ['GET', '/link-sources', 'read', 'collection'],
                ],
                'hint' => 'AutoDM campaigns: send a DM automatically when someone comments a keyword or replies to a story.',
            ],
            'instagram.rules' => [
                'choices' => ['instagram_account_id' => 'instagram.accounts'],
                'label' => 'Instagram Auto-DM rules', 'module' => 'social_dm', 'base' => '/api/v1/instagram/automations',
                'ops' => ['list' => ['GET', '/', 'read'], 'create' => ['POST', '/', 'write'], 'update' => ['PUT', '/{id}', 'write'], 'delete' => ['DELETE', '/{id}', 'delete']],
                'actions' => ['toggle' => ['POST', '/{id}/toggle', 'write'], 'test' => ['POST', '/{id}/test', 'send']],
                'hint' => 'Keyword rules that reply automatically. "test" sends a real test message.',
            ],
            'instagram.flows' => [
                'choices' => ['instagram_account_id' => 'instagram.accounts'],
                'query' => ['channel' => 'instagram'],
                'label' => 'Instagram flows', 'module' => 'social_dm', 'base' => '/api/v1/instagram/flows',
                'ops' => $crud('PUT'),
                'actions' => ['toggle' => ['POST', '/{id}/toggle', 'write'], 'runs' => ['GET', '/{id}/runs', 'read']],
                'hint' => 'Node-based DM flows for Instagram: turn them on or off, edit them and see their runs.',
            ],
            'instagram.conversations' => [
                'query' => ['channel' => 'instagram'],
                'label' => 'Instagram DM inbox', 'module' => 'social_dm', 'base' => '/api/v1/instagram/conversations',
                'ops' => ['list' => ['GET', '/', 'read'], 'get' => ['GET', '/{id}', 'read'], 'update' => ['PATCH', '/{id}', 'write']],
                'actions' => ['reply' => ['POST', '/{id}/reply', 'send'], 'react' => ['POST', '/{id}/messages/{message}/react', 'send']],
                'path' => ['message' => 'the message id, for "react"'],
                'hint' => 'Instagram DM conversations. update changes the conversation status; reply sends a real DM to the customer.',
            ],
            'instagram.leads' => [
                'query' => ['channel' => 'instagram'],
                'label' => 'Instagram leads', 'module' => 'social_dm', 'base' => '/api/v1/instagram/leads',
                'ops' => ['list' => ['GET', '/', 'read']],
                'actions' => ['move' => ['POST', '/{id}/move', 'write']],
                'hint' => 'Leads that came in through Instagram, and moving them between stages.',
            ],
            'instagram.media' => [
                'path_choices' => ['parent' => 'instagram.accounts'],
                'label' => 'Instagram posts', 'module' => 'social_dm', 'base' => '/api/v1/instagram/accounts/{parent}/media',
                'ops' => ['list' => ['GET', '/', 'read']], 'path' => ['parent' => 'the Instagram account id'],
                'hint' => 'The posts of one account.',
            ],
            'instagram.comments' => [
                'path_choices' => ['parent' => 'instagram.accounts'],
                'label' => 'Instagram comments', 'module' => 'social_dm', 'base' => '/api/v1/instagram/accounts/{parent}',
                'ops' => ['list' => ['GET', '/media/{media}/comments', 'read', 'collection'], 'delete' => ['DELETE', '/comments/{id}', 'delete']],
                'actions' => [
                    'reply' => ['POST', '/comments/{id}/reply', 'send'], 'private_reply' => ['POST', '/comments/{id}/private-reply', 'send'], 'hide' => ['POST', '/comments/{id}/hide', 'write'],
                ],
                'path' => ['parent' => 'the Instagram account id', 'media' => 'the post (media) id, to list its comments'],
                'hint' => 'Comments on a post. reply and private_reply send real messages; hide hides the comment.',
            ],
            'instagram.insights' => [
                'path_choices' => ['parent' => 'instagram.accounts'],
                'label' => 'Instagram insights', 'module' => 'social_dm', 'base' => '/api/v1/instagram/accounts/{parent}/insights', 'singleton' => true,
                'ops' => ['get' => ['GET', '/', 'read']], 'path' => ['parent' => 'the Instagram account id'],
                'hint' => 'Reach, followers and engagement figures for one account.',
            ],
            'instagram.dashboard' => [
                'query' => ['channel' => 'instagram'],
                'label' => 'Instagram dashboard', 'module' => 'social_dm', 'base' => '/api/v1/instagram/dashboard', 'singleton' => true,
                'ops' => ['get' => ['GET', '/', 'read']], 'hint' => 'The Instagram dashboard summary.',
            ],
            'instagram.activity' => [
                'query' => ['channel' => 'instagram'],
                'label' => 'Instagram activity and health', 'module' => 'social_dm', 'base' => '/api/v1/instagram', 'singleton' => true,
                'ops' => ['get' => ['GET', '/monitor', 'read']], 'actions' => ['webhook_events' => ['GET', '/webhook-events', 'read', 'collection']],
                'hint' => 'Connection health ("monitor") and the latest webhook events from Meta.',
            ],

            // ── Facebook Messenger: the same portal endpoints as Instagram, pinned to channel=facebook ──────────────
            'messenger.pages' => [
                'label' => 'Messenger pages', 'module' => 'social_dm', 'base' => '/api/v1/instagram/accounts', 'query' => ['channel' => 'facebook'],
                'ops' => ['list' => ['GET', '/', 'read'], 'create' => ['POST', '^/instagram/messenger/pages', 'write'], 'update' => ['PUT', '/{id}', 'write'], 'delete' => ['DELETE', '/{id}', 'delete']],
                'actions' => [
                    'discover' => ['POST', '^/instagram/messenger/pages/discover', 'write', 'collection'], 'disconnect' => ['POST', '^/instagram/messenger/pages/{id}/disconnect', 'write'],
                    'sync' => ['POST', '/{id}/sync', 'write'], 'resubscribe' => ['POST', '/{id}/resubscribe', 'write'], 'setup_status' => ['GET', '/{id}/setup-status', 'read'],
                ],
                'hint' => 'Connected Facebook Pages. Page tokens are never shown. "discover" lists the pages a Facebook login can reach; "create" connects one (page_id, page_token).',
            ],
            'messenger.autodm' => [
                'choices' => ['instagram_account_id' => 'messenger.pages'],
                'label' => 'Messenger AutoDM', 'module' => 'social_dm', 'base' => '/api/v1/instagram/autodm', 'query' => ['channel' => 'facebook'],
                'ops' => $crud('PUT'),
                'actions' => [
                    'toggle' => ['POST', '/{id}/toggle', 'write'], 'duplicate' => ['POST', '/{id}/duplicate', 'write'], 'runs' => ['GET', '/{id}/runs', 'read'],
                    'stats' => ['GET', '/stats', 'read', 'collection'], 'link_sources' => ['GET', '/link-sources', 'read', 'collection'],
                ],
                'hint' => 'AutoDM campaigns for your Facebook Pages.',
            ],
            'messenger.flows' => [
                'choices' => ['instagram_account_id' => 'messenger.pages'],
                'label' => 'Messenger flows', 'module' => 'social_dm', 'base' => '/api/v1/instagram/flows', 'query' => ['channel' => 'facebook'],
                'ops' => $crud('PUT'),
                'actions' => ['toggle' => ['POST', '/{id}/toggle', 'write'], 'runs' => ['GET', '/{id}/runs', 'read']],
                'hint' => 'Node-based Messenger flows. The shared flow builder steps are under flow_builders.nodes.',
            ],
            'messenger.conversations' => [
                'label' => 'Messenger inbox', 'module' => 'social_dm', 'base' => '/api/v1/instagram/conversations', 'query' => ['channel' => 'facebook'],
                'ops' => ['list' => ['GET', '/', 'read'], 'get' => ['GET', '/{id}', 'read'], 'update' => ['PATCH', '/{id}', 'write']],
                'actions' => ['reply' => ['POST', '/{id}/reply', 'send'], 'react' => ['POST', '/{id}/messages/{message}/react', 'send']],
                'path' => ['message' => 'the message id, for "react"'],
                'hint' => 'Messenger conversations. update changes the status; reply sends a real message to the customer.',
            ],
            'messenger.leads' => [
                'label' => 'Messenger leads', 'module' => 'social_dm', 'base' => '/api/v1/instagram/leads', 'query' => ['channel' => 'facebook'],
                'ops' => ['list' => ['GET', '/', 'read']],
                'actions' => ['move' => ['POST', '/{id}/move', 'write']],
                'hint' => 'Leads that came in through Messenger, and moving them to the leads list.',
            ],
            'messenger.dashboard' => [
                'label' => 'Messenger dashboard', 'module' => 'social_dm', 'base' => '/api/v1/instagram/dashboard', 'singleton' => true, 'query' => ['channel' => 'facebook'],
                'ops' => ['get' => ['GET', '/', 'read']], 'hint' => 'The Messenger dashboard summary.',
            ],
            'messenger.activity' => [
                'label' => 'Messenger activity and health', 'module' => 'social_dm', 'base' => '/api/v1/instagram', 'singleton' => true, 'query' => ['channel' => 'facebook'],
                'ops' => ['get' => ['GET', '/monitor', 'read']], 'actions' => ['webhook_events' => ['GET', '/webhook-events', 'read', 'collection']],
                'hint' => 'Connection health ("monitor") and the latest webhook events for Messenger.',
            ],

            // ── Website Widget ───────────────────────────────────────────────────────────────────────────────
            'web_widgets.widgets' => [
                'label' => 'Website widgets', 'module' => 'web_widgets', 'base' => '/api/v1/widgets',
                'ops' => ['list' => ['GET', '/', 'read'], 'create' => ['POST', '/', 'write'], 'update' => ['PUT', '/{id}', 'write'], 'delete' => ['DELETE', '/{id}', 'delete']],
                'actions' => [
                    'conversations' => ['GET', '/{id}/conversations', 'read'], 'conversation' => ['GET', '/{id}/conversations/{cid}', 'read'],
                ],
                'path' => ['cid' => 'the conversation id, for "conversation"'],
                'hint' => 'The chat widgets installed on your websites: name, look, messages and behaviour. "conversations" lists one widget\'s chats.',
            ],
            'web_widgets.chats' => [
                'label' => 'Website chats (live inbox)', 'module' => 'web_widgets', 'base' => '/api/v1/widgets/live',
                'ops' => ['list' => ['GET', '/inbox', 'read', 'collection'], 'get' => ['GET', '/{id}', 'read'], 'delete' => ['DELETE', '/{id}', 'delete']],
                'actions' => [
                    'queue' => ['GET', '/queue', 'read', 'collection'], 'accept' => ['POST', '/{id}/accept', 'write'], 'reply' => ['POST', '/{id}/reply', 'send'],
                    'close' => ['POST', '/{id}/close', 'write'], 'end' => ['POST', '/{id}/end', 'write'], 'reopen' => ['POST', '/{id}/reopen', 'write'],
                    'mark_read' => ['POST', '/{id}/read', 'write'], 'flag' => ['POST', '/{id}/flag', 'write'],
                    'crm' => ['GET', '/{id}/crm', 'read'], 'save_contact' => ['POST', '/{id}/crm/contact', 'write'], 'lead_action' => ['POST', '/{id}/crm/lead', 'write'],
                    'me' => ['GET', '/me', 'read', 'collection'], 'set_muted' => ['PUT', '/me', 'write', 'collection'],
                ],
                'hint' => 'Live website chats. "queue" shows visitors waiting, "accept" takes one, "reply" sends a real message to the visitor, "close" / "end" finish it, "crm" shows the linked contact and lead.',
            ],
            'web_widgets.leads' => [
                'label' => 'Website widget leads', 'module' => 'web_widgets', 'base' => '/api/v1/widgets/live/leads',
                'ops' => ['list' => ['GET', '/', 'read']],
                'actions' => ['move' => ['POST', '/{id}/move', 'write']],
                'hint' => 'Leads captured by the website chat, and moving them into your leads list.',
            ],
            'web_widgets.analytics' => [
                'label' => 'Website chat analytics', 'module' => 'web_widgets', 'base' => '/api/v1/widgets/live/analytics', 'singleton' => true,
                'ops' => ['get' => ['GET', '/', 'read']], 'hint' => 'Chat volumes, response times and agent figures. Pass a date range in params.',
            ],
            'web_widgets.review' => [
                'label' => 'Website chat review', 'module' => 'web_widgets', 'base' => '/api/v1/widgets/live',
                'ops' => ['list' => ['GET', '/review', 'read', 'collection']],
                'actions' => ['mark_reviewed' => ['POST', '/{id}/review', 'write']],
                'hint' => 'The chats waiting for a quality review, and marking one reviewed.',
            ],

            // ── Meta Ads (activating anything starts real ad spend, so status changes need the Send permission) ──────
            'meta_ads.accounts' => [
                'label' => 'Meta ad accounts', 'module' => 'meta_ads', 'base' => '/api/v1/meta-ads/accounts',
                'ops' => ['list' => ['GET', '/', 'read'], 'create' => ['POST', '/', 'write'], 'update' => ['PUT', '/{id}', 'write'], 'delete' => ['DELETE', '/{id}', 'delete']],
                'actions' => [
                    'discover' => ['POST', '/discover', 'write', 'collection'], 'connect_selected' => ['POST', '/connect-selected', 'write', 'collection'],
                    'set_default' => ['POST', '/{id}/set-default', 'write'], 'verify' => ['GET', '/{id}/verify', 'read'],
                ],
                'hint' => 'Connected Meta ad accounts. Access tokens are never shown. "discover" lists the ad accounts a Facebook login can reach; "connect_selected" connects chosen ones.',
            ],
            'meta_ads.campaigns' => [
                'label' => 'Meta campaigns', 'module' => 'meta_ads', 'base' => '/api/v1/meta-ads/campaigns',
                'choices' => ['account_id' => 'meta_ads.accounts', 'meta_ad_account_id' => 'meta_ads.accounts'],
                'ops' => $crud('PUT'),
                'actions' => [
                    'duplicate' => ['POST', '/{id}/duplicate', 'write'],
                    'set_status' => ['PATCH', '/{id}/status', 'send'],
                    'insights' => ['GET', '^/meta-ads/insights/campaign/{id}', 'read'], 'sync_insights' => ['POST', '^/meta-ads/insights/sync/{id}', 'write'],
                    'import_from_meta' => ['POST', '^/meta-ads/ad-accounts/{account}/campaigns/import', 'write', 'collection'],
                ],
                'path' => ['account' => 'the Meta ad account id, for "import_from_meta"'], 'path_choices' => ['account' => 'meta_ads.accounts'],
                'hint' => 'Campaigns. New campaigns start PAUSED. set_status (ACTIVE / PAUSED / ARCHIVED) can start real ad spend, so it needs the Send permission.',
            ],
            'meta_ads.ad_sets' => [
                'label' => 'Meta ad sets', 'module' => 'meta_ads', 'base' => '/api/v1/meta-ads/adsets',
                'ops' => ['list' => ['GET', '^/meta-ads/campaigns/{campaign}/adsets', 'read', 'collection'], 'create' => ['POST', '^/meta-ads/campaigns/{campaign}/adsets', 'write', 'collection'],
                          'update' => ['PUT', '/{id}', 'write'], 'delete' => ['DELETE', '/{id}', 'delete']],
                'actions' => ['duplicate' => ['POST', '/{id}/duplicate', 'write'], 'set_status' => ['PATCH', '/{id}/status', 'send']],
                'path' => ['campaign' => 'the campaign id'], 'path_choices' => ['campaign' => 'meta_ads.campaigns'],
                'choices' => ['audience_set_id' => 'meta_ads.audience_sets'],
                'hint' => 'Ad sets inside a campaign: budget, schedule and audience. Pass path.campaign to list or create.',
            ],
            'meta_ads.ads' => [
                'label' => 'Meta ads', 'module' => 'meta_ads', 'base' => '/api/v1/meta-ads/ads',
                'ops' => ['list' => ['GET', '^/meta-ads/adsets/{adset}/ads', 'read', 'collection'], 'create' => ['POST', '^/meta-ads/adsets/{adset}/ads', 'write', 'collection'], 'delete' => ['DELETE', '/{id}', 'delete']],
                'actions' => ['set_status' => ['PATCH', '/{id}/status', 'send'], 'sync_review' => ['POST', '/{id}/sync-review', 'write']],
                'path' => ['adset' => 'the ad set id'], 'choices' => ['creative_id' => 'meta_ads.creatives'],
                'hint' => 'The ads inside an ad set. Pass path.adset to list or create. sync_review refreshes Meta\'s review status.',
            ],
            'meta_ads.audience_sets' => [
                'label' => 'Meta audience sets', 'module' => 'meta_ads', 'base' => '/api/v1/meta-ads/audience-sets',
                'ops' => $crud('PUT'),
                'actions' => [
                    'duplicate' => ['POST', '/{id}/duplicate', 'write'], 'estimate_reach' => ['POST', '/estimate-reach', 'read', 'collection'],
                    'targeting_search' => ['GET', '/targeting-search', 'read', 'collection'],
                    'from_ad_set' => ['POST', '/from-adset/{adset}', 'write', 'collection'], 'from_template' => ['POST', '/from-template/{template}', 'write', 'collection'],
                    'templates' => ['GET', '^/meta-ads/audience-templates', 'read', 'collection'],
                ],
                'path' => ['adset' => 'the ad set id, for "from_ad_set"', 'template' => 'the audience template id, for "from_template"'],
                'hint' => 'Saved audiences (locations, ages, interests). "targeting_search" finds interests and places; "estimate_reach" estimates audience size.',
            ],
            'meta_ads.creatives' => [
                'label' => 'Meta ad creatives (Creative Studio)', 'module' => 'meta_ads', 'base' => '/api/v1/meta-ads/creatives',
                'ops' => ['list' => ['GET', '/', 'read'], 'get' => ['GET', '/{id}', 'read'], 'create' => ['POST', '/', 'write'], 'delete' => ['DELETE', '/{id}', 'delete']],
                'hint' => 'Ad creatives: headline, text, link and the picture or video to use.',
            ],
            'meta_ads.media' => [
                'label' => 'Meta ads media library', 'module' => 'meta_ads', 'base' => '/api/v1/meta-ads/media',
                'ops' => ['list' => ['GET', '/', 'read'], 'delete' => ['DELETE', '/{id}', 'delete']],
                'hint' => 'Images and videos for ads. Uploading files is done in the portal.',
            ],
            'meta_ads.lead_forms' => [
                'label' => 'Meta lead forms (Lead Ads)', 'module' => 'meta_ads', 'base' => '/api/v1/meta-ads/lead-forms',
                'ops' => ['list' => ['GET', '/', 'read'], 'create' => ['POST', '/', 'write']],
                'actions' => ['sync' => ['POST', '/sync', 'write', 'collection'], 'sync_leads' => ['POST', '/{id}/sync-leads', 'write']],
                'hint' => 'Lead forms on your Facebook pages. "sync" refreshes the forms; "sync_leads" pulls a form\'s new leads.',
            ],
            'meta_ads.leads' => [
                'label' => 'Meta lead ads: leads', 'module' => 'meta_ads', 'base' => '/api/v1/meta-ads/leads',
                'ops' => ['list' => ['GET', '/', 'read']], 'hint' => 'Leads that came in through your lead ads.',
            ],
            'meta_ads.insights' => [
                'label' => 'Meta ads insights', 'module' => 'meta_ads', 'base' => '/api/v1/meta-ads/insights/overview', 'singleton' => true,
                'ops' => ['get' => ['GET', '/', 'read']], 'hint' => 'Spend, reach, clicks, leads and cost per lead across your ads. Pass a date range in params. For one campaign use meta_ads.campaigns "insights".',
            ],
            'meta_ads.dashboard' => [
                'label' => 'Meta ads dashboard', 'module' => 'meta_ads', 'base' => '/api/v1/meta-ads/dashboard', 'singleton' => true,
                'ops' => ['get' => ['GET', '/', 'read']], 'hint' => 'The Meta Ads dashboard summary.',
            ],
            'meta_ads.ai' => [
                'label' => 'Meta ads AI planner', 'module' => 'meta_ads', 'base' => '/api/v1/meta-ads/ai', 'singleton' => true,
                'ops' => ['get' => ['GET', '/status', 'read']],
                'actions' => ['plan' => ['POST', '/plan', 'write', 'collection'], 'build' => ['POST', '/build', 'write', 'collection']],
                'hint' => 'Draft a campaign from a plain-language brief ("plan"), or build one from a draft ("build"). New campaigns start PAUSED.',
            ],

            // ── AI Agent ─────────────────────────────────────────────────────────────────────────────────────
            'ai_agent.dashboard' => [
                'label' => 'AI Agent dashboard', 'module' => 'ai_agent', 'base' => '/api/v1/wa-agent/dashboard', 'singleton' => true,
                'ops' => ['get' => ['GET', '/', 'read']], 'hint' => 'The AI Agent dashboard summary.',
            ],
            'ai_agent.knowledge_base' => [
                'label' => 'AI Agent knowledge base', 'module' => 'ai_agent', 'base' => '/api/v1/wa-agent/knowledge-base',
                'ops' => $crud('PATCH'),
                'actions' => [
                    'reprocess' => ['POST', '/{id}/reprocess', 'write'], 'sync_catalog' => ['POST', '/sync-catalog', 'write', 'collection'],
                    'sync_company_details' => ['POST', '/sync-company-details', 'write', 'collection'], 'sync_flow_builder' => ['POST', '/sync-flow-builder', 'write', 'collection'],
                ],
                'hint' => 'What the AI Agent knows: your FAQs, documents and company details. File uploads are done in the portal. "reprocess" re-reads an entry; the sync_* actions pull in your catalog, company details or flows.',
            ],
            'ai_agent.catalog' => [
                'label' => 'AI Agent catalog (listings)', 'module' => 'ai_agent', 'base' => '/api/v1/listings',
                'ops' => $crud('PUT'),
                'actions' => [
                    'match' => ['POST', '/match', 'read', 'collection'], 'templates' => ['GET', '/templates', 'read', 'collection'],
                    'set_template' => ['POST', '/templates', 'write', 'collection'], 'import_columns' => ['GET', '/import-columns', 'read', 'collection'],
                ],
                'hint' => 'Your catalog of courses, properties or products. "match" finds listings that fit a customer\'s requirements. Bulk import and export are done in the portal.',
            ],
            'ai_agent.pipelines' => [
                'label' => 'AI Agent pipelines', 'module' => 'ai_agent', 'base' => '/api/v1/wa-agent/pipelines',
                'ops' => $crud('PATCH'),
                'actions' => ['run' => ['POST', '/{id}/run', 'send'], 'runs' => ['GET', '/{id}/runs', 'read']],
                'hint' => 'Multi-step AI pipelines. "run" executes one now and can message customers, so it needs the Send permission.',
            ],
            'ai_agent.automations' => [
                'label' => 'AI Agent automations', 'module' => 'ai_agent', 'base' => '/api/v1/wa-agent/automations',
                'ops' => $crud('PATCH'),
                'actions' => ['toggle' => ['POST', '/{id}/toggle', 'write'], 'ai_status' => ['GET', '/ai-status', 'read', 'collection'], 'logs' => ['GET', '/logs', 'read', 'collection']],
                'hint' => 'Automation rules the AI Agent runs on incoming messages: switch them on or off and read what they did.',
            ],
            'ai_agent.playbook' => [
                'label' => 'AI Agent playbook', 'module' => 'ai_agent', 'base' => '/api/v1/wa-agent/playbook',
                'ops' => ['list' => ['GET', '/', 'read'], 'create' => ['POST', '/', 'write'], 'update' => ['PATCH', '/{id}', 'write'], 'delete' => ['DELETE', '/{id}', 'delete']],
                'actions' => ['toggle' => ['POST', '/{id}/toggle', 'write']],
                'hint' => 'The agents and their playbooks: how the AI should greet, qualify, answer and hand over.',
            ],
            'ai_agent.sessions' => [
                'label' => 'AI Agent live conversations', 'module' => 'ai_agent', 'base' => '/api/v1/wa-agent/sessions',
                'ops' => ['list' => ['GET', '/', 'read'], 'get' => ['GET', '/{id}', 'read']],
                'actions' => [
                    'close' => ['POST', '/{id}/close', 'write'], 'transfer' => ['POST', '/{id}/transfer', 'write'],
                    'stats' => ['GET', '^/wa-agent/stats', 'read', 'collection'],
                ],
                'hint' => 'The conversations the AI is handling right now. "close" ends one; "transfer" hands it to a person. "stats" gives the figures.',
            ],
            'ai_agent.logs' => [
                'label' => 'AI Agent logs', 'module' => 'ai_agent', 'base' => '/api/v1/wa-agent/automations',
                'ops' => ['list' => ['GET', '/logs', 'read', 'collection']], 'hint' => 'What the AI Agent\'s automations did and when. Filter in params (page, status, date).',
            ],
            'ai_agent.settings' => [
                'label' => 'AI Agent settings and AI config', 'module' => 'ai_agent', 'base' => '/api/v1/wa-agent', 'singleton' => true,
                'ops' => ['get' => ['GET', '/ai-settings', 'read'], 'update' => ['POST', '/config', 'write']],
                'actions' => [
                    'models' => ['GET', '/available-models', 'read', 'collection'], 'schedule' => ['GET', '/ai-schedule', 'read', 'collection'],
                    'set_wa_schedule' => ['PATCH', '/ai-schedule/wa/{session}', 'write', 'collection'], 'set_instagram_schedule' => ['PATCH', '/ai-schedule/instagram/{account}', 'write', 'collection'],
                ],
                'path' => ['session' => 'the WhatsApp session id', 'account' => 'the Instagram account id'],
                'hint' => 'Which AI provider and model the agent uses (update takes ai_provider, ai_model and saved key ids; raw API keys are set in the portal), and when the AI answers on each number or account.',
            ],
            'ai_agent.tester' => [
                'label' => 'AI Agent chat tester', 'module' => 'ai_agent', 'base' => '/api/v1/wa-agent', 'singleton' => true,
                'ops' => [],
                'actions' => ['ask' => ['POST', '/ask', 'write', 'collection'], 'voice_test' => ['POST', '/voice-test', 'write', 'collection']],
                'hint' => 'Try the agent without messaging a customer: "ask" sends a test message through the agent and returns its answer. Uses AI credits.',
            ],
            'ai_agent.lead_intelligence' => [
                'label' => 'AI lead intelligence', 'module' => 'ai_agent', 'base' => '/api/v1/meta-ai',
                'ops' => ['list' => ['GET', '/analyses', 'read'], 'get' => ['GET', '/analyses/{id}', 'read']],
                'actions' => [
                    'scores' => ['GET', '/lead-scores', 'read', 'collection'], 'stats' => ['GET', '/stats', 'read', 'collection'],
                    'hot_alerts' => ['GET', '/hot-lead-alerts', 'read', 'collection'], 'conversion_events' => ['GET', '/conversion-events', 'read', 'collection'],
                    'config' => ['GET', '/config', 'read', 'collection'], 'save_config' => ['POST', '/config', 'write', 'collection'],
                    'analyze_now' => ['POST', '/analyze-now/{id}', 'write'], 'test_analysis' => ['POST', '/test-analysis', 'write', 'collection'],
                    'contact_profile' => ['GET', '^/contacts/{id}/intelligence', 'read'],
                ],
                'hint' => 'AI scoring of leads: scores, hot-lead alerts and each contact\'s analysis. For "get", "analyze_now" and "contact_profile" the id is the CONTACT id. analyze_now and test_analysis use AI credits.',
            ],

            // ── CRM ──────────────────────────────────────────────────────────────────────────────────────────
            'crm.dashboard' => [
                'label' => 'CRM dashboard', 'module' => 'crm', 'base' => '/api/v1/crm/dashboard', 'singleton' => true,
                'ops' => ['get' => ['GET', '/', 'read']], 'hint' => 'The CRM dashboard summary.',
            ],
            'crm.contacts' => [
                'label' => 'CRM contacts', 'module' => 'crm', 'base' => '/api/v1/contacts',
                'ops' => $crud('PUT'),
                'actions' => [
                    'block' => ['POST', '/{id}/block', 'write'], 'unblock' => ['POST', '/{id}/unblock', 'write'],
                    'opt_in' => ['PATCH', '/{id}/opt-in', 'write'], 'opt_out' => ['PATCH', '/{id}/opt-out', 'write'],
                    'merge' => ['POST', '/{id}/merge', 'write'], 'compare' => ['GET', '/{id}/compare/{other}', 'read'],
                    'leads' => ['GET', '/{id}/leads', 'read'], 'campaigns' => ['GET', '/{id}/campaigns', 'read'], 'referrals' => ['GET', '/{id}/referrals', 'read'],
                    'set_labels' => ['POST', '/{id}/labels', 'write'], 'remove_label' => ['DELETE', '/{id}/labels/{label}', 'write'],
                    'by_labels' => ['POST', '/by-labels', 'read', 'collection'], 'bulk_delete' => ['POST', '/bulk-delete', 'delete', 'collection'],
                ],
                'path' => ['other' => 'the second contact id, for "compare"', 'label' => 'the label id, for "remove_label"'],
                'hint' => 'Your contacts. "merge" folds a duplicate contact into this one; "compare" shows two side by side. File import and export are done in the portal.',
            ],
            'crm.labels' => [
                'label' => 'CRM labels', 'module' => 'crm', 'base' => '/api/v1/labels',
                'ops' => $crud('PUT'),
                'actions' => ['add_contacts' => ['POST', '/{id}/contacts', 'write'], 'remove_contacts' => ['POST', '/{id}/contacts/remove', 'write']],
                'hint' => 'Contact labels (tags), and putting contacts on or off a label.',
            ],
            'crm.deals' => [
                'label' => 'CRM deals pipeline', 'module' => 'crm', 'base' => '/api/v1/crm/deals',
                'choices' => ['contact_id' => 'crm.contacts'],
                'ops' => $crud('PATCH'),
                'actions' => ['board' => ['GET', '/board', 'read', 'collection'], 'move_stage' => ['PATCH', '/{id}/stage', 'write']],
                'hint' => 'Deals and their pipeline stages. "board" shows every stage with its deals; move_stage moves one.',
            ],
            'crm.segments' => [
                'label' => 'CRM segments', 'module' => 'crm', 'base' => '/api/v1/crm/segments',
                'ops' => ['list' => ['GET', '/', 'read'], 'create' => ['POST', '/', 'write'], 'update' => ['PATCH', '/{id}', 'write'], 'delete' => ['DELETE', '/{id}', 'delete']],
                'actions' => ['preview' => ['POST', '/preview', 'read', 'collection']],
                'hint' => 'Saved groups of contacts by rules. "preview" shows who a set of rules would match.',
            ],
            'crm.blacklist' => [
                'label' => 'CRM blacklist', 'module' => 'crm', 'base' => '/api/v1/blacklist',
                'ops' => ['list' => ['GET', '/', 'read'], 'create' => ['POST', '/', 'write'], 'delete' => ['DELETE', '/{id}', 'delete']],
                'actions' => ['check' => ['GET', '/check', 'read', 'collection']],
                'hint' => 'Numbers that must never be messaged. "check" tells whether a number is on it.',
            ],

            // ── Leads ────────────────────────────────────────────────────────────────────────────────────────
            'leads.dashboard' => [
                'label' => 'Leads dashboard', 'module' => 'leads', 'base' => '/api/v1/leads/dashboard', 'singleton' => true,
                'ops' => ['get' => ['GET', '/', 'read']], 'hint' => 'The Leads dashboard summary.',
            ],
            'leads.leads' => [
                'choices' => ['user_id' => 'staff.staff', 'assigned_to' => 'staff.staff'],
                'label' => 'Leads', 'module' => 'leads', 'base' => '/api/v1/leads',
                'ops' => $crud('PUT'),
                'actions' => [
                    'assign' => ['POST', '/{id}/assign', 'write'], 'claim' => ['POST', '/{id}/claim', 'write'], 'star' => ['PUT', '/{id}/star', 'write'],
                    'set_categories' => ['PUT', '/{id}/categories', 'write'], 'set_cost' => ['PUT', '/{id}/cost', 'write'], 'set_referrer' => ['PUT', '/{id}/referrer', 'write'],
                    'activities' => ['GET', '/{id}/activities', 'read'], 'add_activity' => ['POST', '/{id}/activities', 'write'],
                    'notes' => ['GET', '/{id}/notes', 'read'], 'add_note' => ['POST', '/{id}/notes', 'write'], 'delete_note' => ['DELETE', '/{id}/notes/{event}', 'delete'],
                    'events' => ['GET', '/{id}/events', 'read'], 'campaigns' => ['GET', '/{id}/campaigns', 'read'], 'chats' => ['GET', '/{id}/chats', 'read'],
                    'wa_chat' => ['GET', '/{id}/wa-chat', 'read'], 'send_wa_chat' => ['POST', '/{id}/wa-chat/send', 'send'],
                    'installments' => ['GET', '/{id}/installments', 'read'], 'installment_plan' => ['POST', '/{id}/installments/plan', 'write'],
                    'add_visit' => ['POST', '/{id}/visits', 'write'], 'crm_sync' => ['POST', '/{id}/crm-sync', 'write'],
                    'bulk_assign' => ['POST', '/bulk-assign', 'write', 'collection'], 'bulk_reassign' => ['POST', '/bulk-reassign', 'write', 'collection'],
                    'bulk_status' => ['POST', '/bulk-status', 'write', 'collection'], 'bulk_delete' => ['POST', '/bulk-delete', 'delete', 'collection'],
                    'auto_assign' => ['POST', '/auto-assign', 'write', 'collection'], 'recall' => ['POST', '/recall', 'write', 'collection'],
                    'rebalance' => ['POST', '/rebalance', 'write', 'collection'], 'hand_over' => ['POST', '/hand-over', 'write', 'collection'],
                    'sources' => ['GET', '/sources', 'read', 'collection'], 'origins' => ['GET', '/origins', 'read', 'collection'],
                    'recipients' => ['GET', '/recipients', 'read', 'collection'], 'sidebar_counts' => ['GET', '/sidebar-counts', 'read', 'collection'],
                ],
                'path' => ['event' => 'the note id, for "delete_note"'],
                'hint' => 'Leads. Filter lists in params (stage, assigned, unassigned, search, today follow-ups …). Assigning and bulk actions are company-wide and follow the portal rules. send_wa_chat messages the customer on WhatsApp.',
            ],
            'leads.deleted' => [
                'label' => 'Deleted leads', 'module' => 'leads', 'base' => '/api/v1/leads/deleted',
                'ops' => ['list' => ['GET', '/', 'read'], 'get' => ['GET', '/{id}', 'read']],
                'actions' => ['restore' => ['POST', '/restore', 'write', 'collection'], 'purge' => ['POST', '/purge', 'delete', 'collection']],
                'hint' => 'Leads in the bin. "restore" brings them back; "purge" removes them for good.',
            ],
            'leads.held' => [
                'label' => 'Lead review (held)', 'module' => 'leads', 'base' => '/api/v1/leads/held',
                'ops' => ['list' => ['GET', '/', 'read']],
                'actions' => ['move' => ['POST', '/move', 'write', 'collection'], 'discard' => ['POST', '/discard', 'delete', 'collection']],
                'hint' => 'New contacts waiting for a team head to approve them as leads. "move" turns them into leads; "discard" drops them.',
            ],
            'leads.verification' => [
                'label' => 'Verify leads', 'module' => 'leads', 'base' => '/api/v1/leads/verification',
                'ops' => ['list' => ['GET', '/', 'read']],
                'actions' => ['approve' => ['POST', '/approve', 'write', 'collection'], 'reject' => ['POST', '/reject', 'write', 'collection'], 'revoke' => ['POST', '/revoke', 'write', 'collection']],
                'hint' => 'Leads waiting for verification (for example a paid enrolment). Needs the "verify leads" permission in your role.',
            ],
            'leads.stages' => [
                'label' => 'Lead stages', 'module' => 'leads', 'base' => '/api/v1/leads/stages',
                'ops' => ['list' => ['GET', '/', 'read'], 'create' => ['POST', '/', 'write'], 'update' => ['PATCH', '/{id}', 'write'], 'delete' => ['DELETE', '/{id}', 'delete']],
                'actions' => ['reorder' => ['PUT', '/order', 'write', 'collection']],
                'hint' => 'The stages a lead moves through.',
            ],
            'leads.priorities' => [
                'label' => 'Lead priorities', 'module' => 'leads', 'base' => '/api/v1/leads/priorities',
                'ops' => ['list' => ['GET', '/', 'read'], 'create' => ['POST', '/', 'write'], 'update' => ['PATCH', '/{id}', 'write'], 'delete' => ['DELETE', '/{id}', 'delete']],
                'actions' => ['reorder' => ['PUT', '/order', 'write', 'collection']],
                'hint' => 'Lead priority levels.',
            ],
            'leads.categories' => [
                'label' => 'Lead categories', 'module' => 'leads', 'base' => '/api/v1/lead-categories',
                'ops' => $crud('PUT'),
                'actions' => [
                    'reorder' => ['POST', '/reorder', 'write', 'collection'], 'assign' => ['POST', '/assign', 'write', 'collection'], 'sync_from_nodes' => ['POST', '/sync-from-nodes', 'write', 'collection'],
                    'contacts' => ['GET', '/{id}/contacts', 'read'], 'add_contacts' => ['POST', '/{id}/contacts', 'write'],
                    'remove_contact' => ['DELETE', '/{id}/contacts/{contact}', 'write'], 'assign_leads' => ['POST', '/{id}/assign-leads', 'write'],
                    'flow_hits' => ['GET', '/{id}/flow-hits', 'read'], 'convert_flow_hits' => ['POST', '/{id}/flow-hits/convert', 'write'],
                ],
                'path' => ['contact' => 'the contact id, for "remove_contact"'],
                'hint' => 'Lead categories (interests), the contacts in each and the flow hits that put them there.',
            ],
            'leads.follow_up_cover' => [
                'label' => 'Follow-up cover', 'module' => 'leads', 'base' => '/api/v1/leads/follow-up-cover',
                'ops' => ['list' => ['GET', '/', 'read']], 'actions' => ['switch' => ['POST', '/switch', 'write', 'collection']],
                'hint' => 'Who covers whose follow-ups, and switching the cover.',
            ],
            'leads.switch_requests' => [
                'choices' => ['to_staff_id' => 'staff.staff', 'staff_id' => 'staff.staff'],
                'label' => 'Lead switch requests', 'module' => 'leads', 'base' => '/api/v1/leads/switch-requests',
                'ops' => ['list' => ['GET', '/', 'read'], 'create' => ['POST', '/', 'write']],
                'actions' => ['review' => ['POST', '/{id}/review', 'write'], 'cancel' => ['DELETE', '/{id}', 'write']],
                'hint' => 'Requests to switch a lead to another staff member: raise one, cancel yours, or review (approve / reject) as a manager.',
            ],
            'leads.installments' => [
                'label' => 'Lead installments', 'module' => 'leads', 'base' => '/api/v1/installments',
                'ops' => ['list' => ['GET', '/', 'read']],
                'actions' => [
                    'settings' => ['GET', '/settings', 'read', 'collection'], 'save_settings' => ['PUT', '/settings', 'write', 'collection'],
                    'edit' => ['PATCH', '/{id}', 'write'], 'followup' => ['POST', '/{id}/followup', 'write'], 'pay' => ['POST', '/{id}/pay', 'write'], 'waive' => ['POST', '/{id}/waive', 'write'],
                    'reverse' => ['POST', '/payments/{payment}/reverse', 'write', 'collection'], 'bulk_assign' => ['POST', '/bulk-assign', 'write', 'collection'],
                ],
                'path' => ['payment' => 'the payment id, for "reverse"'],
                'hint' => 'Installment plans and payments. "pay", "waive" and "reverse" change money records, so confirm before running them.',
            ],
            'leads.api_tokens' => [
                'label' => 'Lead API integration tokens', 'module' => 'leads', 'base' => '/api/v1/leads/api-tokens',
                'ops' => ['list' => ['GET', '/', 'read'], 'create' => ['POST', '/', 'write'], 'update' => ['PATCH', '/{id}', 'write'], 'delete' => ['DELETE', '/{id}', 'delete']],
                'actions' => ['logs' => ['GET', '/{id}/logs', 'read'], 'leads' => ['GET', '/leads', 'read', 'collection'], 'regenerate' => ['POST', '/{id}/regenerate', 'write']],
                'hint' => 'Access tokens other systems use to push leads. The token itself is never shown here: create or regenerate one, then copy it from the portal.',
            ],
            'leads.sources' => [
                'label' => 'Lead sources', 'module' => 'leads', 'base' => '/api/v1/lead-assignment-rules/sources',
                'ops' => ['list' => ['GET', '/', 'read'], 'update' => ['PUT', '/', 'write']],
                'actions' => [
                    'update_account' => ['PUT', '/accounts', 'write', 'collection'], 'campaigns' => ['GET', '/campaigns', 'read', 'collection'],
                    'update_campaign' => ['PUT', '/campaigns', 'write', 'collection'], 'bulk_campaigns' => ['PUT', '/campaigns/bulk', 'write', 'collection'],
                    'sheet' => ['GET', '^/lead-assignment-rules/sheet', 'read', 'collection'], 'update_sheet' => ['PUT', '^/lead-assignment-rules/sheet', 'write', 'collection'],
                ],
                'hint' => 'Which sources, accounts and campaigns are switched on for lead capture. A source that is OFF captures nothing and notifies nobody.',
            ],
            'leads.assignment_rules' => [
                'label' => 'Lead assignment rules', 'module' => 'leads', 'base' => '/api/v1/lead-assignment-rules', 'singleton' => true,
                'ops' => ['get' => ['GET', '/', 'read'], 'update' => ['POST', '/', 'write']],
                'actions' => [
                    'routing' => ['GET', '/routing', 'read', 'collection'], 'create_routing' => ['POST', '/routing', 'write', 'collection'],
                    'update_routing' => ['PUT', '/routing/{id}', 'write'], 'delete_routing' => ['DELETE', '/routing/{id}', 'delete'],
                    'run_now' => ['POST', '/run-now', 'write', 'collection'], 'runs' => ['GET', '/runs', 'read', 'collection'],
                    'staff_limits' => ['PATCH', '/staff/{staff}/limits', 'write', 'collection'],
                ],
                'path' => ['staff' => 'the staff user id, for "staff_limits"'],
                'hint' => 'Auto-assign switch, routing method (weighted or round robin), the weighted factors as tick boxes (availability, capacity, performance, workload, reply speed, idle time: weight_* fields, 0 = not considered, ticked ones add up to 100), how long the top scorer gets to accept (notification_timeout_seconds), notification mode (uber = notify one at a time with accept / decline, auto = assign directly and notify, silent = assign directly and tell nobody), the round robin tick boxes (rr_check_available, rr_check_load, rr_check_idle), the rules for everyone (use_staff_weightage, skip_absent_staff, assign_outside_hours = false means only inside working hours, duplicate_action = assign_same_staff means repeat customers go to their previous agent) and who may receive leads; category and campaign routing rules; run now; per-staff lead limits. With auto-assign OFF nothing is assigned and nobody is notified.',
            ],
            'leads.assignments' => [
                'choices' => ['staff_id' => 'staff.staff'],
                'label' => 'Lead assignment queues', 'module' => 'leads', 'base' => '/api/v1/lead-assignments',
                'ops' => ['list' => ['GET', '/', 'read'], 'get' => ['GET', '/{id}', 'read'], 'create' => ['POST', '/', 'write'], 'update' => ['PUT', '/{id}', 'write']],
                'actions' => [
                    'stats' => ['GET', '/stats', 'read', 'collection'], 'accept' => ['POST', '/{id}/accept', 'write'], 'decline' => ['POST', '/{id}/decline', 'write'],
                    'complete' => ['POST', '/{id}/complete', 'write'], 'restore' => ['POST', '/{id}/restore', 'write'], 'transfer' => ['POST', '/{id}/transfer', 'write'],
                ],
                'hint' => 'Assignments waiting for staff: accept, decline, complete, restore or transfer one.',
            ],
            'leads.logs' => [
                'label' => 'Lead logs', 'module' => 'leads', 'base' => '/api/v1/leads/logs', 'singleton' => true,
                'ops' => ['get' => ['GET', '/', 'read']], 'hint' => 'The lead activity log. Filter in params (lead, user, date, type).',
            ],
            'leads.staff_overview' => [
                'label' => 'Leads by staff', 'module' => 'leads', 'base' => '/api/v1/leads/staff-overview',
                'ops' => ['list' => ['GET', '/', 'read'], 'get' => ['GET', '/{id}', 'read']],
                'actions' => ['summary' => ['GET', '/summary', 'read', 'collection'], 'work' => ['GET', '/{id}/work', 'read']],
                'hint' => 'How many leads each staff member holds and how they are working them. The id is the staff user id.',
            ],
            'leads.quick_messages' => [
                'label' => 'Lead quick messages', 'module' => 'leads', 'base' => '/api/v1/leads/quick-messages',
                'ops' => ['list' => ['GET', '/', 'read'], 'create' => ['POST', '/', 'write'], 'update' => ['PUT', '/{id}', 'write'], 'delete' => ['DELETE', '/{id}', 'delete']],
                'hint' => 'Saved reply snippets staff use when messaging leads.',
            ],
            'leads.saved_reports' => [
                'label' => 'Saved lead reports', 'module' => 'leads', 'base' => '/api/v1/leads/saved-reports',
                'ops' => ['list' => ['GET', '/', 'read'], 'create' => ['POST', '/', 'write'], 'update' => ['PATCH', '/{id}', 'write'], 'delete' => ['DELETE', '/{id}', 'delete']],
                'hint' => 'Report filters you saved.',
            ],
            'leads.reports' => [
                'label' => 'Lead reports and summary', 'module' => 'leads', 'base' => '/api/v1/leads/reports', 'singleton' => true,
                'ops' => [],
                'actions' => [
                    'summary' => ['GET', '/summary', 'read', 'collection'], 'funnel' => ['GET', '/funnel', 'read', 'collection'], 'trends' => ['GET', '/trends', 'read', 'collection'],
                    'sources' => ['GET', '/sources', 'read', 'collection'], 'channels' => ['GET', '/channels', 'read', 'collection'], 'campaigns' => ['GET', '/campaigns', 'read', 'collection'],
                    'staff' => ['GET', '/staff', 'read', 'collection'], 'performance' => ['GET', '/performance', 'read', 'collection'], 'discipline' => ['GET', '/discipline', 'read', 'collection'],
                    'lost_reasons' => ['GET', '/lost-reasons', 'read', 'collection'], 'rejected' => ['GET', '/rejected', 'read', 'collection'], 'deleted' => ['GET', '/deleted', 'read', 'collection'],
                    'scheduled' => ['GET', '/scheduled', 'read', 'collection'], 'verification' => ['GET', '/verification', 'read', 'collection'], 'source_revenue' => ['GET', '/source-revenue', 'read', 'collection'],
                    'overview' => ['GET', '^/leads/summary', 'read', 'collection'], 'analytics' => ['GET', '^/leads/analytics', 'read', 'collection'],
                ],
                'hint' => 'Lead reports. Pass the date range and filters in params (from, to, staff, source …). "overview" is the Leads Summary page.',
            ],

            // ── Tasks ────────────────────────────────────────────────────────────────────────────────────────
            'tasks.dashboard' => [
                'label' => 'Tasks dashboard', 'module' => 'tasks', 'base' => '/api/v1/tasks/dashboard', 'singleton' => true,
                'ops' => ['get' => ['GET', '/', 'read']], 'hint' => 'The Tasks dashboard summary.',
            ],
            'tasks.tasks' => [
                'choices' => ['assigned_to' => 'staff.staff'],
                'label' => 'Tasks', 'module' => 'tasks', 'base' => '/api/v1/tasks',
                'ops' => ['list' => ['GET', '/', 'read'], 'create' => ['POST', '/', 'write'], 'update' => ['PATCH', '/{id}', 'write'], 'delete' => ['DELETE', '/{id}', 'delete']],
                'actions' => ['toggle' => ['POST', '/{id}/toggle', 'write'], 'bulk' => ['POST', '/bulk', 'write', 'collection']],
                'hint' => 'To-dos and scheduled work (calls, emails, WhatsApp, meetings). List with params: tab = todo | scheduled, and mine / by_me = 1 to limit to your own. "toggle" marks one done or open; "bulk" does the same to many (ids, action, and assigned_to for reassign).',
            ],
            'tasks.followups' => [
                'choices' => ['assigned_to' => 'staff.staff'],
                'label' => 'Follow-ups', 'module' => 'tasks', 'base' => '/api/v1/tasks', 'query' => ['tab' => 'followup'],
                'ops' => ['list' => ['GET', '/', 'read'], 'create' => ['POST', '/', 'write'], 'update' => ['PATCH', '/{id}', 'write'], 'delete' => ['DELETE', '/{id}', 'delete']],
                'actions' => ['toggle' => ['POST', '/{id}/toggle', 'write']],
                'hint' => 'Follow-ups with a lead or contact. Create them with type "followup". Use mine = 1 or by_me = 1 in params to limit to yours.',
            ],
            'tasks.calendar' => [
                'label' => 'Task calendar', 'module' => 'tasks', 'base' => '/api/v1/tasks/calendar-events',
                'ops' => ['list' => ['GET', '/', 'read'], 'create' => ['POST', '/', 'write'], 'update' => ['PATCH', '/{id}', 'write'], 'delete' => ['DELETE', '/{id}', 'delete']],
                'actions' => ['complete' => ['POST', '/{id}/complete', 'write'], 'no_show' => ['POST', '/{id}/no-show', 'write']],
                'hint' => 'Calendar events and appointments. "complete" and "no_show" record how one ended.',
            ],

            // ── Sales performance (HR module) ────────────────────────────────────────────────────────────────
            'sales.dashboard' => [
                'label' => 'Sales performance dashboard', 'module' => 'hr', 'base' => '/api/v1/hr/dashboard/sales-me', 'singleton' => true,
                'ops' => ['get' => ['GET', '/', 'read']], 'hint' => 'Your own sales performance summary.',
            ],
            'sales.my_target' => [
                'label' => 'My target', 'module' => 'hr', 'base' => '/api/v1/hr/sales/me', 'singleton' => true,
                'ops' => ['get' => ['GET', '/', 'read']], 'hint' => 'Your sales target and progress for a month. Pass month (YYYY-MM) in params.',
            ],
            'sales.activity' => [
                'label' => 'Sales activity', 'module' => 'hr', 'base' => '/api/v1/hr/sales-activity', 'singleton' => true,
                'ops' => [],
                'actions' => [
                    'me' => ['GET', '/me', 'read', 'collection'], 'team' => ['GET', '/team', 'read', 'collection'], 'staff' => ['GET', '/staff/{id}', 'read'],
                    'targets' => ['GET', '/targets', 'read', 'collection'], 'save_targets' => ['PUT', '/targets', 'write', 'collection'],
                    'reset_targets' => ['DELETE', '/targets/{user}', 'write', 'collection'],
                ],
                'path' => ['user' => 'the staff user id, for "reset_targets"'],
                'hint' => 'Sales activity: your own, the team\'s, and one staff member\'s (id = staff user id), plus the activity targets and resetting a person\'s targets to the default.',
            ],
            'sales.sales' => [
                'label' => 'Sales', 'module' => 'hr', 'base' => '/api/v1/hr/sales',
                'ops' => ['list' => ['GET', '/', 'read'], 'create' => ['POST', '/', 'write'], 'delete' => ['DELETE', '/{id}', 'delete']],
                'actions' => ['summary' => ['GET', '/summary', 'read', 'collection'], 'mine' => ['GET', '/me', 'read', 'collection']],
                'hint' => 'Recorded sales (enrolments, orders) per staff member. Filter in params (month, staff).',
            ],
            'sales.incentives' => [
                'label' => 'Sales incentives', 'module' => 'hr', 'base' => '/api/v1/hr/incentives',
                'ops' => ['list' => ['GET', '/', 'read'], 'create' => ['POST', '/', 'write'], 'update' => ['PATCH', '/{id}', 'write'], 'delete' => ['DELETE', '/{id}', 'delete']],
                'hint' => 'Incentive payouts earned by staff. These feed payroll, so confirm amounts before creating or changing one.',
            ],
            'sales.incentive_rules' => [
                'label' => 'Incentive rules', 'module' => 'hr', 'base' => '/api/v1/hr/incentive-rules',
                'ops' => ['list' => ['GET', '/', 'read'], 'create' => ['POST', '/', 'write'], 'update' => ['PATCH', '/{id}', 'write'], 'delete' => ['DELETE', '/{id}', 'delete']],
                'actions' => ['categories' => ['GET', '^/hr/incentive-categories', 'read', 'collection']],
                'hint' => 'How incentives are calculated. "categories" lists the categories a rule can use.',
            ],
            'sales.installment_rules' => [
                'label' => 'Installment rules', 'module' => 'hr', 'base' => '/api/v1/installments/settings', 'singleton' => true,
                'ops' => ['get' => ['GET', '/', 'read'], 'update' => ['PUT', '/', 'write']],
                'hint' => 'The company-wide rules for installment plans (who can approve, reminders, grace). The same settings as the Installment Rules page.',
            ],

            // ── HR (personal attendance punches - clock in / out, breaks - are NOT reachable: the portal checks location and selfie) ──
            'hr.overview' => [
                'label' => 'HR overview and dashboards', 'module' => 'hr', 'base' => '/api/v1/hr', 'singleton' => true,
                'ops' => ['get' => ['GET', '/overview', 'read']],
                'actions' => ['dashboard' => ['GET', '/dashboard', 'read', 'collection'], 'my_dashboard' => ['GET', '/dashboard/me', 'read', 'collection'], 'my_day' => ['GET', '/my-day', 'read', 'collection'], 'team_day' => ['GET', '/team-day', 'read', 'collection']],
                'hint' => 'HR overview, the HR dashboard, your own day and the team\'s day.',
            ],
            'hr.attendance' => [
                'label' => 'HR attendance', 'module' => 'hr', 'base' => '/api/v1/hr/attendance',
                'ops' => ['list' => ['GET', '/', 'read'], 'create' => ['POST', '/', 'write'], 'update' => ['PATCH', '/{id}', 'write'], 'delete' => ['DELETE', '/{id}', 'delete']],
                'actions' => [
                    'register' => ['GET', '/register', 'read', 'collection'], 'payroll' => ['GET', '/payroll', 'read', 'collection'],
                    'me' => ['GET', '/me', 'read', 'collection'], 'my_calendar' => ['GET', '/me/calendar', 'read', 'collection'], 'my_history' => ['GET', '/me/history', 'read', 'collection'],
                    'regularizations' => ['GET', '/regularizations', 'read', 'collection'], 'regularize' => ['POST', '/regularize', 'write', 'collection'],
                    'review_regularization' => ['POST', '/regularizations/{id}/review', 'write'],
                    'reopen_requests' => ['GET', '/reopen-requests', 'read', 'collection'], 'request_reopen' => ['POST', '/request-reopen', 'write', 'collection'], 'reopen' => ['POST', '/{id}/reopen', 'write'],
                    'overtime' => ['GET', '/overtime', 'read', 'collection'], 'review_overtime' => ['POST', '/{id}/overtime', 'write'], 'bulk_overtime' => ['POST', '/overtime/bulk', 'write', 'collection'],
                ],
                'hint' => 'Attendance entries, the register, approvals (regularizations, reopen requests, overtime) and your own history. Filter in params (date, month, staff). Clocking in or out and starting a break are done by the person in the portal or app, not through the AI connector.',
            ],
            'hr.day_reports' => [
                'label' => 'HR day reports', 'module' => 'hr', 'base' => '/api/v1/hr/day-report', 'singleton' => true,
                'ops' => ['get' => ['GET', '/', 'read'], 'create' => ['POST', '/', 'write']],
                'actions' => ['team' => ['GET', '^/hr/day-reports', 'read', 'collection']],
                'hint' => 'Your own end-of-day report (read or submit) and, for managers, the team\'s reports.',
            ],
            'hr.leave' => [
                'label' => 'HR leave requests', 'module' => 'hr', 'base' => '/api/v1/hr/leave',
                'ops' => ['list' => ['GET', '/', 'read'], 'create' => ['POST', '/', 'write']],
                'actions' => [
                    'cancel' => ['POST', '/{id}/cancel', 'write'], 'review' => ['POST', '/{id}/review', 'write'],
                    'calendar' => ['GET', '/calendar', 'read', 'collection'], 'types' => ['GET', '/types', 'read', 'collection'], 'balances' => ['GET', '^/hr/leave-balances', 'read', 'collection'],
                    'encashments' => ['GET', '/encashments', 'read', 'collection'], 'request_encashment' => ['POST', '/encashments', 'write', 'collection'], 'review_encashment' => ['POST', '/encashments/{id}/review', 'write'],
                    'comp_offs' => ['GET', '^/hr/comp-off', 'read', 'collection'], 'request_comp_off' => ['POST', '^/hr/comp-off', 'write', 'collection'], 'review_comp_off' => ['POST', '^/hr/comp-off/{id}/review', 'write'],
                ],
                'hint' => 'Leave: apply, cancel, approve or reject, the leave calendar, balances, encashments and comp-offs. Approving needs the leave-approval permission in your role.',
            ],
            'hr.leave_types' => [
                'label' => 'HR leave types', 'module' => 'hr', 'base' => '/api/v1/hr/leave-types',
                'ops' => ['list' => ['GET', '/', 'read'], 'create' => ['POST', '/', 'write'], 'update' => ['PATCH', '/{id}', 'write'], 'delete' => ['DELETE', '/{id}', 'delete']], 'hint' => 'Leave types and their rules.',
            ],
            'hr.break_types' => [
                'label' => 'HR break types', 'module' => 'hr', 'base' => '/api/v1/hr/break-types',
                'ops' => ['list' => ['GET', '/', 'read'], 'create' => ['POST', '/', 'write'], 'update' => ['PATCH', '/{id}', 'write'], 'delete' => ['DELETE', '/{id}', 'delete']], 'hint' => 'Break types (lunch, tea …).',
            ],
            'hr.shifts' => [
                'label' => 'HR shifts', 'module' => 'hr', 'base' => '/api/v1/hr/shifts',
                'ops' => ['list' => ['GET', '/', 'read'], 'create' => ['POST', '/', 'write'], 'update' => ['PATCH', '/{id}', 'write'], 'delete' => ['DELETE', '/{id}', 'delete']], 'hint' => 'Work shifts.',
            ],
            'hr.office' => [
                'label' => 'HR office details and settings', 'module' => 'hr', 'base' => '/api/v1/hr/settings', 'singleton' => true,
                'ops' => ['get' => ['GET', '/', 'read'], 'update' => ['PUT', '/', 'write']], 'hint' => 'Office details, working hours, attendance rules and other HR settings.',
            ],
            'hr.staff_profiles' => [
                'label' => 'HR staff setup', 'module' => 'hr', 'base' => '/api/v1/hr/staff-profiles',
                'ops' => ['list' => ['GET', '/', 'read'], 'update' => ['PUT', '/{id}', 'write']], 'hint' => 'Each staff member\'s HR setup (shift, salary basis, leave policy). For update the id is the staff user id.',
            ],
            'hr.employees' => [
                'label' => 'HR employee profiles', 'module' => 'hr', 'base' => '/api/v1/hr/employees',
                'ops' => ['get' => ['GET', '/{id}', 'read'], 'update' => ['PATCH', '/{id}', 'write']], 'hint' => 'One employee\'s profile. The id is the staff user id.',
            ],
            'hr.staff_availability' => [
                'label' => 'HR staff availability', 'module' => 'hr', 'base' => '/api/v1/staff/availability',
                'ops' => ['list' => ['GET', '/', 'read']], 'actions' => ['toggle' => ['POST', '/toggle', 'write', 'collection']],
                'hint' => 'Who is available to receive leads, and switching a person on or off.',
            ],
            'hr.payroll' => [
                'label' => 'HR payroll', 'module' => 'hr', 'base' => '/api/v1/hr/payroll',
                'ops' => ['list' => ['GET', '/runs', 'read', 'collection'], 'get' => ['GET', '/runs/{id}', 'read'], 'create' => ['POST', '/runs', 'write', 'collection'], 'update' => ['PATCH', '/runs/{id}', 'write'], 'delete' => ['DELETE', '/runs/{id}', 'delete']],
                'actions' => [
                    'review' => ['POST', '/runs/{id}/review', 'write'], 'release' => ['POST', '/runs/{id}/release', 'write'], 'reopen' => ['POST', '/runs/{id}/reopen', 'write'],
                    'report' => ['GET', '/runs/{id}/report', 'read'], 'compare_accounts' => ['GET', '/runs/{id}/compare-accounts', 'read'], 'statutory' => ['GET', '/runs/{id}/statutory', 'read'], 'ecr' => ['GET', '/runs/{id}/ecr', 'read'], 'esi' => ['GET', '/runs/{id}/esi', 'read'],
                    'supplementary' => ['POST', '/runs/supplementary', 'write', 'collection'], 'update_item' => ['PATCH', '/items/{id}', 'write'],
                    'me' => ['GET', '/me', 'read', 'collection'], 'my_history' => ['GET', '/me/history', 'read', 'collection'],
                ],
                'hint' => 'Payroll runs: generate (create), edit, review, release, reopen, and the reports. Releasing a run pays staff, so confirm the month and totals first.',
            ],
            'hr.expense_claims' => [
                'label' => 'HR expense claims', 'module' => 'hr', 'base' => '/api/v1/expense-claims',
                'ops' => ['list' => ['GET', '/', 'read'], 'create' => ['POST', '/', 'write']],
                'actions' => ['cancel' => ['POST', '/{id}/cancel', 'write'], 'review' => ['POST', '/{id}/review', 'write']],
                'hint' => 'Expense claims: submit, cancel yours, or approve and reject as a manager. Receipt files are viewed in the portal.',
            ],
            'hr.checklists' => [
                'label' => 'HR onboarding and exit checklists', 'module' => 'hr', 'base' => '/api/v1/hr/checklists',
                'ops' => ['list' => ['GET', '/', 'read'], 'create' => ['POST', '/', 'write'], 'update' => ['PATCH', '/{id}', 'write'], 'delete' => ['DELETE', '/{id}', 'delete']],
                'actions' => ['settlement' => ['POST', '/{id}/settlement', 'write']], 'hint' => 'Onboarding and exit checklists, and the final settlement.',
            ],
            'hr.goals' => [
                'label' => 'HR goals', 'module' => 'hr', 'base' => '/api/v1/hr/goals',
                'ops' => ['list' => ['GET', '/', 'read'], 'create' => ['POST', '/', 'write'], 'update' => ['PATCH', '/{id}', 'write'], 'delete' => ['DELETE', '/{id}', 'delete']], 'hint' => 'Staff goals.',
            ],
            'hr.loans' => [
                'label' => 'HR loans and advances', 'module' => 'hr', 'base' => '/api/v1/hr/loans',
                'ops' => ['list' => ['GET', '/', 'read'], 'create' => ['POST', '/', 'write'], 'update' => ['PATCH', '/{id}', 'write'], 'delete' => ['DELETE', '/{id}', 'delete']], 'hint' => 'Staff loans and advances. They affect payroll, so confirm amounts.',
            ],
            'hr.documents' => [
                'label' => 'My HR documents', 'module' => 'hr', 'base' => '/api/v1/hr/documents/me',
                'ops' => ['list' => ['GET', '/', 'read'], 'delete' => ['DELETE', '/{id}', 'delete']], 'hint' => 'Your own HR documents. Uploading files is done in the portal.',
            ],

            // ── To-do, Team chat, Sticky notes, Short links ──────────────────────────────────────────────────
            'todo.items' => [
                'choices' => ['assigned_to' => 'staff.staff'],
                'label' => 'To-do list', 'module' => 'todo', 'base' => '/api/v1/crm/tasks', 'query' => ['tab' => 'todo'],
                'ops' => ['list' => ['GET', '/', 'read'], 'create' => ['POST', '/', 'write'], 'update' => ['PATCH', '/{id}', 'write'], 'delete' => ['DELETE', '/{id}', 'delete']],
                'actions' => ['toggle' => ['POST', '/{id}/toggle', 'write']],
                'hint' => 'Your own checklist. List with mine = 1 in params. Create with type "todo", a title, optional due_at and priority (low / medium / high), and assigned_to = your own user id. "toggle" ticks one off or reopens it.',
            ],
            'team_chat.chats' => [
                'label' => 'Team chat conversations', 'module' => 'team_chat', 'base' => '/api/v1/team-chat/chats',
                'ops' => ['list' => ['GET', '/', 'read'], 'get' => ['GET', '/{id}', 'read'], 'create' => ['POST', '/', 'write'], 'update' => ['PATCH', '/{id}', 'write'], 'delete' => ['DELETE', '/{id}', 'delete']],
                'actions' => [
                    'messages' => ['GET', '/{id}/messages', 'read'], 'send' => ['POST', '/{id}/messages', 'send'], 'read' => ['POST', '/{id}/read', 'write'],
                    'pins' => ['GET', '/{id}/pins', 'read'], 'media' => ['GET', '/{id}/media', 'read'], 'mute' => ['POST', '/{id}/mute', 'write'], 'hide' => ['POST', '/{id}/hide', 'write'],
                    'clear' => ['POST', '/{id}/clear', 'delete'],
                    'add_members' => ['POST', '/{id}/members', 'write'], 'remove_member' => ['DELETE', '/{id}/members/{user}', 'write'], 'set_member_role' => ['POST', '/{id}/members/{user}/role', 'write'],
                ],
                'path' => ['user' => 'the staff user id, for "remove_member" and "set_member_role"'],
                'hint' => 'Team chat: one-to-one chats and groups. "send" posts a message to colleagues as you; "messages" reads one.',
            ],
            'team_chat.messages' => [
                'label' => 'Team chat messages', 'module' => 'team_chat', 'base' => '/api/v1/team-chat/messages',
                'ops' => ['update' => ['PATCH', '/{id}', 'write'], 'delete' => ['DELETE', '/{id}', 'delete']],
                'actions' => [
                    'forward' => ['POST', '/{id}/forward', 'send'], 'pin' => ['POST', '/{id}/pin', 'write'], 'react' => ['POST', '/{id}/react', 'write'], 'star' => ['POST', '/{id}/star', 'write'],
                    'report' => ['POST', '/{id}/report', 'write'], 'info' => ['GET', '/{id}/info', 'read'], 'reactions' => ['GET', '/{id}/reactions', 'read'], 'original' => ['GET', '/{id}/original', 'read'],
                ],
                'hint' => 'One team chat message by its id: edit your own, delete, forward, pin, react, star, report, and see who read it.',
            ],
            'team_chat.directory' => [
                'label' => 'Team chat people and search', 'module' => 'team_chat', 'base' => '/api/v1/team-chat', 'singleton' => true,
                'ops' => [],
                'actions' => ['users' => ['GET', '/users', 'read', 'collection'], 'search' => ['GET', '/search', 'read', 'collection'], 'mentions' => ['GET', '/mentions', 'read', 'collection'], 'starred' => ['GET', '/starred', 'read', 'collection']],
                'hint' => 'Who you can chat with, searching messages, your @mentions and starred messages.',
            ],
            'team_chat.admin' => [
                'label' => 'Team chat administration', 'module' => 'team_chat', 'base' => '/api/v1/team-chat/admin', 'singleton' => true,
                'ops' => [],
                'actions' => [
                    'groups' => ['GET', '/groups', 'read', 'collection'], 'group' => ['GET', '/groups/{id}', 'read'], 'chats' => ['GET', '/chats', 'read', 'collection'],
                    'chat_messages' => ['GET', '/chats/{id}/messages', 'read'], 'reports' => ['GET', '/reports', 'read', 'collection'], 'resolve_report' => ['POST', '/reports/{id}/resolve', 'write'],
                    'storage' => ['GET', '/storage', 'read', 'collection'], 'remove_member' => ['DELETE', '/groups/{id}/members/{user}', 'write'], 'delete_group' => ['DELETE', '/groups/{id}', 'delete'],
                ],
                'path' => ['user' => 'the staff user id, for "remove_member"'],
                'hint' => 'For company admins only: every group and chat, reported messages, storage use, removing members and deleting a group. Reading other people\'s chats is limited to admins by the portal.',
            ],
            'sticky_notes.notes' => [
                'label' => 'Sticky notes', 'module' => 'sticky_notes', 'base' => '/api/v1/sticky-notes',
                'ops' => ['list' => ['GET', '/', 'read'], 'create' => ['POST', '/', 'write'], 'update' => ['PUT', '/{id}', 'write'], 'delete' => ['DELETE', '/{id}', 'delete']],
                'hint' => 'Your sticky notes: text, colour and position.',
            ],
            'sticky_notes.settings' => [
                'label' => 'Sticky notes settings', 'module' => 'sticky_notes', 'base' => '/api/v1/sticky-notes/settings', 'singleton' => true,
                'ops' => ['get' => ['GET', '/', 'read'], 'update' => ['PUT', '/', 'write']], 'hint' => 'Sticky notes settings.',
            ],
            'short_links.links' => [
                'label' => 'Short links', 'module' => 'short_links', 'base' => '/api/v1/short-links',
                'ops' => ['list' => ['GET', '/', 'read'], 'create' => ['POST', '/', 'write'], 'update' => ['PUT', '/{id}', 'write'], 'delete' => ['DELETE', '/{id}', 'delete']],
                'actions' => [
                    'analytics' => ['GET', '/{id}/analytics', 'read'], 'check_code' => ['GET', '/check-code', 'read', 'collection'],
                    'domain' => ['GET', '/domain', 'read', 'collection'], 'save_domain' => ['PUT', '/domain', 'write', 'collection'],
                ],
                'hint' => 'Short links with click analytics. "check_code" tells whether a custom code is free; the domain is the one short links use.',
            ],

            // ── Staff, Roles, Staff access, Media library (never exposed: login-as, reset-password, avatar / file uploads, staff import) ──
            'staff.staff' => [
                'label' => 'Staff', 'module' => null, 'base' => '/api/v1/staff', 'guard_self' => 'user',
                'deny_input' => ['password', 'password_confirmation', 'pin', 'new_password'], 'deny_hint' => 'use "invite" so the person sets their own password.',
                'ops' => ['list' => ['GET', '/', 'read'], 'get' => ['GET', '/{id}', 'read'], 'create' => ['POST', '/', 'write'], 'update' => ['PUT', '/{id}', 'write'], 'delete' => ['DELETE', '/{id}', 'delete']],
                'actions' => [
                    'toggle_active' => ['PATCH', '/{id}/toggle-active', 'write'], 'invite' => ['POST', '/{id}/invite', 'send'],
                    'overview' => ['GET', '/{id}/overview', 'read'], 'activity' => ['GET', '/{id}/activity', 'read'], 'leads' => ['GET', '/{id}/leads', 'read'], 'performance' => ['GET', '/{id}/performance', 'read'],
                    'personal' => ['GET', '/{id}/personal', 'read'], 'update_personal' => ['PUT', '/{id}/personal', 'write'],
                    'salary' => ['GET', '/{id}/salary', 'read'], 'update_salary' => ['PUT', '/{id}/salary', 'write'],
                    'extras' => ['GET', '/{id}/extras', 'read'], 'update_extras' => ['PUT', '/{id}/extras', 'write'],
                    'targets' => ['GET', '/{id}/targets', 'read'], 'set_target' => ['PUT', '/{id}/targets', 'write'], 'delete_target' => ['DELETE', '/{id}/targets/{target}', 'write'],
                    'set_category_target' => ['PUT', '/{id}/category-targets', 'write'], 'delete_category_target' => ['DELETE', '/{id}/category-targets/{target}', 'write'],
                    'documents' => ['GET', '/{id}/documents', 'read'], 'delete_document' => ['DELETE', '/{id}/documents/{document}', 'delete'],
                    'departments' => ['GET', '/departments', 'read', 'collection'], 'performance_all' => ['GET', '/performance', 'read', 'collection'],
                ],
                'path' => ['target' => 'the target id', 'document' => 'the document id'],
                'hint' => 'Your staff. "invite" emails or messages the person so they set their own password; passwords can never be set through the AI connector. You cannot change your own account here. Salary, personal details and documents are for HR admins only (the portal decides).',
            ],
            'staff.designations' => [
                'label' => 'Staff designations', 'module' => null, 'base' => '/api/v1/staff/extras/designations',
                'ops' => ['list' => ['GET', '/', 'read'], 'create' => ['POST', '/', 'write'], 'delete' => ['DELETE', '/{id}', 'delete']], 'hint' => 'Job titles you can give staff.',
            ],
            'staff.document_types' => [
                'label' => 'Staff document types', 'module' => null, 'base' => '/api/v1/staff/extras/document-types',
                'ops' => ['list' => ['GET', '/', 'read'], 'create' => ['POST', '/', 'write'], 'delete' => ['DELETE', '/{id}', 'delete']], 'hint' => 'Types of staff documents (ID proof, contract …).',
            ],
            'staff.roles' => [
                'label' => 'Roles and permissions', 'module' => null, 'base' => '/api/v1/roles', 'guard_self' => 'role',
                'ops' => ['list' => ['GET', '/', 'read'], 'get' => ['GET', '/{id}', 'read'], 'create' => ['POST', '/', 'write'], 'update' => ['PUT', '/{id}', 'write'], 'delete' => ['DELETE', '/{id}', 'delete']],
                'actions' => ['permissions' => ['GET', '/permissions', 'read', 'collection'], 'reset_permissions' => ['POST', '/{id}/reset-permissions', 'write'], 'sync_catalogue' => ['POST', '/sync-catalogue', 'write', 'collection']],
                'hint' => 'Roles and what each may do. "permissions" lists every permission you can give. Changing a role changes what every person in it can do, so confirm first. You cannot change your own role here.',
            ],
            'staff.access' => [
                'label' => 'Staff access (sections and accounts)', 'module' => null, 'base' => '/api/v1/staff', 'guard_self' => 'user', 'singleton' => false,
                'ops' => [],
                'actions' => [
                    'sections' => ['GET', '/access/sections', 'read', 'collection'], 'account_options' => ['GET', '/account-access/options', 'read', 'collection'],
                    'get' => ['GET', '/{id}/access', 'read'], 'set' => ['PUT', '/{id}/access', 'write'],
                    'get_accounts' => ['GET', '/{id}/account-access', 'read'], 'set_accounts' => ['PUT', '/{id}/account-access', 'write'],
                ],
                'hint' => 'Which sidebar sections and which WhatsApp / Instagram / Meta accounts each staff member can open. The id is the staff user id. You cannot change your own access here.',
            ],
            'media.library' => [
                'label' => 'Media library', 'module' => 'media_library', 'base' => '/api/v1/media-library',
                'ops' => ['list' => ['GET', '/', 'read'], 'delete' => ['DELETE', '/{id}', 'delete']],
                'actions' => [
                    'rename' => ['PATCH', '/{id}/rename', 'write'], 'move' => ['PATCH', '/{id}/move', 'write'], 'copy' => ['POST', '/{id}/copy', 'write'],
                    'bulk_move' => ['POST', '/bulk/move', 'write', 'collection'], 'bulk_copy' => ['POST', '/bulk/copy', 'write', 'collection'], 'bulk_delete' => ['POST', '/bulk/delete', 'delete', 'collection'],
                ],
                'hint' => 'Your files: rename, move between folders, copy and delete. Uploading files is done in the portal.',
            ],
            'media.folders' => [
                'label' => 'Media library folders', 'module' => 'media_library', 'base' => '/api/v1/media-library/folders',
                'ops' => ['list' => ['GET', '/', 'read'], 'create' => ['POST', '/', 'write'], 'update' => ['PATCH', '/{id}', 'write'], 'delete' => ['DELETE', '/{id}', 'delete']], 'hint' => 'Media library folders.',
            ],

            // ── Flow Builder (shared by WA Cloud, Instagram, Messenger and the website widget) ───────────────────
            'flow_builders' => [
                'label' => 'Flow builders', 'module' => null, 'base' => '/api/v1/flow-builders',
                'ops' => $crud('PUT'),
                'actions' => [
                    'activate' => ['POST', '/{id}/activate', 'write'], 'deactivate' => ['POST', '/{id}/deactivate', 'write'],
                    'settings' => ['GET', '/{id}/settings', 'read'], 'update_settings' => ['PUT', '/{id}/settings', 'write'], 'export' => ['GET', '/{id}/export', 'read'],
                ],
                'hint' => 'Automation flows. activate / deactivate switch a flow on or off; export returns its JSON. Build the steps with the flow_builders.nodes resource.',
            ],
            'flow_builders.nodes' => [
                'path_choices' => ['parent' => 'flow_builders'],
                'label' => 'Flow builder steps (nodes)', 'module' => null, 'base' => '/api/v1/flow-builders/{parent}/nodes',
                'ops' => ['list' => ['GET', '/', 'read'], 'create' => ['POST', '/', 'write'], 'update' => ['PUT', '/{id}', 'write'], 'delete' => ['DELETE', '/{id}', 'delete']],
                'actions' => [
                    'activate' => ['POST', '/{id}/activate', 'write'], 'deactivate' => ['POST', '/{id}/deactivate', 'write'], 'toggle' => ['POST', '/{id}/toggle', 'write'],
                    'move' => ['POST', '/{id}/move', 'write'], 'reorder' => ['POST', '/reorder', 'write', 'collection'],
                ],
                'path' => ['parent' => 'the flow builder id'],
                'hint' => 'The steps inside one flow builder.',
            ],
        ];
    }

    /** The portal path for one operation: the resource base + the op path, or an absolute /api/v1 path when the op path starts with "^". */
    public static function url(array $resource, string $path): string
    {
        if (str_starts_with($path, '^')) {
            return '/api/v1' . substr($path, 1);
        }

        return rtrim($resource['base'], '/') . ($path === '/' ? '' : $path);
    }

    public static function get(string $key): ?array
    {
        return self::all()[$key] ?? null;
    }

    /**
     * Every switchable feature, one per resource operation / action: ['wa_cloud.templates.delete' => [...]].
     * @return array<string,array{resource:string,label:string,scope:string,module:string,description:string}>
     */
    public static function features(): array
    {
        $out = [];
        $verbs = ['list' => 'List', 'get' => 'View', 'create' => 'Create', 'update' => 'Edit', 'delete' => 'Delete'];
        foreach (self::all() as $key => $r) {
            foreach (array_merge($r['ops'], $r['actions'] ?? []) as $op => $def) {
                $isOp = isset($r['ops'][$op]);
                $verb = $isOp ? $verbs[$op] : ucfirst(str_replace('_', ' ', $op));
                $out["{$key}.{$op}"] = [
                    'resource' => $key, 'op' => $op, 'module' => $r['module'], 'scope' => 'teamzo.' . $def[2],
                    'label' => "{$r['label']}: {$verb}",
                    'description' => ($isOp ? "{$verb} " : "Run “{$verb}” on ") . strtolower($r['label']) . '.',
                ];
            }
        }

        return $out;
    }
}
