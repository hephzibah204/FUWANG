<?php
namespace App\Jobs;
use App\Models\DeveloperWebhookDelivery;
use App\Services\DeveloperApi\DeveloperWebhookService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
class DeliverDeveloperWebhook implements ShouldQueue {
 use Dispatchable,InteractsWithQueue,Queueable,SerializesModels;
 public int $tries=5;
 public function __construct(public int $deliveryId){}
 public function backoff(): array {return [60,300,900,3600];}
 public function handle(): void {
  $d=DeveloperWebhookDelivery::with('endpoint')->find($this->deliveryId);
  if(!$d||!$d->endpoint||!$d->endpoint->is_active||$d->status==='delivered') return;
  $body=json_encode($d->payload)?:'{}'; $ts=now()->timestamp;
  try{$secret=Crypt::decryptString($d->endpoint->secret_encrypted);}catch(\Throwable){$d->update(['status'=>'failed']);return;}
  $d->increment('attempts');
  try{
   $r=Http::timeout(10)->withHeaders(['Content-Type'=>'application/json','X-Fuwa-Event'=>$d->event_type,'X-Fuwa-Event-Id'=>$d->event_id,'X-Fuwa-Signature'=>DeveloperWebhookService::signature($secret,$body,$ts)])->withBody($body,'application/json')->post($d->endpoint->url);
   $d->update(['response_code'=>$r->status(),'status'=>$r->successful()?'delivered':'pending','delivered_at'=>$r->successful()?now():null,'next_retry_at'=>$r->successful()?null:now()->addMinutes(5)]);
   if($r->successful()){$d->endpoint->update(['last_delivered_at'=>now()]);return;}
   throw new \RuntimeException('Webhook endpoint returned '.$r->status());
  }catch(\Throwable $e){
   if($this->attempts()>=$this->tries){$d->update(['status'=>'failed','next_retry_at'=>null]);return;}
   throw $e;
  }
 }
}
