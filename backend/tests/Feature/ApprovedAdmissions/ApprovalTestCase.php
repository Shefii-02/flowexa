<?php

namespace Tests\Feature\ApprovedAdmissions;

use App\Models\Lead;
use App\Models\ListingSale;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** The tables a sale, its incentive and a lead's approval touch, on the in-memory sqlite DB. */
abstract class ApprovalTestCase extends TestCase
{
    protected const CO = 1, STAFF = 10, LEAD_BOSS = 11;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake();
        Schema::create('companies', function (Blueprint $t) { $t->id(); $t->string('name')->default('Co'); $t->json('settings')->nullable(); $t->softDeletes(); $t->timestamps(); });
        Schema::create('users', function (Blueprint $t) { $t->id(); $t->unsignedBigInteger('company_id'); $t->string('name'); $t->boolean('is_active')->default(true); $t->unsignedInteger('max_leads')->default(50); $t->softDeletes(); $t->timestamps(); });
        Schema::create('contacts', function (Blueprint $t) { $t->id(); $t->unsignedBigInteger('company_id'); $t->string('name')->nullable(); $t->string('phone')->nullable(); $t->timestamps(); });
        Schema::create('lead_stages', function (Blueprint $t) { $t->id(); $t->unsignedBigInteger('company_id'); $t->string('key'); $t->string('label'); $t->string('color')->nullable(); $t->string('type'); $t->unsignedInteger('sort')->default(0); $t->boolean('is_default')->default(false); $t->timestamps(); $t->unique(['company_id', 'key']); });
        Schema::create('leads', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('company_id'); $t->unsignedBigInteger('contact_id')->nullable(); $t->unsignedBigInteger('assigned_to')->nullable(); $t->unsignedBigInteger('listing_id')->nullable();
            $t->decimal('sale_value', 12, 2)->nullable(); $t->string('stage')->default('new'); $t->timestamp('assigned_at')->nullable(); $t->timestamp('enrolled_at')->nullable(); $t->timestamp('lost_at')->nullable();
            $t->timestamp('verified_at')->nullable(); $t->unsignedBigInteger('verified_by')->nullable(); $t->timestamp('verification_rejected_at')->nullable(); $t->unsignedBigInteger('verification_rejected_by')->nullable();
            $t->string('verification_reject_reason')->nullable(); $t->string('lost_reason_category')->nullable(); $t->string('close_reason')->nullable(); $t->unsignedBigInteger('original_owner_id')->nullable(); $t->softDeletes(); $t->timestamps();
        });
        Schema::create('listings', function (Blueprint $t) { $t->id(); $t->unsignedBigInteger('company_id'); $t->string('title'); $t->string('type')->default('course'); $t->string('currency', 8)->default('INR'); $t->decimal('incentive_percentage', 6, 2)->nullable(); $t->softDeletes(); $t->timestamps(); });
        Schema::create('listing_sales', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('company_id'); $t->unsignedBigInteger('listing_id')->nullable(); $t->unsignedBigInteger('lead_id')->nullable(); $t->unsignedBigInteger('contact_id')->nullable(); $t->unsignedBigInteger('staff_id');
            $t->string('item_label')->nullable(); $t->decimal('amount', 12, 2); $t->string('currency', 8)->default('INR'); $t->date('sold_at'); $t->unsignedBigInteger('incentive_id')->nullable(); $t->text('note')->nullable();
            $t->unsignedBigInteger('created_by')->nullable(); $t->softDeletes(); $t->timestamps();
        });
        (require base_path('database/migrations/2027_01_19_000001_add_incentive_deferred_to_listing_sales.php'))->up();
        Schema::create('hr_incentive_rules', function (Blueprint $t) { $t->id(); $t->unsignedBigInteger('company_id'); $t->string('name'); $t->string('category')->nullable(); $t->string('kind')->default('percent'); $t->decimal('percent', 8, 2)->nullable(); $t->decimal('fixed_amount', 12, 2)->nullable(); $t->unsignedInteger('sort_order')->default(0); $t->boolean('is_active')->default(true); $t->timestamps(); });
        Schema::create('hr_incentives', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('company_id'); $t->unsignedBigInteger('user_id'); $t->unsignedBigInteger('incentive_rule_id')->nullable(); $t->string('source_type')->nullable(); $t->unsignedBigInteger('source_id')->nullable();
            $t->string('title'); $t->decimal('base_amount', 12, 2)->default(0); $t->decimal('amount', 12, 2)->default(0); $t->date('earned_on'); $t->string('status')->default('pending'); $t->unsignedBigInteger('payroll_item_id')->nullable();
            $t->unsignedBigInteger('approved_by')->nullable(); $t->text('note')->nullable(); $t->timestamps();
        });
        Schema::create('hr_staff_targets', function (Blueprint $t) { $t->id(); $t->unsignedBigInteger('company_id'); $t->unsignedBigInteger('user_id'); $t->string('month', 7)->nullable(); $t->decimal('monthly_target', 14, 2)->default(0); $t->timestamps(); });
        Schema::create('hr_staff_profiles', function (Blueprint $t) { $t->id(); $t->unsignedBigInteger('company_id'); $t->unsignedBigInteger('user_id'); $t->decimal('monthly_target', 14, 2)->default(0); $t->boolean('is_active')->default(true); $t->timestamps(); });
        Schema::create('lead_events', function (Blueprint $t) { $t->id(); $t->unsignedBigInteger('lead_id'); $t->unsignedBigInteger('company_id'); $t->unsignedBigInteger('user_id')->nullable(); $t->string('event'); $t->json('payload')->nullable(); $t->timestamps(); });
        Schema::create('user_notifications', function (Blueprint $t) { $t->id(); $t->unsignedBigInteger('company_id')->nullable(); $t->unsignedBigInteger('user_id'); $t->string('category')->nullable(); $t->string('type'); $t->string('title'); $t->text('body')->nullable(); $t->json('data')->nullable(); $t->timestamp('read_at')->nullable(); $t->timestamps(); });

        DB::table('companies')->insert(['id' => self::CO, 'name' => 'Co', 'created_at' => now(), 'updated_at' => now()]);
        foreach ([self::STAFF => 'Staff', self::LEAD_BOSS => 'Boss'] as $id => $n) { DB::table('users')->insert(['id' => $id, 'company_id' => self::CO, 'name' => $n, 'created_at' => now(), 'updated_at' => now()]); }
        DB::table('listings')->insert(['id' => 1, 'company_id' => self::CO, 'title' => 'Course A', 'type' => 'course', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('hr_incentive_rules')->insert(['company_id' => self::CO, 'name' => 'Course 10%', 'category' => 'course', 'kind' => 'percent', 'percent' => 10, 'created_at' => now(), 'updated_at' => now()]);
    }

    /** Turn the "count only approved admissions" setting on or off for the company. */
    protected function countApprovedOnly(bool $on, ?string $since = null, array $more = []): void
    {
        DB::table('companies')->where('id', self::CO)->update(['settings' => json_encode(['lead_rules' => ['count_approved_only' => $on, 'count_approved_since' => $since] + $more])]);
    }

    protected function lead(bool $verified = false, string $stage = 'enrolled', float $value = 20000): Lead
    {
        $l = new Lead();
        // built the way an existing lead looks (an owner, but no role rows yet): the roles that fill themselves at assign time are not part of what these tests are about
        Lead::withoutEvents(fn () => $l->forceFill(['company_id' => self::CO, 'assigned_to' => self::STAFF, 'listing_id' => 1, 'sale_value' => $value, 'stage' => $stage, 'enrolled_at' => now(), 'verified_at' => $verified ? now() : null])->save());
        return $l;
    }

    /** A sale for a lead, recorded the way conversion records it. */
    protected function sale(Lead $lead, float $amount = 20000): ListingSale
    {
        return app(\App\Modules\Hr\Support\SalesService::class)->record(self::CO, [
            'listing_id' => 1, 'lead_id' => $lead->id, 'staff_id' => self::STAFF, 'amount' => $amount, 'sold_at' => now()->toDateString(), 'created_by' => self::LEAD_BOSS,
        ]);
    }
}
