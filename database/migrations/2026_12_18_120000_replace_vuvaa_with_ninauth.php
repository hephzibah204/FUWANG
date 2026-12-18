<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Owner ruling 2026-12-18: replace Vuvaa with NINAuth.
 *
 * Vuvaa rows are disabled (history and records stay readable;
 * nothing is deleted). NINAuth takes Vuvaa's routing place:
 * priority 1 / Band 1 for nin, phone, share_code and selfie.
 * The row is enabled only when client credentials already exist
 * in admin settings; no secret is seeded here.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('custom_apis')) {
            return;
        }

        $columns = Schema::getColumnListing('custom_apis');
        $has = fn (string $column) => in_array($column, $columns, true);

        // Retire Vuvaa without deleting its rows or history.
        DB::table('custom_apis')
            ->where(function ($q) {
                $q->where('provider_identifier', 'like', '%vuvaa%')
                    ->orWhere('name', 'like', '%vuvaa%');
            })
            ->update(['status' => 0, 'updated_at' => now()]);

        $clientId = '';
        $clientSecret = '';
        $baseUrl = 'https://app.ninauth.nimc.gov.ng';
        $enterpriseId = '';
        $requestReason = '';
        if (Schema::hasTable('system_settings')) {
            $settings = DB::table('system_settings')
                ->whereIn('key', [
                    'ninauth_client_id', 'ninauth_client_secret', 'ninauth_base_url',
                    'ninauth_enterprise_id', 'ninauth_request_reason',
                ])
                ->pluck('value', 'key');
            $clientId = trim((string) ($settings['ninauth_client_id'] ?? ''));
            $clientSecret = trim((string) ($settings['ninauth_client_secret'] ?? ''));
            $baseUrl = trim((string) ($settings['ninauth_base_url'] ?? '')) ?: $baseUrl;
            $enterpriseId = trim((string) ($settings['ninauth_enterprise_id'] ?? ''));
            $requestReason = trim((string) ($settings['ninauth_request_reason'] ?? ''));
        }
        if ($enterpriseId === '' && str_starts_with(strtoupper($clientId), 'ENT')) {
            $enterpriseId = $clientId;
        }
        $configured = $clientId !== '' && $clientSecret !== '' && $enterpriseId !== '';

        $rows = DB::table('custom_apis')->where('provider_identifier', 'ninauth')->get();
        if ($rows->isEmpty()) {
            $insert = [
                'name' => 'NINAuth',
                'provider_identifier' => 'ninauth',
                'service_type' => 'nin_verification',
                'endpoint' => $baseUrl,
                'config' => json_encode(array_filter([
                    'base_url' => $baseUrl,
                    'client_id' => $clientId,
                    'client_secret' => $clientSecret,
                    'enterprise_id' => $enterpriseId,
                    'request_reason' => $requestReason,
                ], fn ($v) => $v !== '')),
                'status' => $configured ? 1 : 0,
                'created_at' => now(),
                'updated_at' => now(),
            ];
            if ($has('supported_modes')) {
                $insert['supported_modes'] = json_encode(['nin', 'phone', 'share_code', 'selfie']);
            }
            if ($has('priority')) {
                $insert['priority'] = 1;
            }
            DB::table('custom_apis')->insert($insert);

            return;
        }

        foreach ($rows as $row) {
            $cfg = is_string($row->config ?? null) ? (json_decode($row->config, true) ?: []) : [];
            foreach ([
                'base_url' => $baseUrl,
                'client_id' => $clientId,
                'client_secret' => $clientSecret,
                'enterprise_id' => $enterpriseId,
                'request_reason' => $requestReason,
            ] as $field => $value) {
                if ($value !== '' && empty($cfg[$field])) {
                    $cfg[$field] = $value;
                }
            }
            $rowConfigured = $configured
                || (!empty($cfg['client_id']) && !empty($cfg['client_secret'])
                    && (!empty($cfg['enterprise_id']) || str_starts_with(strtoupper((string) $cfg['client_id']), 'ENT')));

            $update = [
                'name' => 'NINAuth',
                'service_type' => 'nin_verification',
                'endpoint' => !empty($row->endpoint) ? $row->endpoint : $baseUrl,
                'config' => json_encode($cfg),
                'status' => $rowConfigured ? 1 : 0,
                'updated_at' => now(),
            ];
            if ($has('supported_modes')) {
                $update['supported_modes'] = json_encode(['nin', 'phone', 'share_code', 'selfie']);
            }
            if ($has('priority')) {
                $update['priority'] = 1;
            }
            DB::table('custom_apis')->where('id', $row->id)->update($update);
        }
    }

    public function down(): void
    {
        // Replacement is an owner ruling; do not re-enable Vuvaa.
    }
};
