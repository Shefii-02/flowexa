<?php

namespace Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** A deleted team chat is recoverable for 30 days, then `team-chat:purge-deleted` removes it for good. */
class PurgeDeletedTeamChatsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Schema::create('team_chats', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('company_id'); $t->string('type')->default('group'); $t->string('name')->nullable(); $t->string('direct_key')->nullable();
            $t->timestamp('deleted_at')->nullable(); $t->unsignedBigInteger('deleted_by')->nullable(); $t->boolean('purge_media')->default(true); $t->timestamps();
        });
        Schema::create('team_chat_members', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('chat_id'); $t->unsignedBigInteger('user_id'); $t->timestamp('hidden_at')->nullable(); $t->unsignedBigInteger('cleared_prev_id')->nullable(); $t->boolean('hidden')->default(false);
        });
        Schema::create('team_chat_messages', function (Blueprint $t) { $t->id(); $t->unsignedBigInteger('chat_id'); });
        Schema::create('media_library', function (Blueprint $t) { $t->id(); $t->unsignedBigInteger('company_id')->nullable(); $t->string('source')->nullable(); $t->unsignedBigInteger('source_id')->nullable(); $t->unsignedBigInteger('folder_id')->nullable(); $t->string('disk')->nullable(); $t->string('path')->nullable(); $t->integer('size')->default(0); $t->timestamps(); $t->softDeletes(); });
        Schema::create('companies', function (Blueprint $t) { $t->id(); $t->string('name')->nullable(); $t->timestamps(); $t->softDeletes(); });
        Schema::create('media_folders', function (Blueprint $t) { $t->id(); $t->unsignedBigInteger('company_id')->nullable(); $t->unsignedBigInteger('team_chat_id')->nullable(); $t->timestamps(); $t->softDeletes(); });
    }

    private function chat(string $name, ?string $deletedAt): int
    {
        return (int) DB::table('team_chats')->insertGetId(['company_id' => 1, 'name' => $name, 'deleted_at' => $deletedAt, 'created_at' => now(), 'updated_at' => now()]);
    }

    public function test_only_chats_deleted_more_than_30_days_ago_are_removed_and_a_dry_run_changes_nothing(): void
    {
        $live = $this->chat('Live', null);
        $recent = $this->chat('Deleted 5 days ago', now()->subDays(5)->toDateTimeString());
        $old = $this->chat('Deleted 31 days ago', now()->subDays(31)->toDateTimeString());

        $this->artisan('team-chat:purge-deleted', ['--dry-run' => true])->assertSuccessful();
        $this->assertSame(3, DB::table('team_chats')->count());

        $this->artisan('team-chat:purge-deleted')->assertSuccessful();
        $this->assertEqualsCanonicalizing([$live, $recent], DB::table('team_chats')->pluck('id')->map(fn ($i) => (int) $i)->all());   // the old one is gone, the recoverable one stays
    }

    public function test_a_personal_recovery_window_older_than_30_days_is_closed_but_a_newer_one_stays(): void
    {
        $c = $this->chat('Group', null);
        DB::table('team_chat_members')->insert([
            ['chat_id' => $c, 'user_id' => 1, 'hidden_at' => now()->subDays(40), 'cleared_prev_id' => 7, 'hidden' => true],
            ['chat_id' => $c, 'user_id' => 2, 'hidden_at' => now()->subDays(3), 'cleared_prev_id' => 9, 'hidden' => true],
        ]);

        $this->artisan('team-chat:purge-deleted')->assertSuccessful();

        $old = DB::table('team_chat_members')->where('user_id', 1)->first();
        $new = DB::table('team_chat_members')->where('user_id', 2)->first();
        $this->assertNull($old->hidden_at);      // can no longer be restored …
        $this->assertSame(1, (int) $old->hidden); // … but it stays deleted for them
        $this->assertNotNull($new->hidden_at);   // still inside the 30 days
        $this->assertSame(9, (int) $new->cleared_prev_id);
    }
}
