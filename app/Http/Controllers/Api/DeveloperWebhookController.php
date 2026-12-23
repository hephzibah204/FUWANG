<?php
namespace App\Http\Controllers\Api;
use App\Http\Controllers\Controller;
use App\Models\DeveloperWebhookEndpoint;
use App\Services\DeveloperApi\DeveloperWebhookService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;
class DeveloperWebhookController extends Controller {
 public function index(Request $r){return response()->json(['status'=>true,'data'=>DeveloperWebhookEndpoint::where('user_id',$r->user()->id)->latest()->get(['id','url','events','is_active','last_delivered_at','created_at'])]);}
 public function store(Request $r){
  $v=$r->validate(['url'=>['required','url','max:2048'],'events'=>['nullable','array'],'events.*'=>['string','in:'.implode(',',DeveloperWebhookService::EVENTS).',*']]);
  if(!str_starts_with(strtolower($v['url']),'https://')&&!app()->environment(['local','testing'])) return response()->json(['status'=>false,'message'=>'Webhook URL must use HTTPS.'],422);
  $secret='whsec_'.Str::random(40);
  $ep=DeveloperWebhookEndpoint::create(['user_id'=>$r->user()->id,'url'=>$v['url'],'secret_encrypted'=>Crypt::encryptString($secret),'events'=>$v['events']??DeveloperWebhookService::EVENTS,'is_active'=>true]);
  return response()->json(['status'=>true,'data'=>['id'=>$ep->id,'url'=>$ep->url,'events'=>$ep->events,'secret'=>$secret,'signing'=>'X-Fuwa-Signature: t=<unix>,v1=HMAC_SHA256(secret, t + "." + raw_body)']],201);
 }
 public function destroy(Request $r,int $id){$ep=DeveloperWebhookEndpoint::where('user_id',$r->user()->id)->findOrFail($id);$ep->delete();return response()->json(['status'=>true,'message'=>'Webhook endpoint deleted.']);}
 public function test(Request $r,DeveloperWebhookService $svc){$n=$svc->dispatch($r->user()->id,'webhook.test',['message'=>'Test event']);return response()->json(['status'=>true,'message'=>'Test event queued.','deliveries'=>$n],202);}
}
