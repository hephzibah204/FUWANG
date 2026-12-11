<?php

use App\Services\Vuvaa\VuvaaClient;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Owner ruling 2026-12-11: Vuvaa demo restored. Enable Vuvaa provider
 * rows on the demo configuration unless complete live credentials are
 * already stored on the row, which are left untouched.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('custom_apis')) {
            return;
        }

        $demo = VuvaaClient::DEMO_CONFIG;
        $rows = DB::table('custom_apis')
            ->where('provider_identifier', 'like', '%vuvaa%')
            ->orWhere('name', 'like', '%vuvaa%')
            ->get();

        foreach ($rows as $row) {
            $cfg = is_string($row->config ?? null) ? (json_decode($row->config, true) ?: []) : [];
            $username = strtolower((string) ($cfg['username'] ?? ''));
            $endpoint = strtolower((string) ($row->endpoint ?? ''));
            $hasLive = $username !== '' && !str_contains($username, 'demo')
                && $endpoint !== '' && !str_contains($endpoint, '/demo')
                && !empty($cfg['password']) && !empty($cfg['encryption_key']) && !empty($cfg['encryption_iv']);

            if ($hasLive) {
                DB::table('custom_apis')->where('id', $row->id)->update(['status' => 1]);
                continue;
            }

            $cfg = array_merge($cfg, [
                'username' => $demo['username'],
                'password' => $demo['password'],
                'encryption_key' => $demo['encryption_key'],
                'encryption_iv' => $demo['encryption_iv'],
                'reason' => $cfg['reason'] ?? 'nyscCheck',
            ]);

            DB::table('custom_apis')->where('id', $row->id)->update([
                'endpoint' => $demo['endpoint'],
                'config' => json_encode($cfg),
                'status' => 1,
                'updated_at' => now(),
            ]);
        }

        if ($rows->isEmpty()) {
            DB::table('custom_apis')->insert([
                'name' => 'VUVAA',
                'provider_identifier' => 'vuvaa',
                'service_type' => 'nin',
                'endpoint' => $demo['endpoint'],
                'config' => json_encode([
                    'username' => $demo['username'],
                    'password' => $demo['password'],
                    'encryption_key' => $demo['encryption_key'],
                    'encryption_iv' => $demo['encryption_iv'],
                    'reason' => 'nyscCheck',
                ]),
                'status' => 1,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        // Demo restoration is an owner ruling; nothing to roll back.
    }
};
