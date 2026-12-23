<?php
namespace App\Support;
use App\Models\AccountBalance;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
/** Balance lookup that cannot 500 an API request: relation, then email-keyed row, then legacy table. */
class WalletBalance {
 public static function forUser(User $user): float {
  try {
   $row = AccountBalance::query()->where('user_id', $user->id)->first()
       ?? AccountBalance::query()->where('email', $user->email)->first();
   if ($row) return (float) $row->user_balance;
  } catch (\Throwable) {}
  try {
   if (Schema::hasTable('account_balance')) {
    $legacy = DB::table('account_balance')->where('email', $user->email)->first();
    if ($legacy) return (float) $legacy->user_balance;
   }
  } catch (\Throwable) {}
  return 0.0;
 }
}
