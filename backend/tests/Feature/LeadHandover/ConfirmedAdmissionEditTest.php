<?php

namespace Tests\Feature\LeadHandover;

use App\Models\Lead;
use App\Models\User;
use App\Modules\Lead\DTOs\UpdateLeadDTO;
use App\Modules\Lead\Exceptions\LeadException;
use App\Modules\Lead\Services\LeadService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Conversion details can be corrected while the admission awaits confirmation; once confirmed only an admin may change them. */
class ConfirmedAdmissionEditTest extends HandoverTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Schema::create('roles', function (Blueprint $t) { $t->id(); $t->string('name'); $t->timestamps(); });
        Schema::table('users', function (Blueprint $t) { $t->unsignedBigInteger('role_id')->nullable(); $t->json('extra_permissions')->nullable(); });
        $owner = DB::table('roles')->insertGetId(['name' => 'owner', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('users')->where('id', self::C)->update(['role_id' => $owner]);
        (require base_path('database/migrations/2026_10_23_000001_create_staff_access_sections.php'))->up();
        Schema::table('leads', function (Blueprint $t) { $t->unsignedBigInteger('listing_id')->nullable(); $t->decimal('sale_value', 12, 2)->nullable(); $t->timestamp('verified_at')->nullable(); $t->timestamp('verification_rejected_at')->nullable(); });
        $this->app->bind(\App\Modules\Lead\Repositories\Interfaces\LeadRepositoryInterface::class, fn () => new class extends \App\Modules\Lead\Repositories\LeadRepository {
            public function findById(int $id, int $companyId): ?Lead { return Lead::where('company_id', $companyId)->find($id); }   // the real one eager-loads tables this test does not need
            public function update(Lead $lead, UpdateLeadDTO $dto): Lead { $lead->update(array_filter(['listing_id' => $dto->listingId, 'sale_value' => $dto->saleValue], fn ($v) => $v !== null)); return $lead->fresh(); }
        });
    }

    private function enrolled(bool $confirmed): Lead
    {
        $l = $this->lead(self::A, 'enrolled'); $l->forceFill(['listing_id' => 1, 'sale_value' => 1000, 'verified_at' => $confirmed ? now() : null])->save();
        return $l;
    }
    private function edit(Lead $l, int $by, array $changes): Lead
    {
        $dto = new UpdateLeadDTO(listingId: $changes['listing_id'] ?? null, saleValue: $changes['sale_value'] ?? null);
        return app(LeadService::class)->update($l->id, self::CO, $by, true, $dto);
    }

    public function test_while_confirmation_is_pending_the_staff_member_can_correct_the_deal(): void
    {
        $l = $this->enrolled(false);
        $this->edit($l, self::A, ['sale_value' => 1200, 'listing_id' => 2]);
        $this->assertEquals(1200, $l->fresh()->sale_value);
        $this->assertSame(2, (int) $l->fresh()->listing_id);
    }

    public function test_once_confirmed_only_an_admin_can_change_the_product_or_the_deal_value(): void
    {
        $l = $this->enrolled(true);
        try { $this->edit($l, self::A, ['sale_value' => 900]); $this->fail('a staff member must not change a confirmed deal'); }
        catch (LeadException $e) { $this->assertSame('admission_confirmed', $e->getErrorCode()); }
        $this->assertEquals(1000, $l->fresh()->sale_value);

        $this->edit($l, self::A, ['sale_value' => 1000, 'listing_id' => 1]);                               // saving the same values is not a change
        $this->edit($l, self::C, ['sale_value' => 900]);                                                    // C is the company owner
        $this->assertEquals(900, $l->fresh()->sale_value);
    }

    public function test_the_same_helper_decides_for_everyone(): void
    {
        $this->assertTrue(LeadService::mayEditConfirmed(User::find(self::C)));
        $this->assertFalse(LeadService::mayEditConfirmed(User::find(self::A)));
        $this->assertFalse(LeadService::mayEditConfirmed(null));
    }
}
