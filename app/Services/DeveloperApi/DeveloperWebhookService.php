<?php
namespace App\Services\DeveloperApi;
use App\Jobs\DeliverDeveloperWebhook;
use App\Models\DeveloperWebhookDelivery;
use App\Models\DeveloperWebhookEndpoint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
class DeveloperWebhookService {
 public const EVENTS=['clearance.completed','clearance.failed','validation.completed','validation.failed','wallet.refunded','wallet.low_balance','webhook.test'];
 public function dispatch(?int $userId,string $event,array $data): int {
  if(!$userId||!Schema::hasTable('developer_webhook_endpoints')) return 0;
  $count=0;
  foreach(DeveloperWebhookEndpoint::where('user_id',$userId)->where('is_active',true)->get() as $ep){
   $events=is_array($ep->events)?$ep->events:[];
   if($events && !in_array($event,$events,true) && !in_array('*',$events,true)) continue;
   $eventId='evt_'.Str::random(32);
   $payload=['id'=>$eventId,'type'=>$event,'created'=>now()->timestamp,'data'=>$data];
   $d=DeveloperWebhookDelivery::create(['endpoint_id'=>$ep->id,'user_id'=>$userId,'event_id'=>$eventId,'event_type'=>$event,'payload'=>$payload,'status'=>'pending']);
   DeliverDeveloperWebhook::dispatch($d->id);
   $count++;
  }
  return $count;
 }
 public static function signature(string $secret,string $body,int $ts): string {
  return 't='.$ts.',v1='.hash_hmac('sha256',$ts.'.'.$body,$secret);
 }
}
