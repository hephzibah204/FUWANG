<?php
namespace App\Http\Controllers\Api;
use App\Http\Controllers\Controller;
use App\Models\DeveloperApiRequestLog;
use App\Models\Transaction;
use App\Models\VerificationResult;
use App\Support\Money;
use App\Support\NetworkBandResolver;
use Illuminate\Http\Request;
/** Cursor-paginated reconciliation: verifications, charges, request log. */
class ReconciliationController extends Controller
{
    private function page(Request $r): array { return [max(1,min(100,(int)$r->input('limit',20))), $r->input('starting_after')]; }
    private function cursorId($cursor, $model, callable $scope): ?int {
        if (!$cursor) return null;
        if (is_numeric($cursor)) return (int)$cursor;
        $q=$model::query(); $scope($q);
        return $q->where(fn($w)=>$w->where('public_id',$cursor)->orWhere('reference_id',$cursor))->value('id');
    }
    public function verifications(Request $request) {
        [$limit,$cursor]=$this->page($request); $uid=$request->user()->id;
        $after=$this->cursorId($cursor,VerificationResult::class,fn($q)=>$q->where('user_id',$uid));
        $rows=VerificationResult::where('user_id',$uid)->when($after,fn($q)=>$q->where('id','<',$after))
            ->orderByDesc('id')->limit($limit+1)->get();
        $has=$rows->count()>$limit; $rows=$rows->take($limit);
        return response()->json(['status'=>true,'data'=>$rows->map(fn($r)=>[
            'id'=>$r->public_id,'reference_id'=>$r->reference_id,'service_type'=>$r->service_type,
            'status'=>VerificationResult::canonicalStatus($r->status)??$r->status,
            'provider_name'=>NetworkBandResolver::resolve($r->getRawOriginal('provider_name')),
            'created_at'=>$r->created_at,'updated_at'=>$r->updated_at])->values(),
            'has_more'=>$has,'next_cursor'=>$has?$rows->last()?->public_id:null])->header('Cache-Control','no-store');
    }
    public function charges(Request $request) {
        [$limit,$cursor]=$this->page($request); $email=$request->user()->email;
        $after=is_numeric($cursor)?(int)$cursor:Transaction::where('user_email',$email)->where('transaction_id',$cursor)->value('id');
        $rows=Transaction::where('user_email',$email)->when($after,fn($q)=>$q->where('id','<',$after))
            ->orderByDesc('id')->limit($limit+1)->get();
        $has=$rows->count()>$limit; $rows=$rows->take($limit);
        return response()->json(['status'=>true,'data'=>$rows->map(fn($t)=>[
            'id'=>$t->transaction_id,'order_type'=>$t->order_type,'status'=>$t->status,'currency'=>'NGN',
            'amount_charged_kobo'=>Money::toKobo((float)$t->balance_before-(float)$t->balance_after),
            'balance_after_kobo'=>Money::toKobo((float)$t->balance_after),'created_at'=>$t->created_at])->values(),
            'has_more'=>$has,'next_cursor'=>$has?$rows->last()?->transaction_id:null])->header('Cache-Control','no-store');
    }
    public function requestLogs(Request $request) {
        [$limit,$cursor]=$this->page($request);
        $rows=DeveloperApiRequestLog::where('user_id',$request->user()->id)
            ->when(is_numeric($cursor),fn($q)=>$q->where('id','<',(int)$cursor))
            ->orderByDesc('id')->limit($limit+1)->get();
        $has=$rows->count()>$limit; $rows=$rows->take($limit);
        return response()->json(['status'=>true,'data'=>$rows->map(fn($l)=>[
            'id'=>$l->id,'method'=>$l->method,'path'=>$l->path,'status_code'=>$l->status_code,
            'latency_ms'=>$l->latency_ms,'correlation_id'=>$l->correlation_id,
            'amount_charged_kobo'=>$l->amount_charged_kobo,'requested_at'=>$l->requested_at])->values(),
            'has_more'=>$has,'next_cursor'=>$has?$rows->last()?->id:null])->header('Cache-Control','no-store');
    }
}
