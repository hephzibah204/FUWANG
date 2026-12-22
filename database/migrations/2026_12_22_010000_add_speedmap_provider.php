<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
 public function up(): void {
  if (!Schema::hasTable('custom_apis')) return;
  $exists = DB::table('custom_apis')->where('provider_identifier','speedmap')->exists();
  if (!$exists) {
   DB::table('custom_apis')->insert([
    'name'=>'Speedmap','provider_identifier'=>'speedmap','service_type'=>'nin_verification',
    'supported_modes'=>json_encode(['nin','phone','share_code','selfie','bvn']),
    'endpoint'=>'https://api.speedmap.io','config'=>json_encode(['base_url'=>'https://api.speedmap.io']),
    'status'=>0,'priority'=>0,'created_at'=>now(),'updated_at'=>now(),
   ]);
  }
 }
 public function down(): void {
  if (Schema::hasTable('custom_apis')) DB::table('custom_apis')->where('provider_identifier','speedmap')->delete();
 }
};
