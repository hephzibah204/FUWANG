<?php
namespace App\Http\Controllers\Agent;
use App\Http\Controllers\Controller;
use App\Models\EnrollmentAgent;
use App\Services\AccountKycIdentityService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
class AgentNinVerificationController extends Controller
{
    public function store(Request $request, AccountKycIdentityService $kyc)
    {
        $user = Auth::user();
        $agent = $user?->enrollmentAgent;
        if (!$agent) return redirect()->route('agent.register')->with('error','Complete your agent registration first.');
        if ($agent->nin_verified) return back()->with('success','Your NIN identity is already verified.');
        $data = $request->validate(['nin'=>['nullable','string','max:20']]);
        $nin = preg_replace('/\D+/','', (string)($data['nin'] ?? '')) ?: preg_replace('/\D+/','',(string)$agent->nin);
        if (strlen($nin)!==11) return back()->withInput()->withErrors(['nin'=>'Enter your 11-digit NIN. You do not need to upload a NIN slip.']);
        if (!empty($agent->nin) && preg_replace('/\D+/','',(string)$agent->nin)!==$nin) {
            return back()->withErrors(['nin'=>'This is different from the NIN on your agent profile. Check the number, or contact support if your profile NIN is wrong.']);
        }
        if (EnrollmentAgent::where('nin',$nin)->where('id','!=',$agent->id)->exists()) {
            return back()->withErrors(['nin'=>'This NIN is already registered to another agent. Contact support if this is an error.']);
        }
        try {
            $res = $kyc->verifyNinForTier($user,$nin);
            $ok = ($res['status'] ?? null) === true || strtolower((string)($res['status'] ?? ''))==='success';
            if ($ok) {
                $agent->update(['nin'=>$nin,'nin_verified'=>true,'nin_server_status'=>'verified','nin_verification_meta'=>$res]);
                return back()->with('success','Your NIN identity is verified. Your compliance health has been updated.');
            }
            throw new \RuntimeException('Verification did not return a confirmed result.');
        } catch (\Throwable $e) {
            Log::warning('Agent NIN self-verification pending',['agent_id'=>$agent->id,'error'=>$e->getMessage()]);
            $meta = is_array($agent->nin_verification_meta)?$agent->nin_verification_meta:[];
            $agent->update(['nin'=>$nin,'nin_verified'=>false,'nin_server_status'=>'pending_fallback','nin_verification_meta'=>array_merge($meta,['status'=>'pending_fallback','reason'=>'Verification service unavailable','timestamp'=>now()->toIso8601String()])]);
            return back()->with('info','Your NIN is saved. Verification could not finish just now, so it stays Pending and we will retry automatically. You do not need to upload anything or enter it again.');
        }
    }
}
