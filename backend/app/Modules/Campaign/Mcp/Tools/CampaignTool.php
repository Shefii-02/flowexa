<?php

namespace App\Modules\Campaign\Mcp\Tools;

use App\Mcp\TeamzoTool;

/**
 * Shared by the campaign tools. The portal's campaigns routes sit behind permission:campaigns.view. Campaigns are the WA Cloud
 * broadcast feature, so the tools sit in the wa_cloud module (the portal does not gate the path by module, but the plan's WA Cloud
 * feature is what a company buys to have campaigns at all).
 */
abstract class CampaignTool extends TeamzoTool
{
    protected ?string $module = 'wa_cloud';

    protected array $permissions = ['campaigns.view'];
}
