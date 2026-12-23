<?php
namespace App\Http\Middleware;
use Closure;use Illuminate\Http\Request;use Symfony\Component\HttpFoundation\Response;
class ApiErrorEnvelope {
 public function handle(Request $request,Closure $next): Response {
  if(!$request->attributes->get('correlation_id'))$request->attributes->set('correlation_id',(string)\Illuminate\Support\Str::uuid()); $response=$next($request);
  $requestId=$request->attributes->get('correlation_id')?:(string)\Illuminate\Support\Str::uuid();
  $response->headers->set('X-Correlation-ID',$requestId); $request->attributes->set('correlation_id',$requestId); $response->headers->set('X-API-Version','v1'); if(str_contains($request->path(),'verifications'))$response->headers->set('Cache-Control','no-store');
  $response->headers->set('X-Content-Type-Options','nosniff');
  $response->headers->set('X-Frame-Options','DENY');
  $response->headers->set('Referrer-Policy','strict-origin-when-cross-origin');
  if($request->isSecure())$response->headers->set('Strict-Transport-Security','max-age=31536000; includeSubDomains');
  if($response->getStatusCode()===401&&!$response->headers->has('WWW-Authenticate'))$response->headers->set('WWW-Authenticate','Bearer');
  $body=json_decode((string)$response->getContent(),true);
  if(!is_array($body))return $response;
  // Async acceptance is 202, not 200.
  $statusVal=strtolower((string)($body['data']['status']??$body['status_value']??''));
  if($response->getStatusCode()===200&&$request->isMethod('POST')&&in_array($statusVal,['waiting_for_review','pending','processing'],true))$response->setStatusCode(202);
  if($response->getStatusCode()>=400){
   $code=is_array($body['error']??null)?($body['error']['code']??$body['error']['type']??null):($body['error']??null);
   $code=is_string($code)&&$code!==''?$code:match($response->getStatusCode()){400=>'bad_request',401=>'unauthorized',402=>'payment_required',403=>'forbidden',404=>'not_found',409=>'conflict',422=>'validation_error',429=>'rate_limited',502=>'provider_error',503=>'service_unavailable',default=>'server_error'};
   $message=$body['message']??(is_array($body['error']??null)?($body['error']['message']??'Request failed.'):'Request failed.');
   $extra=array_diff_key($body,['status'=>1,'message'=>1,'error'=>1]);
   $out=array_merge(['status'=>false,'error'=>['code'=>$code,'message'=>$message,'request_id'=>$requestId],'message'=>$message],$extra);
   if(!empty($body['errors']))$out['error']['details']=$body['errors'];
   $response->setContent(json_encode($out));
   $response->headers->set('Content-Type','application/json');
  }
  return $response;
 }
}
