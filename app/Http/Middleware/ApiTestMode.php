<?php
namespace App\Http\Middleware;
use Closure;use Illuminate\Http\Request;use Symfony\Component\HttpFoundation\Response;
class ApiTestMode {
 public function handle(Request $request,Closure $next): Response {
  $token=$request->attributes->get('api_token');
  if(!$token||($token->environment??'live')!=='test')return $next($request);
  $path=trim($request->path(),'/');
  // Webhook management and token housekeeping work normally; no money moves there.
  if(str_contains($path,'/webhooks')||$request->isMethod('DELETE'))return $next($request);
  $identifier=(string)($request->input('nin')?:$request->input('bvn')?:$request->input('number')?:$request->input('phone')?:$request->input('tracking_id')?:$request->input('share_code')?:'');
  $digits=preg_replace('/\D/','',$identifier);
  if($digits==='51515151515')return response()->json(['status'=>false,'message'=>'Verification failed. Please try again shortly.','error'=>'provider_error'],502);
  if($digits!==''&&preg_match('/^0+$/',$digits))return response()->json(['status'=>false,'message'=>'No record found.','error'=>'not_found'],404);
  $service=basename($path);
  $pending=$digits!==''&&preg_match('/^9+$/',$digits);
  $data=['first_name'=>'Test','last_name'=>'Identity','surname'=>'Identity','given_names'=>'Test','date_of_birth'=>'1990-01-01','gender'=>'F','phone'=>'08030000000','status'=>$pending?'waiting_for_review':'successful','test_mode'=>true];
  if($request->isMethod('GET')&&str_contains($path,'/me'))return response()->json(['status'=>true,'data'=>['id'=>$request->user()->id,'email'=>$request->user()->email,'fullname'=>'Test Developer','wallet_balance'=>0,'test_mode'=>true]]);
  return response()->json(['status'=>true,'message'=>'Test mode result. No wallet debit was made.','result_id'=>0,'reference_id'=>'TEST-'.strtoupper(substr(hash('sha256',$service.$identifier),0,8)),'data'=>$data,'test_mode'=>true],$pending?202:200);
 }
}
