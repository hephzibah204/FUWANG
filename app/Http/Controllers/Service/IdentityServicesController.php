<?php
namespace App\Http\Controllers\Service;
use App\Http\Controllers\Controller;
use App\Models\VerificationResult;
use App\Services\PaidActionService;
use App\Services\Speedmap\SpeedmapCatalog;
use App\Services\Speedmap\SpeedmapClient;
use Illuminate\Http\Request;
class IdentityServicesController extends Controller
{
    public function hub(Request $request)
    {
        $services = collect(SpeedmapCatalog::all())->map(fn($s,$slug)=>$s+['slug'=>$slug,'price'=>SpeedmapCatalog::price($slug,$request->user())]);
        return view('services.identity.catalogue', ['services'=>$services,'service'=>null,'result'=>null]);
    }
    public function show(Request $request, string $slug)
    {
        $svc = SpeedmapCatalog::get($slug); abort_if(!$svc,404);
        return view('services.identity.catalogue', ['services'=>collect(),'service'=>$svc+['slug'=>$slug,'price'=>SpeedmapCatalog::price($slug,$request->user())],'result'=>session('identity_result')]);
    }
    public function submit(Request $request, string $slug, PaidActionService $paid)
    {
        $svc = SpeedmapCatalog::get($slug); abort_if(!$svc,404);
        $rules=[]; foreach($svc['fields'] as $f){ $rules[$f['name']] = ($f['required']?'required':'nullable') . ($f['type']==='file'?'|file|image|max:8192':'|string|max:255'); }
        if ($slug==='fraud-signals') $rules=['phone'=>'nullable|string|max:20','bvn'=>'nullable|string|max:20'];
        $data = $request->validate($rules);
        if ($slug==='fraud-signals' && empty($data['phone']) && empty($data['bvn'])) return back()->withErrors(['phone'=>'Enter a phone number or BVN.'])->withInput();
        foreach(['image','front_image','selfie_image'] as $k){ if($request->hasFile($k)) $data[$k]=base64_encode(file_get_contents($request->file($k)->getRealPath())); }
        if (!SpeedmapClient::isConfigured()) return back()->with('error','This service is temporarily unavailable. Please try again shortly.')->withInput();
        $price = SpeedmapCatalog::price($slug,$request->user());
        $identifier = $data['nin'] ?? $data['bvn'] ?? $data['phone'] ?? $data['share_code'] ?? $data['rc_number'] ?? $data['passport_number'] ?? $data['license_number'] ?? $data['vin'] ?? $data['account_number'] ?? $data['name'] ?? $slug;
        $out = $paid->run($request->user(), $price, 'identity_'.$slug, 'IDV', function() use ($slug,$data,$request,$svc,$identifier){
            $res = (new SpeedmapClient())->verifyService($slug,$data);
            if (!$res['ok']) return $res;
            $record = VerificationResult::create([
                'user_id'=>$request->user()->id,
                'service_type'=>!empty($svc['premium'])?'nin_verification':'identity_'.str_replace('-','_',$slug),
                'identifier'=>(string)$identifier,'provider_name'=>'speedmap','status'=>'successful',
                'reference_id'=>$res['reference_id'] ?? ('IDV-'.strtoupper(bin2hex(random_bytes(4)))),
                'response_data'=>array_merge($res['data'],['summary'=>$res['summary'] ?? [],'_service'=>$slug]),
            ]);
            return ['ok'=>true,'record_id'=>$record->id,'data'=>$res['data'],'summary'=>$res['summary'] ?? [],'otp_id'=>$res['otp_id'] ?? null,'premium'=>!empty($svc['premium'])];
        }, $request->input('idempotency_key') ?: null, ['service'=>$slug,'identifier'=>hash('sha256',(string)$identifier)]);
        if (!$out['ok']) return back()->with('error',$out['message'] ?? 'Verification failed.')->withInput();
        $result = $out['result'] ?? [];
        if ($slug==='otp' && !empty($result['otp_id'])) session(['otp_id'=>$result['otp_id'],'otp_record'=>$result['record_id'] ?? null]);
        return redirect()->route('services.identity.show',$slug)->with('success','Verification successful.')->with('identity_result',$result);
    }
    public function otpVerify(Request $request)
    {
        $data=$request->validate(['code'=>'required|string|max:10']);
        $id=session('otp_id'); if(!$id) return back()->with('error','No code is waiting. Send a new code first.');
        if (!SpeedmapClient::isConfigured()) return back()->with('error','This service is temporarily unavailable.');
        $res=(new SpeedmapClient())->verifyOtp($id,$data['code']);
        if(!$res['ok']) return back()->with('error',$res['message'] ?? 'That code did not verify. Check it and try again.');
        session()->forget('otp_id');
        return redirect()->route('services.identity.show','otp')->with('success','Phone ownership verified.')
            ->with('identity_result',['data'=>$res['data'],'summary'=>$res['summary'] ?? [],'record_id'=>session('otp_record')]);
    }
}
