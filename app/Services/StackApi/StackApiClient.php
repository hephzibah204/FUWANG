<?php
namespace App\Services\StackApi;
use App\Models\SystemSetting;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
/** StackAPI for services Speedmap does not cover: TIN, plate number,
 * physical address. Keys from admin settings, disabled until entered.
 * Provider name never shown to customers. */
class StackApiClient
{
    public const PRICES = ['tin'=>['cost'=>100,'price'=>250],'plate'=>['cost'=>40,'price'=>200],'address'=>['cost'=>15000,'price'=>20000]];
    public static function isConfigured(): bool
    { return trim((string)SystemSetting::get('stackapi_secret_key')) !== '' && trim((string)SystemSetting::get('stackapi_public_key')) !== ''; }
    public static function price(string $slug): float
    {
        $set = SystemSetting::get('stackapi_price_'.$slug);
        return is_numeric($set) && (float)$set > 0 ? (float)$set : (float)self::PRICES[$slug]['price'];
    }
    private function call(string $path, array $payload): array
    {
        try {
            $res = Http::acceptJson()->timeout(45)->withHeaders([
                'X-API-Key'=>trim((string)SystemSetting::get('stackapi_secret_key')),
                'X-Public-Key'=>trim((string)SystemSetting::get('stackapi_public_key')),
            ])->post('https://api.stackapi.app'.$path,$payload);
        } catch (\Throwable $e) {
            Log::warning('StackAPI request failed',['error'=>$e->getMessage()]);
            return ['ok'=>false,'message'=>'Verification service is temporarily unavailable.','data'=>[]];
        }
        $json=$res->json(); if(!is_array($json)) return ['ok'=>false,'message'=>'Invalid response from verification service.','data'=>[]];
        $data=is_array($json['data'] ?? null)?$json['data']:[];
        $status=strtolower((string)($json['status'] ?? $data['status'] ?? ''));
        if ($res->successful() && in_array($status,['verified','sandbox','in_progress','pending'],true) && ($data!==[] || $status==='in_progress')) {
            return ['ok'=>true,'pending'=>in_array($status,['in_progress','pending'],true),'message'=>'Verification successful','data'=>$data,'reference_id'=>$json['id'] ?? $data['id'] ?? null];
        }
        return ['ok'=>false,'message'=>(string)($json['message'] ?? 'Verification could not be completed.'),'data'=>[]];
    }
    public function verifyTin(string $number, string $channel='tin'): array
    { return $this->call('/v1/identity/verify-tin',['number'=>trim($number),'channel'=>$channel]); }
    public function verifyPlate(string $plate): array
    { return $this->call('/v1/identity/verify-vehicle',['plate_number'=>strtoupper(trim($plate))]); }
    public function submitAddress(array $in, string $reference): array
    {
        return $this->call('/v1/identity/address-verifications',[
            'reference'=>$reference,
            'address'=>['street'=>$in['street'],'city'=>$in['city'] ?? $in['lga'],'lga'=>$in['lga'],'state'=>$in['state'],'landmark'=>$in['landmark'] ?? null],
            'applicant'=>['first_name'=>$in['firstname'],'last_name'=>$in['lastname'],'phone'=>$in['phone'],'dob'=>$in['dob'],'id_type'=>strtolower($in['idType'] ?? 'nin'),'id_number'=>$in['idNumber']],
        ]);
    }
}
