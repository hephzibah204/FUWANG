<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Developer API consent chain, retention and abuse controls.
 *
 * - DPA/terms acceptance on the developer (users).
 * - Per-key daily spend cap + suspension on api_tokens, tracked in
 *   developer_api_daily_spend; abuse audit in developer_api_abuse_events.
 * - Consent attestation columns on verification_results and
 *   developer_api_request_logs, plus a hashed identifier for
 *   same-identifier velocity detection (never the raw identifier).
 * - verification_results.response_data becomes longText and existing
 *   plaintext JSON rows are encrypted in place (enc:v1: prefix, read
 *   by App\Casts\EncryptedJson with a plaintext fallback, so a row
 *   missed here or written by old code still reads correctly).
 */
return new class extends Migration {
 public function up(): void {
  foreach (['dpa_accepted_at','terms_accepted_at'] as $c) {
   if (!Schema::hasColumn('users',$c)) Schema::table('users',fn(Blueprint $t)=>$t->timestamp($c)->nullable());
  }
  foreach (['dpa_version','terms_version'] as $c) {
   if (!Schema::hasColumn('users',$c)) Schema::table('users',fn(Blueprint $t)=>$t->string($c,20)->nullable());
  }
  if (!Schema::hasColumn('api_tokens','daily_spend_cap_kobo')) Schema::table('api_tokens',fn(Blueprint $t)=>$t->unsignedBigInteger('daily_spend_cap_kobo')->nullable());
  if (!Schema::hasColumn('api_tokens','suspended_at')) Schema::table('api_tokens',fn(Blueprint $t)=>$t->timestamp('suspended_at')->nullable());
  if (!Schema::hasColumn('api_tokens','suspension_reason')) Schema::table('api_tokens',fn(Blueprint $t)=>$t->string('suspension_reason')->nullable());

  if (Schema::hasTable('verification_results')) {
   // Ciphertext is longer than the JSON it replaces; widen first.
   try { Schema::table('verification_results',fn(Blueprint $t)=>$t->longText('response_data')->nullable()->change()); } catch (\Throwable) {}
   foreach (['consent_method'=>'string','consent_reason'=>'string'] as $c=>$type) {
    if (!Schema::hasColumn('verification_results',$c)) Schema::table('verification_results',fn(Blueprint $t)=>$t->string($c,60)->nullable());
   }
   foreach (['consent_obtained_at','data_erased_at'] as $c) {
    if (!Schema::hasColumn('verification_results',$c)) Schema::table('verification_results',fn(Blueprint $t)=>$t->timestamp($c)->nullable());
   }
   if (!Schema::hasColumn('verification_results','amount_charged_kobo')) Schema::table('verification_results',fn(Blueprint $t)=>$t->bigInteger('amount_charged_kobo')->nullable());
   // Encrypt existing plaintext rows in place, chunked. Rows that are
   // already encrypted, empty, or not valid JSON are left untouched:
   // the cast's plaintext fallback keeps them readable either way.
   DB::table('verification_results')->whereNotNull('response_data')->where('response_data','<>','')
    ->orderBy('id')->chunkById(200,function($rows){
     foreach ($rows as $r) {
      $raw=(string)$r->response_data;
      if (str_starts_with($raw,'enc:v1:')) continue;
      json_decode($raw);
      if (json_last_error()!==JSON_ERROR_NONE) continue;
      DB::table('verification_results')->where('id',$r->id)
       ->update(['response_data'=>'enc:v1:'.Crypt::encryptString($raw)]);
     }
    });
  }

  if (Schema::hasTable('developer_api_request_logs')) {
   foreach (['consent_method','consent_reason'] as $c) {
    if (!Schema::hasColumn('developer_api_request_logs',$c)) Schema::table('developer_api_request_logs',fn(Blueprint $t)=>$t->string($c,60)->nullable());
   }
   if (!Schema::hasColumn('developer_api_request_logs','consent_obtained_at')) Schema::table('developer_api_request_logs',fn(Blueprint $t)=>$t->timestamp('consent_obtained_at')->nullable());
   if (!Schema::hasColumn('developer_api_request_logs','identifier_hash')) Schema::table('developer_api_request_logs',fn(Blueprint $t)=>$t->string('identifier_hash',64)->nullable()->index());
  }

  if (!Schema::hasTable('developer_api_daily_spend')) {
   Schema::create('developer_api_daily_spend',function(Blueprint $t){
    $t->id(); $t->unsignedBigInteger('api_token_id')->index(); $t->unsignedBigInteger('user_id')->index();
    $t->date('spend_date'); $t->bigInteger('amount_kobo')->default(0);
    $t->unsignedInteger('cap_breach_count')->default(0); $t->timestamps();
    $t->unique(['api_token_id','spend_date']);
   });
  }
  if (!Schema::hasTable('developer_api_abuse_events')) {
   Schema::create('developer_api_abuse_events',function(Blueprint $t){
    $t->id(); $t->unsignedBigInteger('user_id')->nullable()->index();
    $t->unsignedBigInteger('api_token_id')->nullable()->index();
    $t->string('identifier_hash',64)->nullable()->index();
    $t->string('event_type',60)->index(); $t->json('details')->nullable();
    $t->timestamp('created_at')->nullable()->index();
   });
  }
 }
 public function down(): void {
  Schema::dropIfExists('developer_api_abuse_events');
  Schema::dropIfExists('developer_api_daily_spend');
  // Decrypt back to plaintext JSON before narrowing the column.
  if (Schema::hasTable('verification_results')) {
   DB::table('verification_results')->where('response_data','like','enc:v1:%')
    ->orderBy('id')->chunkById(200,function($rows){
     foreach ($rows as $r) {
      try { $plain=Crypt::decryptString(substr((string)$r->response_data,7)); }
      catch (\Throwable) { continue; }
      DB::table('verification_results')->where('id',$r->id)->update(['response_data'=>$plain]);
     }
    });
   foreach (['consent_method','consent_reason','consent_obtained_at','data_erased_at','amount_charged_kobo'] as $c) {
    if (Schema::hasColumn('verification_results',$c)) Schema::table('verification_results',fn(Blueprint $t)=>$t->dropColumn($c));
   }
   try { Schema::table('verification_results',fn(Blueprint $t)=>$t->json('response_data')->nullable()->change()); } catch (\Throwable) {}
  }
  if (Schema::hasTable('developer_api_request_logs')) {
   foreach (['consent_method','consent_reason','consent_obtained_at','identifier_hash'] as $c) {
    if (Schema::hasColumn('developer_api_request_logs',$c)) Schema::table('developer_api_request_logs',fn(Blueprint $t)=>$t->dropColumn($c));
   }
  }
  foreach (['daily_spend_cap_kobo','suspended_at','suspension_reason'] as $c) {
   if (Schema::hasColumn('api_tokens',$c)) Schema::table('api_tokens',fn(Blueprint $t)=>$t->dropColumn($c));
  }
  foreach (['dpa_accepted_at','terms_accepted_at','dpa_version','terms_version'] as $c) {
   if (Schema::hasColumn('users',$c)) Schema::table('users',fn(Blueprint $t)=>$t->dropColumn($c));
  }
 }
};
