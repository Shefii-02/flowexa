<?php

namespace App\Mcp;

use App\Mcp\Methods\ListTeamzoTools;
use Laravel\Mcp\Server;
use Laravel\Mcp\Server\Methods\CallTool;
use Laravel\Mcp\Server\Methods\Discover;
use Laravel\Mcp\Server\Methods\Initialize;
use Laravel\Mcp\Server\Methods\Listen;
use Laravel\Mcp\Server\Methods\Ping;

/**
 * The Teamzo MCP server at ${APP_URL}/mcp. Every request has already passed the mcp.auth middleware, which put the grant in
 * request()->attributes('mcp_grant'). Tools only: no resources, prompts or completions.
 *
 * To add a tool: create a TeamzoTool subclass in App\Mcp\Tools and append its class to $tools.
 */
class TeamzoServer extends Server
{
    protected string $name = 'teamzo';

    protected string $version = '1.0.0';

    protected string $instructions = 'Tools for managing this Teamzo company: leads, contacts, WhatsApp chats, CRM deals, tasks, calendar, campaigns, analytics and HR. You act as the signed-in user with their permissions. Deleting needs the separate delete permission on the connection. For WA Cloud and other registry areas call list_resources first, then use list_items / get_item / create_item / update_item / delete_item / run_item_action.';

    /** @var array<int, class-string<TeamzoTool>> */
    protected array $tools = [
        Tools\WhoAmI::class,
        Tools\RequestFileUpload::class,
        Tools\Generic\ListResources::class,
        Tools\Generic\ListItems::class,
        Tools\Generic\GetItem::class,
        Tools\Generic\CreateItem::class,
        Tools\Generic\UpdateItem::class,
        Tools\Generic\DeleteItem::class,
        Tools\Generic\RunItemAction::class,
        \App\Modules\Lead\Mcp\Tools\SearchLeads::class,
        \App\Modules\Lead\Mcp\Tools\GetLead::class,
        \App\Modules\Lead\Mcp\Tools\CreateLead::class,
        \App\Modules\Lead\Mcp\Tools\UpdateLeadStage::class,
        \App\Modules\Lead\Mcp\Tools\AssignLead::class,
        \App\Modules\Lead\Mcp\Tools\AddLeadNote::class,
        \App\Modules\Contact\Mcp\Tools\SearchContacts::class,
        \App\Modules\Contact\Mcp\Tools\GetContact::class,
        \App\Modules\Contact\Mcp\Tools\CreateContact::class,
        \App\Modules\WaChat\Mcp\Tools\ListConversations::class,
        \App\Modules\WaChat\Mcp\Tools\GetConversationMessages::class,
        \App\Modules\WaChat\Mcp\Tools\SendWhatsappMessage::class,
        \App\Modules\WaChat\Mcp\Tools\ListSessions::class,
        \App\Modules\WaChat\Mcp\Tools\GetSessionQr::class,
        \App\Modules\WaChat\Mcp\Tools\ReconnectSession::class,
        \App\Modules\WaChat\Mcp\Tools\MarkConversationRead::class,
        \App\Modules\WaChat\Mcp\Tools\SendWhatsappMedia::class,
        \App\Modules\WaChat\Mcp\Tools\ListGroups::class,
        \App\Modules\WaChat\Mcp\Tools\GetGroup::class,
        \App\Modules\WaChat\Mcp\Tools\GroupInviteLink::class,
        \App\Modules\WaChat\Mcp\Tools\SetGroupDescription::class,
        \App\Modules\WaChat\Mcp\Tools\AssignConversation::class,
        \App\Modules\WaChat\Mcp\Tools\GetApiServiceStatus::class,
        \App\Modules\WaChat\Mcp\Tools\ListApiConfigs::class,
        \App\Modules\WaChat\Mcp\Tools\GetApiServiceLogs::class,
        \App\Modules\WaChat\Mcp\Tools\ListApiExportHistory::class,
        \App\Modules\WaChat\Mcp\Tools\UpdateApiServiceSettings::class,
        \App\Modules\WaChat\Mcp\Tools\TestApiSend::class,
        \App\Modules\WaChat\Mcp\Tools\GetInboxAnalytics::class,
        \App\Modules\WaChat\Mcp\Tools\GetWaChatAuditLog::class,
        \App\Modules\WaChat\Mcp\Tools\ListLabels::class,
        \App\Modules\WaChat\Mcp\Tools\ExportWaData::class,
        \App\Modules\WaChat\Mcp\Tools\GetExportFile::class,
        \App\Modules\Crm\Mcp\Tools\ListDeals::class,
        \App\Modules\Crm\Mcp\Tools\MoveDealStage::class,
        \App\Modules\Crm\Mcp\Tools\ListTasks::class,
        \App\Modules\Crm\Mcp\Tools\CreateTask::class,
        \App\Modules\Crm\Mcp\Tools\CompleteTask::class,
        \App\Modules\Calendar\Mcp\Tools\ListEvents::class,
        \App\Modules\Calendar\Mcp\Tools\CreateEvent::class,
        \App\Modules\Campaign\Mcp\Tools\ListCampaigns::class,
        \App\Modules\Campaign\Mcp\Tools\GetCampaignStats::class,
        \App\Modules\Analytics\Mcp\Tools\GetDashboardSummary::class,
        \App\Modules\Hr\Mcp\Tools\GetAttendanceToday::class,
        \App\Modules\Hr\Mcp\Tools\ListLeaveRequests::class,
        \App\Modules\MetaAds\Mcp\Tools\ListAdAccounts::class,
        \App\Modules\MetaAds\Mcp\Tools\ListMetaCampaigns::class,
        \App\Modules\MetaAds\Mcp\Tools\CreateCampaign::class,
        \App\Modules\MetaAds\Mcp\Tools\SetCampaignStatus::class,
        \App\Modules\MetaAds\Mcp\Tools\ListAudienceSets::class,
        \App\Modules\MetaAds\Mcp\Tools\CreateAdSet::class,
        \App\Modules\MetaAds\Mcp\Tools\GetCampaignInsights::class,
        \App\Modules\MetaAds\Mcp\Tools\SyncCampaignInsights::class,
        \App\Modules\MetaAds\Mcp\Tools\PlanCampaignWithAi::class,
        \App\Modules\MetaAds\Mcp\Tools\ListLeadForms::class,
        \App\Modules\MetaAds\Mcp\Tools\ListRecentLeads::class,
    ];

    /** @return array<int, class-string<TeamzoTool>> every tool class this server serves (for the portal's feature-control catalogue) */
    public static function toolClasses(): array
    {
        return (new \ReflectionClass(static::class))->getDefaultProperties()['tools'];
    }

    // Every tool in one tools/list page (the package default is 15).
    public int $defaultPaginationLength = 100;

    public int $maxPaginationLength = 100;

    protected array $capabilities = [
        self::CAPABILITY_TOOLS => ['listChanged' => false],
    ];

    protected array $methods = [
        'tools/list' => ListTeamzoTools::class,
        'tools/call' => CallTool::class,
        'server/discover' => Discover::class,
        'initialize' => Initialize::class,
        'ping' => Ping::class,
        'subscriptions/listen' => Listen::class,
    ];
}
