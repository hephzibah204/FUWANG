<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
 public function up(): void {
  if (Schema::hasTable('api_tokens') && !Schema::hasColumn('api_tokens','environment')) {
   Schema::table('api_tokens', fn(Blueprint $t)=>$t->string('environment',10)->default('live')->index());
  }
  if (!Schema::hasTable('developer_webhook_endpoints')) {
   Schema::create('developer_webhook_endpoints', function(Blueprint $t){
    $t->id(); $t->unsignedBigInteger('user_id')->index(); $t->string('url',2048);
    $t->text('secret_encrypted'); $t->json('events')->nullable(); $t->boolean('is_active')->default(true);
    $t->timestamp('last_delivered_at')->nullable(); $t->timestamps();
   });
  }
  if (!Schema::hasTable('developer_webhook_deliveries')) {
   Schema::create('developer_webhook_deliveries', function(Blueprint $t){
    $t->id(); $t->unsignedBigInteger('endpoint_id')->index(); $t->unsignedBigInteger('user_id')->index();
    $t->string('event_id',64)->unique(); $t->string('event_type',80)->index(); $t->json('payload');
    $t->string('status',20)->default('pending')->index(); $t->unsignedInteger('attempts')->default(0);
    $t->unsignedSmallInteger('response_code')->nullable(); $t->timestamp('next_retry_at')->nullable();
    $t->timestamp('delivered_at')->nullable(); $t->timestamps();
   });
  }
 }
 public function down(): void {
  Schema::dropIfExists('developer_webhook_deliveries');
  Schema::dropIfExists('developer_webhook_endpoints');
  if (Schema::hasTable('api_tokens') && Schema::hasColumn('api_tokens','environment')) {
   Schema::table('api_tokens', fn(Blueprint $t)=>$t->dropColumn('environment'));
  }
 }
};
