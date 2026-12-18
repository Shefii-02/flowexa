<?php

namespace App\Services\Mobile;

use App\Models\User;
use App\Services\Mobile\SalesMe\SalesMeLists;
use Illuminate\Http\Request;

/**
 * One page of a Sales Home list (hot leads · tasks · follow-ups · installments) — the signed-in person's own items.
 * Kept for the original `GET /app/sales/feed?tab=` route (apps already installed use it); each list now lives in its own class under Services/Mobile/SalesMe,
 * and the same lists are served by `GET /app/sales/me/{hot-leads|tasks|follow-ups|installments}`.
 */
class SalesFeedService
{
    public const TABS = SalesMeLists::TABS;

    public function page(User $u, Request $r): array
    {
        return SalesMeLists::for((string) $r->query('tab', 'hot'))->page($u, $r);
    }
}
