<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
 public function up(): void {
  if (!Schema::hasTable('custom_apis')) return;
  foreach (['drivers_license','passport_verification','cac_verification','voters_card_verification','bvn_verification'] as $type) {
   if (DB::table('custom_apis')->where('provider_identifier','speedmap')->where('service_type',$type)->exists()) continue;
   DB::table('custom_apis')->insert(['name'=>'Speedmap','provider_identifier'=>'speedmap','service_type'=>$type,
    'endpoint'=>'https://api.speedmap.io','config'=>json_encode(['base_url'=>'https://api.speedmap.io']),
    'status'=>0,'priority'=>0,'created_at'=>now(),'updated_at'=>now()]);
  }
  foreach (['tin_verification','plate_number_verification','address_verification'] as $type) {
   if (DB::table('custom_apis')->where('provider_identifier','stackapi')->where('service_type',$type)->exists()) continue;
   DB::table('custom_apis')->insert(['name'=>'StackAPI','provider_identifier'=>'stackapi','service_type'=>$type,
    'endpoint'=>'https://api.stackapi.app','config'=>json_encode(['base_url'=>'https://api.stackapi.app']),
    'status'=>0,'priority'=>0,'created_at'=>now(),'updated_at'=>now()]);
  }
 }
 public function down(): void {
  if (Schema::hasTable('custom_apis')) DB::table('custom_apis')->where('provider_identifier','speedmap')
   ->whereIn('service_type',['drivers_license','passport_verification','cac_verification','voters_card_verification','bvn_verification'])->delete();
  if (Schema::hasTable('custom_apis')) DB::table('custom_apis')->where('provider_identifier','stackapi')->delete();
 }
};
