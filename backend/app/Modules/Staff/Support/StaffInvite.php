<?php

namespace App\Modules\Staff\Support;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

/** Invites a staff member by email: a link (valid 7 days) opens the "set your password" page — nobody else ever knows the password. */
class StaffInvite
{
    /** @return array{sent:bool, link:string} sent=false when the mail could not be sent (or the mailer only writes to the log): the admin can pass the link on. */
    public static function send(User $user, ?string $invitedBy = null): array
    {
        $token = Str::random(64);
        // the reset flow accepts a token for 60 minutes after created_at — a created_at a week ahead makes the invite last a week
        DB::table('password_reset_tokens')->updateOrInsert(['email' => $user->email], ['token' => Hash::make($token), 'created_at' => now()->addDays(7)]);
        $base = rtrim((string) (config('app.frontend_url') ?: config('app.url')), '/');
        $link = $base . '/reset-password?' . http_build_query(['token' => $token, 'email' => $user->email]);

        $sent = false;
        if (config('mail.default') !== 'log') {
            try {
                $company = $user->company?->name ?: 'your team';
                Mail::raw("Hello {$user->name},\n\n" . ($invitedBy ? "{$invitedBy} has" : 'You have been') . " added you to {$company}.\nSet your own password here (the link works for 7 days):\n\n{$link}\n\nIf you were not expecting this, ignore this email.",
                    fn ($m) => $m->to($user->email)->subject("You're invited to {$company}"));
                $sent = true;
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::warning('Staff invite email failed: ' . $e->getMessage(), ['user' => $user->id]);
            }
        }
        return ['sent' => $sent, 'link' => $link];
    }
}
