<?php

namespace App\Support;

use App\Models\ApiToken;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * After any password reset/change, old sessions and API tokens must
 * not survive: an attacker session or leaked token would otherwise
 * outlive the victim's reset.
 */
class CredentialRevocation
{
    public static function revokeAll(User $user, ?string $exceptSessionId = null): void
    {
        ApiToken::query()
            ->where('user_id', $user->id)
            ->whereNull('revoked_at')
            ->update(['revoked_at' => now()]);

        if (Schema::hasTable('sessions')) {
            $query = DB::table('sessions')->where('user_id', $user->id);
            if ($exceptSessionId) {
                $query->where('id', '!=', $exceptSessionId);
            }
            $query->delete();
        }

        $user->forceFill(['remember_token' => Str::random(60)])->saveQuietly();
    }
}
