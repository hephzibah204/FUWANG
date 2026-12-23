<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
 public function up(): void {
  if (!Schema::hasColumn('verification_results','public_id')) Schema::table('verification_results',fn(Blueprint $t)=>$t->string('public_id',40)->nullable()->unique());
  foreach (['ip_allowlist','last_used_ip','rotated_from_id','grace_expires_at'] as $c) if(!Schema::hasColumn('api_tokens',$c)) Schema::table('api_tokens',function(Blueprint $t)use($c){ match($c){'ip_allowlist'=>$t->json($c)->nullable(),'last_used_ip'=>$t->string($c,45)->nullable(),'rotated_from_id'=>$t->unsignedBigInteger($c)->nullable(),default=>$t->timestamp($c)->nullable()};});
  foreach (['latency_ms','correlation_id','amount_charged_kobo'] as $c) if(!Schema::hasColumn('developer_api_request_logs',$c)) Schema::table('developer_api_request_logs',function(Blueprint $t)use($c){ match($c){'latency_ms'=>$t->unsignedInteger($c)->nullable(),'correlation_id'=>$t->string($c,64)->nullable()->index(),default=>$t->bigInteger($c)->nullable()};});
  // Backfill opaque IDs; dedupe references before unique index.
  DB::table('verification_results')->whereNull('public_id')->orderBy('id')->chunkById(500,function($rows){foreach($rows as $r)DB::table('verification_results')->where('id',$r->id)->update(['public_id'=>'vrf_'.bin2hex(random_bytes(16))]);});
  $seen=[]; DB::table('verification_results')->whereNotNull('reference_id')->orderBy('id')->chunkById(500,function($rows)use(&$seen){foreach($rows as $r){if(isset($seen[$r->reference_id]))DB::table('verification_results')->where('id',$r->id)->update(['reference_id'=>$r->reference_id.'-'.strtoupper(bin2hex(random_bytes(4)))]);else $seen[$r->reference_id]=1;}});
  try{Schema::table('verification_results',fn(Blueprint $t)=>$t->unique('reference_id'));}catch(\Throwable){}
 }
 public function down(): void {}
};
