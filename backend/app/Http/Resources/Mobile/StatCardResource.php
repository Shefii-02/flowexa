<?php

namespace App\Http\Resources\Mobile;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One Home stat card. `display` is the big text ("39/49"); `primary` / `secondary` are its two numbers with what each means;
 * `redirect` is the app route (+ query) a tap opens — the list of leads that matches the card.
 */
class StatCardResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $c = $this->resource;

        return [
            'key'       => $c['key'],
            'title'     => $c['title'],
            'tint'      => $c['tint'],
            'wide'      => $c['wide'] ?? false,
            'display'   => $c['primary']['value'] . '/' . $c['secondary']['value'],
            'primary'   => $c['primary'],     // {label, value}
            'secondary' => $c['secondary'],   // {label, value}
            'caption'   => $c['caption'],
            'redirect'  => ['route' => $c['route'], 'query' => (object) ($c['query'] ?? [])],
        ];
    }
}
