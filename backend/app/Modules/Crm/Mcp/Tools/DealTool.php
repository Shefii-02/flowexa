<?php

namespace App\Modules\Crm\Mcp\Tools;

use App\Mcp\TeamzoTool;
use App\Models\CrmDeal;

/** Shared by the deal tools: the module, the portal's permission and the shape of a deal. */
abstract class DealTool extends TeamzoTool
{
    protected ?string $module = 'crm';

    /** The portal's crm/deals routes sit behind permission:contacts.view (and company.wide, checked in run()). */
    protected array $permissions = ['contacts.view'];

    protected function shape(CrmDeal $d): array
    {
        return [
            'id'                  => $d->id,
            'title'               => $d->title,
            'stage'               => $d->stage,
            'status'              => $d->status,
            'value'               => (float) $d->value,
            'currency'            => $d->currency,
            'contact'             => $d->contact ? ['id' => $d->contact->id, 'name' => $d->contact->name, 'phone' => $d->contact->phone] : null,
            'owner'               => $d->owner ? ['id' => $d->owner->id, 'name' => $d->owner->name] : null,
            'expected_close_date' => $d->expected_close_date?->toDateString(),
            'lost_reason'         => $d->lost_reason,
            'url'                 => $this->portalUrl("/crm/deals/{$d->id}"),
        ];
    }
}
