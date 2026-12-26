<?php

namespace App\Modules\Lead\Models;

use Illuminate\Database\Eloquent\Model;

/** One credit, debit, reversal or adjustment of a staff member's points / commission. Never deleted; only its status (and payout) moves. */
class StaffLedger extends Model
{
    protected $table = 'staff_ledger';
    protected $guarded = [];
    protected $casts = ['points' => 'decimal:2', 'amount' => 'decimal:2', 'txn_date' => 'date'];

    protected static function booted(): void
    {
        static::deleting(fn () => throw new \LogicException('A ledger entry cannot be deleted — post a reversal or an adjustment.'));
        static::updating(function (self $e) {
            if (array_diff(array_keys($e->getDirty()), ['status', 'payout_id', 'updated_at'])) { throw new \LogicException('A ledger entry cannot be edited — post a reversal or an adjustment.'); }
        });
    }
}
