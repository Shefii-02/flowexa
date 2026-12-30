<?php

namespace App\Console\Commands;

use App\Modules\TeamChat\Http\Controllers\TeamChatController;
use App\Modules\TeamChat\Support\TeamChatFiles;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Deleting a team chat or group is recoverable for 30 days. After that this removes it for good — the conversation, its messages and (when the person
 * who deleted it chose so) its files — and forgets the "deleted / cleared for me" marks that can no longer be restored.
 *
 *   php artisan team-chat:purge-deleted --dry-run   # list what would go
 *   php artisan team-chat:purge-deleted             # daily (scheduled)
 */
class PurgeDeletedTeamChats extends Command
{
    protected $signature = 'team-chat:purge-deleted {--dry-run : list what would be removed, change nothing}';
    protected $description = 'Permanently remove team chats deleted more than 30 days ago';

    public function handle(): int
    {
        $cut = now()->subDays(TeamChatController::RECOVER_DAYS);
        $dry = (bool) $this->option('dry-run');
        $chats = DB::table('team_chats')->whereNotNull('deleted_at')->where('deleted_at', '<=', $cut)->get(['id', 'type', 'name', 'deleted_at', 'purge_media']);

        foreach ($chats as $c) {
            $this->line(($dry ? '[dry-run] ' : '') . "chat #{$c->id} ({$c->type}" . ($c->name ? " “{$c->name}”" : '') . ") deleted {$c->deleted_at}" . ($c->purge_media ? ' — files go too' : ' — files kept in the Media Library'));
            if ($dry) { continue; }
            try {
                TeamChatFiles::purgeChat((int) $c->id, (bool) $c->purge_media);
                DB::table('team_chats')->where('id', $c->id)->delete();
            } catch (\Throwable $e) { report($e); $this->warn("   could not remove #{$c->id}: {$e->getMessage()}"); }
        }

        // "deleted / cleared for me" older than the window can no longer be restored: forget the bookkeeping (the hide / clear itself stays)
        $stale = DB::table('team_chat_members')->whereNotNull('hidden_at')->where('hidden_at', '<=', $cut);
        $n = (clone $stale)->count();
        if (!$dry) { $stale->update(['hidden_at' => null, 'cleared_prev_id' => null]); }

        $this->info(($dry ? 'Would remove ' : 'Removed ') . "{$chats->count()} chat(s); " . ($dry ? 'would close' : 'closed') . " {$n} personal recovery window(s).");

        return self::SUCCESS;
    }
}
