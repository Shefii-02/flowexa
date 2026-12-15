<?php

namespace App\Http\Resources\Mobile;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** The whole Sales dashboard response: { data: { scope, generated_at, cards: [ ...StatCardResource ] } }. */
class SalesDashboardResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'scope'        => 'mine',   // always the signed-in person's own assigned leads
            'generated_at' => now()->toIso8601String(),
            'cards'        => StatCardResource::collection($this->resource['cards']),
        ];
    }
}
