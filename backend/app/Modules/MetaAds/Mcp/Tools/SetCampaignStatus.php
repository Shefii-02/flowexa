<?php

namespace App\Modules\MetaAds\Mcp\Tools;

use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

/** Portal: PATCH meta-ads/campaigns/{id}/status (meta_ads.manage). */
#[IsDestructive(false)]
class SetCampaignStatus extends MetaAdsTool
{
    protected string $name = 'set_meta_campaign_status';

    protected string $description = 'Pause, resume (ACTIVE) or archive a campaign. Resuming (ACTIVE) starts real ad spend and needs the Send permission on the connection.';

    protected string $scope = 'teamzo.write';

    protected array $permissions = ['meta_ads.manage'];

    public function schema(JsonSchema $schema): array
    {
        return [
            'campaign_id' => $schema->number()->description('local campaign id')->required(),
            'status'      => $schema->string()->description('ACTIVE | PAUSED | ARCHIVED')->required(),
        ];
    }

    protected function run(Request $request, User $user): array|Response
    {
        $a = $request->validate(['campaign_id' => ['required', 'numeric'], 'status' => ['required', 'string']]);
        // ACTIVE starts real ad spend: that needs the Send permission, like the other things that spend money (pausing and archiving do not)
        if (strtoupper($a['status']) === 'ACTIVE' && !$this->grant()->hasScope('teamzo.send')) {
            return Response::error(self::MSG_NO_SEND);
        }
        $c = $this->campaign($user, (int) $a['campaign_id']);
        $this->ads()->updateCampaignStatus($c, strtoupper($a['status']));

        return ['id' => $c->id, 'status' => strtoupper($a['status'])];
    }
}
