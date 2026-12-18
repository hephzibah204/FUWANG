<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * NINAuth provider row (Band 7) plus webhook event storage.
 *
 * The row ships disabled with no endpoint and no credentials: the
 * provider becomes a candidate only after base_url, client_id,
 * client_secret and enterprise_id are entered in admin settings.
 * No secret is ever seeded by migration.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('custom_apis')
            && !DB::table('custom_apis')->where('provider_identifier', 'ninauth')->exists()) {
            DB::table('custom_apis')->insert([
                'name' => 'NINAuth',
                'provider_identifier' => 'ninauth',
                'service_type' => 'nin_verification',
                'supported_modes' => json_encode(['nin', 'phone', 'share_code', 'selfie']),
                'endpoint' => '',
                'config' => json_encode([]),
                'status' => 0,
                'priority' => 7,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        if (!Schema::hasTable('ninauth_webhook_events')) {
            Schema::create('ninauth_webhook_events', function (Blueprint $table) {
                $table->id();
                $table->string('event_type')->nullable();
                $table->string('verification_id')->nullable()->index();
                $table->json('payload')->nullable();
                $table->json('headers')->nullable();
                $table->string('status')->default('received_unverified')->index();
                $table->json('report_payload')->nullable();
                $table->timestamp('report_fetched_at')->nullable();
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('ninauth_webhook_events');
        if (Schema::hasTable('custom_apis')) {
            DB::table('custom_apis')->where('provider_identifier', 'ninauth')->delete();
        }
    }
};
