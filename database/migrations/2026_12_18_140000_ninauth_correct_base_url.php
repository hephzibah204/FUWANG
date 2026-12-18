<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
 public function up(): void {
  $base='https://ninauth.nimc.gov.ng';
  if (Schema::hasTable('system_settings')) {
   DB::table('system_settings')->updateOrInsert(['key'=>'ninauth_base_url'],['value'=>$base,'type'=>'string','group'=>'api_keys','updated_at'=>now(),'created_at'=>now()]);
  }
  if (Schema::hasTable('custom_apis')) {
   DB::table('custom_apis')->where('provider_identifier','ninauth')->update(['endpoint'=>$base,'updated_at'=>now()]);
  }
 }
 public function down(): void {}
};
