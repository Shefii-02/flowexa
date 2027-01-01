<?php
namespace App\Modules\PlanPurchase\Services;

use App\Models\Addon;
use App\Models\Company;
use App\Models\CompanyAddon;
use App\Models\CompanyPlan;
use App\Models\PaymentOrder;
use App\Models\Plan;
use App\Models\TopupPackage;
use App\Support\CouponService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class PlanPurchaseService
{
    // ── Public plan list ──────────────────────────────────────────────────────
    public function publicPlans(): \Illuminate\Database\Eloquent\Collection
    {
        return Plan::purchasable()->where('price', '>', 0)->orderBy('sort_order')->orderBy('price')->get();
    }

    // ── Active plans for company ──────────────────────────────────────────────
    public function activePlans(): \Illuminate\Database\Eloquent\Collection
    {
        return Plan::purchasable()->where('price', '>', 0)->orderBy('sort_order')->orderBy('price')->get();
    }

    // ── Current plan for company ──────────────────────────────────────────────
    public function currentPlan(int $companyId): ?CompanyPlan
    {
        return CompanyPlan::where('company_id', $companyId)
            ->where('status', 'active')
            ->with('plan')
            ->latest()
            ->first();
    }

    // ── Preview an upgrade / downgrade / renewal ──────────────────────────────
    // Returns the change type, the price for the chosen duration, and — for a
    // downgrade — any current usage that exceeds the target plan's limits and
    // would have to be trimmed first.
    public function changePreview(int $companyId, int $planId, string $durationType, ?array $custom = null): array
    {
        $company = Company::findOrFail($companyId);
        $target  = Plan::findOrFail($planId);
        if ($durationType !== 'custom') { $this->assertOffered($target, $durationType); }
        $current = $company->plan;

        $type = 'new';
        if ($current) {
            $type = match (true) {
                $current->id === $target->id       => 'renew',
                (float) $target->price > (float) $current->price => 'upgrade',
                (float) $target->price < (float) $current->price => 'downgrade',
                default                            => 'change',
            };
        }

        $blockers = [];
        foreach (\App\Support\PlanLimits::REGISTRY as $resource => [$label, , , $kind]) {
            if ($kind !== 'total') continue;                       // monthly caps reset on their own — they never block a switch
            $max = \App\Support\PlanLimits::limit($target, $resource, $companyId);
            if ($max === null) continue;                           // unlimited on the target plan

            $used = \App\Support\PlanLimits::used($companyId, $resource);   // soft-deleted rows do not count
            if ($used > $max) {
                $blockers[] = "You have {$used} " . strtolower($label) . "; {$target->name} allows {$max}. Remove " . ($used - $max) . " before switching.";
            }
        }

        return [
            'type'         => $type,
            'current_plan' => $current ? ['id' => $current->id, 'name' => $current->name, 'price' => (float) $current->price] : null,
            'target_plan'  => ['id' => $target->id, 'name' => $target->name, 'price' => (float) $target->price],
            'duration_type' => $durationType,
            'amount'       => $durationType === 'custom' ? $this->customPrice((float) $target->price, (array) $custom) : round($this->calculatePrice($target, $durationType), 2),
            'blockers'     => $blockers,
            'can_proceed'  => count($blockers) === 0,
        ];
    }

    // ── Quote (price, coupon discount, final) ─────────────────────────────────
    /** What this plan costs for a duration after an optional coupon. Throws a validation error for a bad coupon. */
    public function quotePlan(?int $companyId, int $planId, string $durationType, ?string $couponCode = null, ?string $email = null, ?array $custom = null): array
    {
        $plan = Plan::findOrFail($planId);
        if ($durationType === 'custom') {
            abort_if(empty($custom['days']), 422, 'Enter the number of days.');
            $subtotal = $this->customPrice((float) $plan->price, $custom);
        } else {
            $this->assertOffered($plan, $durationType);
            $subtotal = round($this->calculatePrice($plan, $durationType), 2);
        }
        $coupon = null; $discount = 0.0;
        if (filled($couponCode)) {
            $r = app(CouponService::class)->evaluate($couponCode, $subtotal, 'plan', $companyId, $plan->id, [], $durationType, $email);
            $coupon = $r['coupon']; $discount = $r['discount'];
        }
        return ['plan' => $plan, 'subtotal' => $subtotal, 'discount' => $discount, 'final' => round($subtotal - $discount, 2), 'coupon' => $coupon,
                'starts_at' => now(), 'expires_at' => $this->calculateExpiry(now(), $durationType, $plan->duration_months, $durationType === 'custom' ? (int) ($custom['days'] ?? 0) : $plan->duration_days)];
    }

    // ── Create Razorpay order for plan purchase ───────────────────────────────
    public function createPlanOrder(int $companyId, int $userId, int $planId, string $durationType, ?string $couponCode = null, bool $staff = false, ?array $custom = null): array
    {
        $user = auth()->user();
        abort_if($custom && !$staff, 403, 'Custom periods are for staff only.');

        // A private or archived plan can only be given by staff — unless the company is already on it (renewal).
        $target = Plan::findOrFail($planId);
        if ($durationType !== 'custom') { $this->assertOffered($target, $durationType); }
        if (!$staff && !$target->isPurchasable() && Company::whereKey($companyId)->value('plan_id') !== $target->id) {
            throw \Illuminate\Validation\ValidationException::withMessages(['plan_id' => 'This plan is not available for purchase.']);
        }

        // Guard: block a downgrade while current usage still exceeds the
        // target plan's limits (mirrors PlanLimitMiddleware at create time).
        $preview = $this->changePreview($companyId, $planId, $durationType, $custom);
        if (! $preview['can_proceed']) {
            throw \Illuminate\Validation\ValidationException::withMessages(['plan_id' => $preview['blockers']]);
        }

        $q = $this->quotePlan($companyId, $planId, $durationType, $couponCode, null, $custom);
        $plan = $q['plan'];
        $fields = ['purpose' => 'plan', 'subtotal' => $q['subtotal'], 'discount' => $q['discount'], 'coupon_id' => $q['coupon']?->id, 'coupon_code' => $q['coupon']?->code,
                   'meta' => ['plan_id' => $plan->id, 'duration_type' => $durationType, 'custom' => $custom]];

        // A coupon that covers the whole price needs no gateway at all.
        if ($q['final'] <= 0) {
            $order = PaymentOrder::create(['company_id' => $companyId, 'user_id' => $userId, 'razorpay_order_id' => 'FREE_' . uniqid(), 'amount' => 0, 'messages_credit' => 0, 'status' => 'paid', 'gateway' => 'free', 'paid_at' => now()] + $fields);
            $cp = $this->activatePlan($order, $companyId, $plan->id, $durationType);
            app(CouponService::class)->redeem($order);
            return ['free' => true, 'message' => "Plan activated: {$plan->name}", 'company_plan' => $cp];
        }

        $api   = new \Razorpay\Api\Api(config('services.razorpay.key'), config('services.razorpay.secret'));
        $order = $api->order->create([
            'amount'   => (int) round($q['final'] * 100),
            'currency' => 'INR',
            'receipt'  => 'PLAN_' . uniqid(),
            'notes'    => ['company_id' => $companyId, 'plan_id' => $planId, 'duration' => $durationType, 'coupon' => $q['coupon']?->code],
        ]);

        PaymentOrder::create([
            'company_id'        => $companyId,
            'user_id'           => $userId,
            'razorpay_order_id' => $order->id,
            'amount'            => $q['final'],
            'messages_credit'   => 0,  // plan purchase, not wallet topup
            'status'            => 'pending',
            'gateway'           => 'razorpay',
        ] + $fields);

        return [
            'order_id'      => $order->id,
            'amount'        => (int) round($q['final'] * 100),
            'currency'      => 'INR',
            'razorpay_key'  => config('services.razorpay.key'),
            'plan'          => ['id' => $plan->id, 'name' => $plan->name, 'price' => $q['final']],
            'subtotal'      => $q['subtotal'], 'discount' => $q['discount'], 'coupon_code' => $q['coupon']?->code,
            'duration_type' => $durationType,
            'user' => ['name' => $user->name, 'email' => $user->email, 'phone' => $user->phone],
        ];
    }

    // ── Verify plan payment + activate ────────────────────────────────────────
    public function verifyPlanPayment(int $companyId, array $data): CompanyPlan
    {
        $order = PaymentOrder::where('razorpay_order_id', $data['razorpay_order_id'])
            ->where('company_id', $companyId)
            ->where('status', 'pending')
            ->firstOrFail();

        // Verify signature
        $expected = hash_hmac('sha256', $data['razorpay_order_id'] . '|' . $data['razorpay_payment_id'], config('services.razorpay.secret'));
        if (!hash_equals($expected, $data['razorpay_signature'])) {
            $order->update(['status' => 'failed']);
            throw new \Exception('Payment signature verification failed.');
        }

        $order->update([
            'razorpay_payment_id' => $data['razorpay_payment_id'],
            'razorpay_signature'  => $data['razorpay_signature'],
            'status'              => 'paid',
            'paid_at'             => now(),
            'purpose'             => $order->purpose === 'topup' ? 'plan' : $order->purpose,
        ]);

        // What was bought comes from the order we created, not from what the browser claims.
        $planId       = (int) ($order->meta['plan_id'] ?? $data['plan_id']);
        $durationType = (string) ($order->meta['duration_type'] ?? $data['duration_type']);

        return DB::transaction(function () use ($companyId, $order, $planId, $durationType) {
            $cp = $this->activatePlan($order, $companyId, $planId, $durationType);
            app(CouponService::class)->redeem($order);
            return $cp;
        });
    }

    /**
     * Superadmin: the company paid outside the gateway (cash, bank transfer, UPI to account, cheque).
     * Records a paid order and switches the plan on straight away.
     */
    public function manualPlanPurchase(int $companyId, int $planId, string $durationType, string $method, ?string $reference, ?string $note, ?string $couponCode = null, ?float $amount = null, ?array $custom = null): CompanyPlan
    {
        $preview = $this->changePreview($companyId, $planId, $durationType, $custom);
        if (! $preview['can_proceed']) {
            throw \Illuminate\Validation\ValidationException::withMessages(['plan_id' => $preview['blockers']]);
        }

        $q = $this->quotePlan($companyId, $planId, $durationType, $couponCode, null, $custom);
        $paid = $amount ?? $q['final'];

        return DB::transaction(function () use ($companyId, $planId, $durationType, $method, $reference, $note, $q, $paid, $custom) {
            $order = PaymentOrder::create([
                'company_id' => $companyId, 'user_id' => auth()->id(), 'razorpay_order_id' => 'MANUAL_' . uniqid(), 'razorpay_payment_id' => $reference,
                'amount' => $paid, 'subtotal' => $q['subtotal'], 'discount' => $q['discount'], 'coupon_id' => $q['coupon']?->id, 'coupon_code' => $q['coupon']?->code,
                'messages_credit' => 0, 'status' => 'paid', 'purpose' => 'plan', 'gateway' => 'manual', 'method' => $method, 'paid_at' => now(),
                'meta' => ['plan_id' => $planId, 'duration_type' => $durationType, 'custom' => $custom, 'note' => $note, 'recorded_by' => auth()->id()],
            ]);
            $cp = $this->activatePlan($order, $companyId, $planId, $durationType);
            app(CouponService::class)->redeem($order);
            return $cp;
        });
    }

    /** Make a paid (or free) order take effect: close the old plan, open the new one, point the company at it. */
    public function activatePlan(PaymentOrder $order, int $companyId, int $planId, string $durationType): CompanyPlan
    {
        $plan = Plan::findOrFail($planId);

        CompanyPlan::where('company_id', $companyId)->where('status', 'active')->update(['status' => 'upgraded']);

        $startsAt  = now();
        $customDays = $durationType === 'custom' ? (int) ($order->meta['custom']['days'] ?? 0) : 0;
        $expiresAt = $this->calculateExpiry($startsAt, $durationType, $plan->duration_months, $customDays ?: $plan->duration_days);

        $companyPlan = CompanyPlan::create([
            'company_id'       => $companyId,
            'plan_id'          => $planId,
            'payment_order_id' => $order->id,
            'duration_type'    => $durationType,
            'duration_months'  => $plan->duration_months,
            'duration_days'    => $customDays ?: $plan->duration_days,
            'amount_paid'      => $order->amount,
            'status'           => 'active',
            'starts_at'        => $startsAt,
            'expires_at'       => $expiresAt,
        ]);

        Company::where('id', $companyId)->update(['plan_id' => $planId, 'status' => 'active', 'plan_expires_at' => $expiresAt]);
        \App\Support\CompanyLock::forget((int) $companyId);   // renewed: everything that was switched off resumes now
        \App\Support\Entitlements::forget();

        return $companyPlan->load('plan');
    }

    // ── Purchase history ──────────────────────────────────────────────────────
    public function history(int $companyId): \Illuminate\Database\Eloquent\Collection
    {
        return CompanyPlan::where('company_id', $companyId)->with('plan')->latest()->get();
    }

    // ── Addons ────────────────────────────────────────────────────────────────
    public function activeAddons(): \Illuminate\Database\Eloquent\Collection
    {
        return Addon::active()->get();
    }

    /** The company's own add-on purchases (newest first). */
    public function companyAddons(int $companyId): \Illuminate\Database\Eloquent\Collection
    {
        return CompanyAddon::where('company_id', $companyId)->with('addon')->latest()->get();
    }

    /**
     * Every payment this company completed — plan purchases, add-ons and message top-ups — each described by what it bought.
     * (These are payment receipts; they carry no tax breakdown.)
     */
    public function invoices(int $companyId): array
    {
        $orders = PaymentOrder::where('company_id', $companyId)->where('status', 'paid')->latest()->get();
        $ids    = $orders->pluck('id');
        $plans  = CompanyPlan::with('plan')->whereIn('payment_order_id', $ids)->get()->keyBy('payment_order_id');
        $addons = CompanyAddon::with('addon')->whereIn('payment_order_id', $ids)->get()->keyBy('payment_order_id');
        $names  = ['monthly' => '1 month', '3month' => '3 months', '6month' => '6 months', 'yearly' => '12 months', '12month' => '12 months'];

        return $orders->map(function (PaymentOrder $o) use ($plans, $addons, $names) {
            $cp = $plans->get($o->id); $ca = $addons->get($o->id);
            [$kind, $what] = match (true) {
                (bool) $cp => ['plan', ($cp->plan?->name ?? 'Plan') . ' plan — ' . ($names[$cp->duration_type] ?? $cp->duration_type)],
                (bool) $ca => ['addon', 'Add-on: ' . ($ca->addon?->name ?? 'Add-on')],
                default    => ['topup', 'Message top-up' . ($o->messages_credit ? ' (' . number_format((int) $o->messages_credit) . ' messages)' : '')],
            };
            return [
                'id' => $o->id, 'date' => $o->created_at, 'kind' => $kind, 'description' => $what, 'amount' => (float) $o->amount,
                'razorpay_order_id' => $o->razorpay_order_id, 'razorpay_payment_id' => $o->razorpay_payment_id,
                'period_start' => ($cp ?? $ca)?->starts_at, 'period_end' => ($cp ?? $ca)?->expires_at,
            ];
        })->all();
    }

    // ── Add-on cart ───────────────────────────────────────────────────────────
    /** Price a set of add-ons for one cycle, with an optional coupon. Items already bought and still running are flagged, not blocked (limit packs stack). */
    public function quoteCart(?int $companyId, array $addonIds, ?string $cycle, ?string $couponCode = null, array $items = []): array
    {
        $addons = Addon::whereIn('id', $addonIds)->get();
        abort_if($addons->isEmpty(), 422, 'Your cart is empty.');
        abort_if($addons->contains(fn ($a) => !$a->is_active), 422, 'One of the add-ons in your cart is no longer available.');

        $lines = $addons->map(function (Addon $a) use ($cycle, $items) {
            $spec = $a->billing_cycle === 'one_time' ? null : ($items[$a->id] ?? null);
            if (!$spec) {
                $c = $this->addonCycle($a, $cycle);
                return ['addon' => $a, 'cycle' => $c, 'duration' => $c, 'days' => null, 'price' => round($this->addonPrice($a, $c), 2), 'expires_at' => $this->addonExpiry(now(), $c)];
            }
            $d = $spec['duration']; $days = $d === 'custom' ? (int) ($spec['days'] ?? 0) : null;
            $monthly = $this->addonPrice($a, 'monthly');
            $price = match ($d) {
                'yearly' => $this->addonPrice($a, 'yearly'),                      // yearly uses only the yearly price
                '3month' => $monthly * 3, '6month' => $monthly * 6,
                'custom' => $this->customPrice($monthly, ['mode' => $spec['mode'] ?? 'prorata', 'amount' => $spec['amount'] ?? 0, 'days' => $days]),
                default  => $monthly,
            };
            abort_if($d === 'custom' && !$days, 422, "Enter the number of days for {$a->name}.");
            return ['addon' => $a, 'cycle' => $d === 'yearly' ? 'yearly' : 'monthly', 'duration' => $d, 'days' => $days, 'price' => round($price, 2), 'expires_at' => $this->addonExpiry(now(), $d, $days)];
        });
        $subtotal = round($lines->sum('price'), 2);
        $coupon = null; $discount = 0.0;
        if (filled($couponCode)) {
            $r = app(CouponService::class)->evaluate($couponCode, $subtotal, 'addon', $companyId, null, $addons->pluck('id')->all(), $cycle);
            $coupon = $r['coupon']; $discount = $r['discount'];
        }
        return ['lines' => $lines, 'subtotal' => $subtotal, 'discount' => $discount, 'final' => round($subtotal - $discount, 2), 'coupon' => $coupon];
    }

    /** One order for one or many add-ons (a single add-on is just a cart of one). */
    public function createCartOrder(int $companyId, int $userId, array $addonIds, ?string $cycle = null, ?string $couponCode = null, array $items = []): array
    {
        $addonIds = array_values(array_unique(array_map('intval', $addonIds)));
        $q = $this->quoteCart($companyId, $addonIds, $cycle, $couponCode, $items);
        $fields = ['purpose' => count($addonIds) > 1 ? 'cart' : 'addon', 'subtotal' => $q['subtotal'], 'discount' => $q['discount'],
                   'coupon_id' => $q['coupon']?->id, 'coupon_code' => $q['coupon']?->code,
                   'meta' => ['addon_ids' => $addonIds, 'cycle' => $cycle, 'lines' => $q['lines']->map(fn ($l) => ['addon_id' => $l['addon']->id, 'cycle' => $l['cycle'], 'duration' => $l['duration'], 'days' => $l['days'], 'price' => $l['price']])->all()]];

        if ($q['final'] <= 0) {
            $order = PaymentOrder::create(['company_id' => $companyId, 'user_id' => $userId, 'razorpay_order_id' => 'FREE_' . uniqid(), 'amount' => 0, 'messages_credit' => 0, 'status' => 'paid', 'gateway' => 'free', 'paid_at' => now()] + $fields);
            $items = $this->activateCart($order);
            app(CouponService::class)->redeem($order);
            return ['free' => true, 'message' => 'Add-ons activated.', 'company_addons' => $items];
        }

        $api   = new \Razorpay\Api\Api(config('services.razorpay.key'), config('services.razorpay.secret'));
        $order = $api->order->create([
            'amount'   => (int) round($q['final'] * 100),
            'currency' => 'INR',
            'receipt'  => 'ADDON_' . uniqid(),
            'notes'    => ['company_id' => $companyId, 'addon_ids' => implode(',', $addonIds), 'cycle' => $cycle, 'coupon' => $q['coupon']?->code],
        ]);
        PaymentOrder::create(['company_id' => $companyId, 'user_id' => $userId, 'razorpay_order_id' => $order->id, 'amount' => $q['final'], 'messages_credit' => 0, 'status' => 'pending', 'gateway' => 'razorpay'] + $fields);

        $user = auth()->user();
        return ['order_id' => $order->id, 'amount' => (int) round($q['final'] * 100), 'currency' => 'INR', 'billing_cycle' => $cycle, 'razorpay_key' => config('services.razorpay.key'),
                'subtotal' => $q['subtotal'], 'discount' => $q['discount'], 'coupon_code' => $q['coupon']?->code,
                'addon' => $q['lines']->count() === 1 ? $q['lines']->first()['addon'] : null,
                'user' => ['name' => $user?->name, 'email' => $user?->email, 'phone' => $user?->phone]];
    }

    /** Superadmin: the company paid for these add-ons outside the gateway. Records a paid order and switches them on straight away. */
    public function manualCartPurchase(int $companyId, array $addonIds, ?string $cycle, string $method, ?string $reference, ?string $note, ?string $couponCode = null, array $items = []): array
    {
        $addonIds = array_values(array_unique(array_map('intval', $addonIds)));
        $q = $this->quoteCart($companyId, $addonIds, $cycle, $couponCode, $items);

        return DB::transaction(function () use ($companyId, $addonIds, $cycle, $method, $reference, $note, $q) {
            $order = PaymentOrder::create([
                'company_id' => $companyId, 'user_id' => auth()->id(), 'razorpay_order_id' => 'MANUAL_' . uniqid(), 'razorpay_payment_id' => $reference,
                'amount' => $q['final'], 'subtotal' => $q['subtotal'], 'discount' => $q['discount'], 'coupon_id' => $q['coupon']?->id, 'coupon_code' => $q['coupon']?->code,
                'messages_credit' => 0, 'status' => 'paid', 'purpose' => count($addonIds) > 1 ? 'cart' : 'addon', 'gateway' => 'manual', 'method' => $method, 'paid_at' => now(),
                'meta' => ['addon_ids' => $addonIds, 'cycle' => $cycle, 'note' => $note, 'recorded_by' => auth()->id(),
                           'lines' => $q['lines']->map(fn ($l) => ['addon_id' => $l['addon']->id, 'cycle' => $l['cycle'], 'duration' => $l['duration'], 'days' => $l['days'], 'price' => $l['price']])->all()],
            ]);
            $items = $this->activateCart($order);
            app(CouponService::class)->redeem($order);
            return $items;
        });
    }

    /** Verify a cart payment and switch every add-on in it on. */
    public function verifyCartPayment(int $companyId, array $data): array
    {
        $order = PaymentOrder::where('razorpay_order_id', $data['razorpay_order_id'])->where('company_id', $companyId)->where('status', 'pending')->firstOrFail();
        $expected = hash_hmac('sha256', $data['razorpay_order_id'] . '|' . $data['razorpay_payment_id'], config('services.razorpay.secret'));
        if (!hash_equals($expected, $data['razorpay_signature'])) { $order->update(['status' => 'failed']); throw new \Exception('Signature invalid.'); }
        $order->update(['razorpay_payment_id' => $data['razorpay_payment_id'], 'razorpay_signature' => $data['razorpay_signature'], 'status' => 'paid', 'paid_at' => now()]);
        return DB::transaction(function () use ($order) {
            $items = $this->activateCart($order);
            app(CouponService::class)->redeem($order);
            return $items;
        });
    }

    /** @return CompanyAddon[] */
    public function activateCart(PaymentOrder $order): array
    {
        $lines = collect($order->meta['lines'] ?? []);
        $subtotal = max(0.01, (float) ($order->subtotal ?? $lines->sum('price')));
        $out = [];
        foreach ($lines as $l) {
            $addon = Addon::withTrashed()->findOrFail($l['addon_id']);
            // Each add-on carries its share of what was actually paid (so revenue per add-on adds up after a coupon).
            $paid = round((float) $order->amount * ((float) $l['price'] / $subtotal), 2);
            $out[] = $this->activateAddon($order, $addon, $l['cycle'], $paid, $l['duration'] ?? null, $l['days'] ?? null);
        }
        \App\Support\Entitlements::forget();
        \App\Support\PlanLimits::forgetCache();
        return $out;
    }

    private function activateAddon(PaymentOrder $order, Addon $addon, string $cycle, float $paid, ?string $duration = null, ?int $days = null): CompanyAddon
    {
        $startsAt = now();
        $length = fn (\Carbon\Carbon $from) => $this->addonExpiry($from, $cycle === 'one_time' ? 'one_time' : ($duration ?: $cycle), $days);

        // A feature (module) add-on is not a stackable pack: buying it again extends the running one instead of adding a copy.
        if ($addon->type === 'module') {
            $running = CompanyAddon::where('company_id', $order->company_id)->where('addon_id', $addon->id)->where('status', 'active')
                ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))->orderByDesc('expires_at')->first();
            if ($running && $running->expires_at && $cycle !== 'one_time') {
                $running->update(['expires_at' => $length($running->expires_at), 'amount_paid' => (float) $running->amount_paid + $paid, 'payment_order_id' => $order->id]);
                return $running;
            }
        }
        $row = CompanyAddon::create(['company_id' => $order->company_id, 'addon_id' => $addon->id, 'payment_order_id' => $order->id, 'amount_paid' => $paid, 'status' => 'active', 'billing_cycle' => $cycle, 'starts_at' => $startsAt, 'expires_at' => $length($startsAt)]);

        // A service add-on can open a whole workspace (HR, Accounts …): pick the business roles' main section again
        if ($addon->type === 'module') {
            try {
                \App\Support\Entitlements::forget();
                if ($c = \App\Models\Company::find($order->company_id)) { app(\App\Services\CompanySetupService::class)->syncDefaultRoleSections($c); }
            } catch (\Throwable $e) { \Illuminate\Support\Facades\Log::warning('Default role sections not refreshed after add-on: ' . $e->getMessage()); }
        }

        // A message pack is credit, not a running feature: its messages go into the wallet the moment it is paid for.
        $messages = (int) ($addon->config['messages'] ?? 0);
        if ($addon->type === 'message_pack' && $messages > 0) {
            $wallet = \App\Models\Wallet::firstOrCreate(['company_id' => $order->company_id], ['balance' => 0, 'total_purchased' => 0]);
            app(\App\Modules\Wallet\Repositories\WalletRepository::class)->credit($wallet, $messages, "Add-on — {$addon->name} (+" . number_format($messages) . ' messages)', (string) $order->id, 'addon');
        }
        return $row;
    }

    // ── Create addon order (single) ───────────────────────────────────────────
    public function createAddonOrder(int $companyId, int $userId, int $addonId, ?string $cycle = null, ?string $couponCode = null): array
    {
        return $this->createCartOrder($companyId, $userId, [$addonId], $cycle, $couponCode);
    }

    // ── Verify addon payment ──────────────────────────────────────────────────
    public function verifyAddonPayment(int $companyId, array $data): CompanyAddon
    {
        $order = PaymentOrder::where('razorpay_order_id', $data['razorpay_order_id'])->where('company_id', $companyId)->where('status', 'pending')->firstOrFail();
        $expected = hash_hmac('sha256', $data['razorpay_order_id'] . '|' . $data['razorpay_payment_id'], config('services.razorpay.secret'));
        if (!hash_equals($expected, $data['razorpay_signature'])) { $order->update(['status' => 'failed']); throw new \Exception('Signature invalid.'); }
        $addon = Addon::findOrFail($data['addon_id']);
        $cycle = $this->addonCycle($addon, $data['billing_cycle'] ?? null);
        // What was charged must be this add-on's price for this cycle (less any coupon recorded on the order) — otherwise a cheap
        // order could be claimed as a dearer add-on, or a monthly payment as a yearly one.
        $expectedList = $this->addonPrice($addon, $cycle);
        if (abs((float) ($order->subtotal ?? $order->amount) - $expectedList) > 0.01) {
            $order->update(['status' => 'failed']);
            \Log::warning('Add-on payment amount mismatch', ['company_id' => $companyId, 'addon_id' => $addon->id, 'cycle' => $cycle, 'paid' => (float) $order->amount, 'order' => $order->razorpay_order_id]);
            throw new \Exception('The amount paid does not match this add-on. Contact support with your payment reference.');
        }
        $order->update(['razorpay_payment_id' => $data['razorpay_payment_id'], 'status' => 'paid', 'paid_at' => now(), 'purpose' => $order->purpose === 'topup' ? 'addon' : $order->purpose]);
        $ca = $this->activateAddon($order, $addon, $cycle, (float) $order->amount);
        app(CouponService::class)->redeem($order);
        \App\Support\Entitlements::forget();
        return $ca;
    }

    // ── Superadmin: assign custom plan ────────────────────────────────────────
    public function assignCustomPlan(int $companyId, int $planId, ?string $expiresAt, ?string $notes): CompanyPlan
    {
        CompanyPlan::where('company_id', $companyId)->where('status', 'active')->update(['status' => 'upgraded']);
        $plan = Plan::findOrFail($planId);
        // no date picked: count the plan's own duration (days or months) from today
        if (!$expiresAt && $plan->duration_type !== 'unlimited' && ($plan->duration_days || $plan->duration_months)) {
            $expiresAt = $this->calculateExpiry(now(), 'custom', $plan->duration_months, $plan->duration_days);
        }
        $cp   = CompanyPlan::create([
            'company_id'      => $companyId,
            'plan_id'         => $planId,
            'duration_type'   => 'custom',
            'duration_days'   => $plan->duration_days,
            'amount_paid'     => 0,
            'status'          => 'active',
            'starts_at'       => now(),
            'expires_at'      => $expiresAt,
            'notes'           => $notes,
        ]);
        Company::where('id', $companyId)->update(['plan_id' => $planId,'plan_expires_at' => $expiresAt,'status' => 'active']);
        \App\Support\CompanyLock::forget((int) $companyId);   // renewed: everything that was switched off resumes now
        return $cp->load('plan');
    }

    // ── Superadmin: topup packages CRUD ──────────────────────────────────────
    public function topupPackages(): \Illuminate\Database\Eloquent\Collection { return TopupPackage::orderBy('sort_order')->get(); }
    public function createTopupPackage(array $d): TopupPackage   { return TopupPackage::create($d); }
    public function updateTopupPackage(int $id, array $d): TopupPackage { $p = TopupPackage::findOrFail($id); $p->update($d); return $p->fresh(); }
    public function deleteTopupPackage(int $id): void            { TopupPackage::findOrFail($id)->delete(); }
    /** A unique slug from the given text (or the name): "Extra Users" → extra-users, then extra-users-2 … if taken. */
    public function addonSlug(string $text, ?int $ignoreId = null): string
    {
        $base = \Illuminate\Support\Str::slug($text) ?: 'addon';
        $slug = $base; $i = 2;
        while (Addon::withTrashed()->where('slug', $slug)->when($ignoreId, fn ($q) => $q->where('id', '!=', $ignoreId))->exists()) { $slug = $base . '-' . $i++; }
        return $slug;
    }

    public function createAddon(array $d): Addon
    {
        $d['slug'] = $this->addonSlug($d['slug'] ?? $d['name']);
        return Addon::create($d);
    }

    /**
     * Edit an add-on. Companies that already bought it read its feature / limit live, so a change reaches all of them.
     * $applyToExisting = false keeps them on exactly what they bought: they move to a hidden copy of the add-on as it is now,
     * then the live add-on is edited (only new purchases get the change). Prices never alter what a company already paid.
     */
    public function updateAddon(int $id, array $d, bool $applyToExisting = true): Addon
    {
        $a = Addon::findOrFail($id);
        if (array_key_exists('slug', $d) || array_key_exists('name', $d)) {
            $d['slug'] = $this->addonSlug($d['slug'] ?? $d['name'] ?? $a->slug, $a->id);
        }
        DB::transaction(function () use ($a, $d, $applyToExisting) {
            $activeBuyers = CompanyAddon::where('addon_id', $a->id)->where('status', 'active')
                ->where(fn ($w) => $w->whereNull('expires_at')->orWhere('expires_at', '>', now()));
            if (!$applyToExisting && (clone $activeBuyers)->exists()) {
                $legacy = $a->replicate();
                $legacy->slug = $this->addonSlug($a->slug . '-previous');
                $legacy->is_active = false;
                $legacy->save();
                $legacy->delete();                                  // off sale, but still readable by the companies that hold it
                CompanyAddon::whereIn('id', (clone $activeBuyers)->pluck('id'))->update(['addon_id' => $legacy->id]);
            }
            $a->update($d);
        });
        \App\Support\Entitlements::forget();
        \App\Support\PlanLimits::forgetCache();
        return $a->fresh();
    }
    public function superAdminPlans(): \Illuminate\Database\Eloquent\Collection { return Plan::withTrashed()->withCount('companies')->orderBy('sort_order')->orderBy('price')->get(); }
    public function superAdminAddons(): \Illuminate\Database\Eloquent\Collection
    {
        // `-previous` copies exist only to keep old buyers on what they bought — they are not for editing, so keep them out of the list
        return Addon::withTrashed()
            ->withCount(['companyAddons as active_buyers' => fn ($q) => $q->where('status', 'active')->where(fn ($w) => $w->whereNull('expires_at')->orWhere('expires_at', '>', now()))])
            ->get()->reject(fn ($a) => $a->deleted_at && str_contains($a->slug, '-previous'))->values();
    }

    // ── Helpers ───────────────────────────────────────────────────────────────
    /** Plan price for a duration. A yearly price set by the superadmin wins; otherwise the old 20%-off rule applies. */
    public function calculatePrice(Plan $plan, string $durationType): float
    {
        $base = (float) $plan->price;
        $offer = $plan->billingOffer();
        $off = fn (string $k) => $offer[$k] ?? Plan::DEFAULT_BILLING[$k];
        $yearly = $plan->price_yearly !== null ? (float) $plan->price_yearly : $base * 12 * (1 - $off('yearly') / 100);
        return match ($durationType) {
            'monthly'  => $base,
            '3month'   => $base * 3 * (1 - $off('3month') / 100),
            '6month'   => $base * 6 * (1 - $off('6month') / 100),
            'yearly', '12month' => $yearly,
            default    => $base,
        };
    }

    /** Staff-only custom period: pro-rata (monthly price ÷ 30 × days), a typed amount, or free. */
    public function customPrice(float $monthly, array $c): float
    {
        return match ($c['mode'] ?? 'prorata') {
            'free'   => 0.0,
            'manual' => round(max(0, (float) ($c['amount'] ?? 0)), 2),
            default  => round($monthly / 30 * (int) ($c['days'] ?? 0), 2),
        };
    }

    /** When an add-on bought now for this duration ends (null = one time / no expiry). */
    public function addonExpiry(\Carbon\Carbon $from, string $duration, ?int $days = null): ?\Carbon\Carbon
    {
        return match ($duration) {
            'one_time' => null,
            'custom'   => $from->copy()->addDays(max(1, (int) $days)),
            'yearly'   => $from->copy()->addYear(),
            '3month'   => $from->copy()->addMonths(3),
            '6month'   => $from->copy()->addMonths(6),
            default    => $from->copy()->addMonth(),
        };
    }

    /** Refuse a billing period the plan does not sell. */
    private function assertOffered(Plan $plan, string $durationType): void
    {
        if (!$plan->offersDuration($durationType)) {
            throw \Illuminate\Validation\ValidationException::withMessages(['duration_type' => ["{$plan->name} is not sold for that billing period."]]);
        }
    }


    /** What an add-on costs for a cycle. One-time add-ons have a single price; yearly falls back to 12 × monthly. */
    public function addonPrice(Addon $addon, string $cycle): float
    {
        if ($addon->billing_cycle === 'one_time') { return (float) $addon->price; }
        return $cycle === 'yearly'
            ? (float) ($addon->price_yearly ?? $addon->price * 12)
            : (float) $addon->price;
    }

    /** The cycle a purchase actually uses: one-time add-ons ignore the request; everything else is monthly or yearly. */
    public function addonCycle(Addon $addon, ?string $requested): string
    {
        if ($addon->billing_cycle === 'one_time') { return 'one_time'; }
        return $requested === 'yearly' ? 'yearly' : 'monthly';
    }

    private function calculateExpiry(\Carbon\Carbon $start, string $durationType, ?int $months, ?int $days = null): ?\Carbon\Carbon
    {
        if ($durationType === 'unlimited') return null;
        if ($durationType === 'custom' && $days) return $start->copy()->addDays($days);
        $m = match ($durationType) {
            'monthly'  => 1,
            '3month'   => 3,
            '6month'   => 6,
            'yearly'   => 12,
            '12month'  => 12,
            'custom'   => $months ?? 1,
            default    => 1,
        };
        return $start->copy()->addMonths($m);
    }
}
