<?php
namespace App\Services\Speedmap;
use App\Models\CustomApi;
use App\Models\SystemSetting;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
/** Speedmap identity verification. Bearer sk_test_/sk_live_ key from
 * admin settings (speedmap_api_key), never hard-coded. Default for
 * nin/share_code/selfie on Advanced tier (full record for premium card), phone/bvn own endpoints, once key entered + row enabled;
 * unconfigured = never a candidate. Success requires verified status
 * AND full-record data evidence (assertion-only is not a result). */
class SpeedmapClient
{
    public const PROVIDER_IDENTIFIER = 'speedmap';
    public const SUPPORTED_MODES = ['nin', 'phone', 'share_code', 'selfie', 'bvn'];
    public const DEFAULT_BASE_URL = 'https://api.speedmap.io';
    public const DEFAULT_REASON = 'financialProducts';
    // Bounded well under shared-hosting PHP limits: a slow provider
    // must fail over, never get the origin killed mid-request (502).
    public const CONNECT_TIMEOUT = 5;
    public const TIMEOUT = 15;
    private readonly array $config;
    public static function isSpeedmapProvider(CustomApi $p): bool
    { return strtolower(trim((string)($p->provider_identifier ?? ''))) === self::PROVIDER_IDENTIFIER; }
    public static function resolveConfig(?CustomApi $p = null): array
    {
        $cfg = $p && is_array($p->config) ? $p->config : [];
        return [
            'base_url' => rtrim(trim((string)(SystemSetting::get('speedmap_base_url') ?: env('SPEEDMAP_BASE_URL') ?: ($cfg['base_url'] ?? '') ?: self::DEFAULT_BASE_URL)), '/'),
            'api_key' => trim((string)(SystemSetting::get('speedmap_api_key') ?: env('SPEEDMAP_API_KEY') ?: ($cfg['api_key'] ?? $p?->api_key ?? ''))),
            'reason' => trim((string)(SystemSetting::get('speedmap_reason') ?: env('SPEEDMAP_REASON') ?: ($cfg['reason'] ?? '') ?: self::DEFAULT_REASON)),
        ];
    }
    public static function isConfigured(?CustomApi $p = null): bool
    {
        if ($p !== null && !self::isSpeedmapProvider($p)) return false;
        $c = self::resolveConfig($p);
        return $c['base_url'] !== '' && $c['api_key'] !== '';
    }
    public static function environmentLabel(?CustomApi $p = null): string
    {
        if (!self::isConfigured($p)) return 'Not configured';
        return str_starts_with(self::resolveConfig($p)['api_key'], 'sk_live_') ? 'Live' : 'Demo';
    }
    public function __construct(private readonly ?CustomApi $provider = null)
    {
        $this->config = self::resolveConfig($provider);
        if (!self::isConfigured($provider)) throw new \RuntimeException('Verification provider is not configured.');
    }
    /**
     * Developer attestation pass-through: when a developer API call
     * carries the subject-consent attestation, the payload carries
     * THAT (method/timestamp/statutory reason), never a hardcoded
     * obtained:true. Retail web calls pass no attestation: the user
     * submitted their own details under the web consent notice, so
     * the platform attests as before.
     */
    private function consentFields(?array $attestation): array
    {
        if (!$attestation) return ['reason'=>$this->config['reason'],'consent'=>['obtained'=>true]];
        return [
            'reason' => $attestation['reason'],
            'consent' => ['obtained'=>true,'method'=>$attestation['method'],'timestamp'=>$attestation['timestamp']],
        ];
    }
    public function verifyNin(string $nin, ?array $attestation = null): array
    { return $this->call('/v1/verify/nin/advanced', array_merge(['method'=>'nin','nin'=>preg_replace('/\D/','',$nin)], $this->consentFields($attestation)), preg_replace('/\D/','',$nin)); }
    public function verifyShareCode(string $code, ?array $attestation = null): array
    { return $this->call('/v1/verify/nin/advanced', array_merge(['method'=>'share_code','share_code'=>strtoupper(trim($code))], $attestation ? $this->consentFields($attestation) : ['reason'=>$this->config['reason']])); }
    public function verifySelfie(string $nin, string $selfieBase64, ?array $attestation = null): array
    { return $this->call('/v1/verify/nin/advanced', array_merge(['method'=>'in_person','nin'=>preg_replace('/\D/','',$nin),'selfie_image'=>$this->normalizeBase64($selfieBase64)], $attestation ? $this->consentFields($attestation) : ['reason'=>$this->config['reason']]), preg_replace('/\D/','',$nin)); }
    public function verifyPhone(string $phone, ?array $attestation = null): array
    { return $this->call('/v1/verify/phone', array_merge(['phone'=>trim($phone)], $this->consentFields($attestation))); }
    public function verifyBvn(string $bvn, ?array $attestation = null): array
    { return $this->call('/v1/verify/bvn', array_merge(['method'=>'core','bvn'=>preg_replace('/\D/','',$bvn)], $this->consentFields($attestation)), null, preg_replace('/\D/','',$bvn)); }
    /** Generic catalogue service call. Returns ok/message/data/raw. */
    public function verifyService(string $slug, array $in, ?array $attestation = null): array
    {
        $fields = $this->consentFields($attestation);
        $r = $fields['reason']; $c = $fields['consent'];
        $digits = fn($k) => preg_replace('/\D/','',(string)($in[$k] ?? ''));
        [$path,$payload] = match($slug) {
            'nin-basic' => ['/v1/verify/nin',['method'=>'nin','nin'=>$digits('nin'),'reason'=>$r,'consent'=>$c]],
            'nin-advanced' => ['/v1/verify/nin/advanced',['method'=>'nin','nin'=>$digits('nin'),'reason'=>$r,'consent'=>$c]],
            'share-code' => ['/v1/verify/nin/advanced',['method'=>'share_code','share_code'=>strtoupper(trim((string)$in['share_code'])),'reason'=>$r]],
            'bvn' => ['/v1/verify/bvn',['method'=>'core','bvn'=>$digits('bvn'),'reason'=>$r,'consent'=>$c]],
            'bvn-advanced' => ['/v1/verify/bvn/advanced',['method'=>'core','bvn'=>$digits('bvn'),'reason'=>$r,'consent'=>$c]],
            'phone' => ['/v1/verify/phone',['phone'=>trim((string)$in['phone']),'reason'=>$r,'consent'=>$c]],
            'face' => ['/v1/verify/face',['image'=>$this->normalizeBase64((string)$in['image']),'bvn'=>$digits('bvn'),'reason'=>$r,'consent'=>$c]],
            'liveness' => ['/v1/liveness/verify',['method'=>'passive','image_base64'=>$this->normalizeBase64((string)$in['image']),'reason'=>$r]],
            'bank-account' => ['/v1/verify/account',array_filter(['account_number'=>$digits('account_number'),'bank_code'=>trim((string)$in['bank_code']),'match'=>!empty($in['expected_name'])?['name'=>trim((string)$in['expected_name'])]:null])],
            'business' => ['/v1/verify/business',['rc_number'=>strtoupper(trim((string)$in['rc_number']))]],
            'passport' => ['/v1/verify/passport',['passport_number'=>strtoupper(trim((string)$in['passport_number'])),'reason'=>$r,'consent'=>$c]],
            'drivers-licence' => ['/v1/verify/drivers-license',['license_number'=>strtoupper(trim((string)$in['license_number'])),'reason'=>$r,'consent'=>$c]],
            'voters-card' => ['/v1/verify/voters-card',['vin'=>strtoupper(trim((string)$in['vin'])),'reason'=>$r,'consent'=>$c]],
            'aml' => ['/v1/screen',array_filter(['name'=>trim((string)$in['name']),'entity_type'=>'person','date_of_birth'=>$in['date_of_birth'] ?? null,'nationality'=>'NG','reason'=>$r,'consent'=>$c])],
            'fraud-signals' => ['/v1/signals',array_filter(['phone'=>trim((string)($in['phone'] ?? '')),'bvn'=>$digits('bvn'),'reason'=>$r,'consent'=>$c])],
            'transfer-check' => ['/v1/transfers/check',array_filter(['account_number'=>$digits('account_number'),'bank_code'=>trim((string)$in['bank_code']),'amount'=>(int)round((float)($in['amount'] ?? 0)*100),'expected_name'=>trim((string)($in['expected_name'] ?? '')),'channel'=>'app'])],
            'document' => ['/v1/verify/document',array_filter(['document_type'=>$in['document_type'] ?? 'nin_slip','front_image'=>$this->normalizeBase64((string)$in['front_image']),'selfie_image'=>!empty($in['selfie_image'])?$this->normalizeBase64((string)$in['selfie_image']):null,'reason'=>$r,'consent'=>$c])],
            'otp' => ['/v1/otp/send',['phone'=>trim((string)$in['phone']),'reason'=>$r,'consent'=>$c]],
            default => [null,null],
        };
        if (!$path) return ['ok'=>false,'message'=>'Unknown service.','data'=>[]];
        if ($attestation && $slug==='share-code') $payload['consent'] = $c;
        return $this->callGeneric($path,$payload,$slug);
    }
    public function verifyOtp(string $id, string $code): array
    { return $this->callGeneric('/v1/otp/verify',['id'=>$id,'code'=>trim($code)],'otp'); }
    private function callGeneric(string $path, array $payload, string $slug): array
    {
        try {
            $res = Http::withToken($this->config['api_key'])->acceptJson()->connectTimeout(self::CONNECT_TIMEOUT)->timeout(20)
                ->withHeaders(['Idempotency-Key'=>'fuwa-'.hash('sha256',$path.json_encode($payload).now()->format('YmdHi'))])
                ->post($this->config['base_url'].$path,$payload);
        } catch (\Throwable $e) {
            Log::warning('Speedmap request failed',['error'=>$e->getMessage()]);
            return ['ok'=>false,'message'=>'Verification is temporarily unavailable. Please try again shortly.','reason_code'=>'unavailable','terminal'=>false,'data'=>[]];
        }
        $json = $res->json(); if (!is_array($json)) return ['ok'=>false,'message'=>'Verification is temporarily unavailable. Please try again shortly.','reason_code'=>'unavailable','terminal'=>false,'data'=>[]];
        $status = strtolower((string)($json['status'] ?? ''));
        $data = $this->extractRecord($json);
        $summary = is_array($json['summary'] ?? null) ? $json['summary'] : [];
        $identity = in_array($slug,['nin-basic','nin-advanced','share-code','bvn','bvn-advanced','phone','passport','drivers-licence','voters-card','document'],true);
        $ok = $res->successful() && empty($json['error']) && !in_array($status,['not_found','failed','pending'],true)
            && ($identity ? $data !== [] : ($data !== [] || $summary !== [] || in_array($status,['verified','sent','completed','success'],true) || isset($json['id'])));
        if ($slug==='otp' && $path==='/v1/otp/send') $ok = $res->successful() && (!empty($json['id']) || !empty($data['id']) || $status==='sent');
        $billing = $this->recordBilling($path, $json);
        if (!$ok) {
            $reason = SpeedmapFailureReason::map($json, $res->status(), $slug);
            return ['ok'=>false,'message'=>$reason['message'],'raw_message'=>$this->rawError($json),
                'reason_code'=>$reason['code'],'response_code'=>$reason['code'],'terminal'=>$reason['terminal'],
                'data'=>[],'raw_status'=>$status,'http_status'=>$res->status(),'billing_amount_kobo'=>$billing];
        }
        $mapped = $this->mapData($data,$json);
        if ($billing !== null) $mapped['_billing_amount_kobo'] = $billing;
        return ['ok'=>true,'message'=>'Verification successful','data'=>array_merge($data,$mapped),
            'summary'=>$summary,'reference_id'=>$json['reference_id'] ?? $json['id'] ?? $data['id'] ?? null,'otp_id'=>$json['id'] ?? $data['id'] ?? null];
    }
    private function normalizeBase64(string $s): string
    { return str_contains($s, ',') && str_starts_with($s, 'data:') ? explode(',', $s, 2)[1] : $s; }
    private function call(string $path, array $payload, ?string $expectedNin = null, ?string $expectedBvn = null): array
    {
        try {
            $res = Http::withToken($this->config['api_key'])->acceptJson()->connectTimeout(self::CONNECT_TIMEOUT)->timeout(self::TIMEOUT)
                ->withHeaders(['Idempotency-Key' => 'fuwa-' . hash('sha256', $path . json_encode($payload) . now()->format('YmdHi'))])
                ->post($this->config['base_url'] . $path, $payload);
        } catch (\Throwable $e) {
            Log::warning('Speedmap request failed', ['error' => $e->getMessage()]);
            return ['ok'=>false,'message'=>'Verification is temporarily unavailable. Please try again shortly.','reason_code'=>'unavailable','terminal'=>false,'data'=>[],'http_status'=>null,'terminal'=>false];
        }
        $json = $res->json();
        if (!is_array($json)) return ['ok'=>false,'message'=>'Verification is temporarily unavailable. Please try again shortly.','reason_code'=>'unavailable','terminal'=>false,'data'=>[],'http_status'=>$res->status(),'terminal'=>false];
        $status = strtolower(trim((string)($json['status'] ?? $json['result'] ?? '')));
        if (in_array($status, ['success','successful','completed','complete','passed','match'], true)) $status = 'verified';
        $data = $this->extractRecord($json);
        $billing = $this->recordBilling($path, $json);
        if ($status === 'verified' && $this->hasEvidence($data, $expectedNin, $expectedBvn)) {
            $mapped = $this->mapData($data, $json);
            // Advanced responses omit the identifier itself (names,
            // DOB, gender, photo only). The provider verified this
            // exact NIN/BVN, so carry it into the result; without it
            // downstream evidence gates reject a real verification.
            if ($expectedNin !== null && empty($mapped['nin'])) $mapped['nin'] = $expectedNin;
            if ($expectedBvn !== null && empty($mapped['bvn'])) $mapped['bvn'] = $expectedBvn;
            if ($billing !== null) $mapped['_billing_amount_kobo'] = $billing;
            return ['ok'=>true,'message'=>'Verification successful','data'=>$mapped,'http_status'=>$res->status(),'terminal'=>false,'billing_amount_kobo'=>$billing];
        }
        if ($status === 'verified') {
            $raw = $this->rawError($json);
            return ['ok'=>false,'message'=>'Verification is temporarily unavailable. Please try again shortly.',
                'raw_message'=>$raw !== '' ? $raw : 'Provider returned verified with no usable record. Keys: '.implode(',', array_keys($json)).'; data keys: '.implode(',', array_keys($data)).'; summary keys: '.implode(',', array_keys(is_array($json['summary'] ?? null) ? $json['summary'] : [])).'; reference: '.(string)($json['reference_id'] ?? $json['id'] ?? ''),
                'reason_code'=>'unavailable','data'=>[],'http_status'=>$res->status(),'terminal'=>false,'raw_status'=>$status,'reference_id'=>$json['reference_id'] ?? $json['id'] ?? null,'billing_amount_kobo'=>$billing];
        }
        $rawMsg = $this->rawError($json) ?: 'Verification failed';
        $service = match (true) {
            str_contains($path, '/phone') => 'phone',
            str_contains($path, '/bvn') => 'bvn',
            ($payload['method'] ?? '') === 'share_code' => 'share-code',
            ($payload['method'] ?? '') === 'in_person' => 'selfie',
            default => 'nin',
        };
        $reason = SpeedmapFailureReason::map($json, $res->status(), $service);
        // Terminal only for a real result about the record itself
        // (not found, suspended, invalid input). Generic failed and
        // every technical code fail over to the next provider.
        $terminal = $reason['terminal'] && !$reason['technical'];
        return ['ok'=>false,'message'=>$reason['message'],'raw_message'=>$rawMsg,'data'=>[],'http_status'=>$res->status(),'terminal'=>$terminal,
            'reason_code'=>$reason['code'],'response_code'=>$reason['code'],'billing_amount_kobo'=>$billing];
    }
    /** Wallet is charged per call, not-found included, but there is no
     * balance endpoint: ledger every billed response so the admin
     * estimated balance reduces by real spend. Never fatal. */
    private function recordBilling(string $path, array $json): ?int
    {
        $kobo = $json['billing']['amount_kobo'] ?? null;
        if (!is_numeric($kobo) || (int)$kobo <= 0) return is_numeric($kobo) ? (int)$kobo : null;
        try {
            if (Schema::hasTable('speedmap_spend_ledger')) {
                DB::table('speedmap_spend_ledger')->insert([
                    'endpoint'=>$path,'status'=>strtolower((string)($json['status'] ?? '')) ?: null,
                    'amount_kobo'=>(int)$kobo,'created_at'=>now(),'updated_at'=>now(),
                ]);
            }
        } catch (\Throwable $e) { Log::warning('Speedmap spend ledger write failed',['error'=>$e->getMessage()]); }
        return (int)$kobo;
    }
    /** Record may sit in data, a nested envelope, or summary (full
     * names only there; masked assertion names are not evidence). */
    private function extractRecord(array $json): array
    {
        $summary = is_array($json['summary'] ?? null) ? $json['summary'] : [];
        foreach ([$json['data'] ?? null, $json['result'] ?? null, $json['record'] ?? null,
                  $json['verification']['data'] ?? null, $json['verification'] ?? null] as $cand) {
            if (!is_array($cand) || $cand === []) continue;
            foreach (['data','record','identity','result','person','subject_record'] as $nest) {
                if (is_array($cand[$nest] ?? null) && $cand[$nest] !== []) $cand = array_merge($cand, $cand[$nest]);
            }
            if ($this->recordName($cand) !== '' || isset($cand['nin']) || isset($cand['bvn'])) return array_merge($summary, $cand);
        }
        return $summary;
    }
    private function recordName(array $d): string
    {
        foreach (['first_name','firstname','firstName','given_name','given_names','givenNames','last_name','lastname','lastName','surname','family_name','full_name','fullname','fullName','name'] as $k) {
            $v = trim((string)($d[$k] ?? ''));
            if ($v !== '' && !str_contains($v, '*')) return $v;
        }
        return '';
    }
    private function rawError(array $json): string
    {
        $e = $json['error'] ?? null;
        if (is_string($e) && trim($e) !== '') return trim($e);
        if (is_array($e)) {
            $m = trim((string)($e['message'] ?? $e['detail'] ?? ''));
            $c = trim((string)($e['code'] ?? ''));
            if ($m !== '') return $c !== '' ? $c.': '.$m : $m;
            if ($c !== '') return $c;
        }
        return trim((string)($json['message'] ?? $json['detail'] ?? ''));
    }
    private function hasEvidence(array $d, ?string $nin, ?string $bvn): bool
    {
        if ($this->recordName($d) === '') return false;
        if ($nin !== null && isset($d['nin']) && preg_replace('/\D/','',(string)$d['nin']) !== $nin) return false;
        if ($bvn !== null && isset($d['bvn']) && preg_replace('/\D/','',(string)$d['bvn']) !== $bvn) return false;
        return true;
    }
    private function mapData(array $d, array $json): array
    {
        $full = trim((string)($d['full_name'] ?? $d['fullname'] ?? $d['fullName'] ?? $d['name'] ?? ''));
        $parts = $full !== '' && !str_contains($full, '*') ? preg_split('/\s+/', $full) : [];
        return array_filter([
            'firstname' => $d['first_name'] ?? $d['firstname'] ?? $d['firstName'] ?? $d['given_name'] ?? $d['given_names'] ?? ($parts[0] ?? null),
            'surname' => $d['last_name'] ?? $d['surname'] ?? $d['lastname'] ?? $d['lastName'] ?? $d['family_name'] ?? (count($parts) > 1 ? end($parts) : null),
            'middlename' => $d['middle_name'] ?? $d['middlename'] ?? $d['middleName'] ?? (count($parts) > 2 ? implode(' ', array_slice($parts, 1, -1)) : null),
            'nin' => $d['nin'] ?? null, 'bvn' => $d['bvn'] ?? null,
            'birthdate' => $d['date_of_birth'] ?? $d['birthdate'] ?? $d['dob'] ?? $d['dateOfBirth'] ?? null,
            'gender' => isset($d['gender']) ? strtoupper((string)$d['gender']) : null,
            'telephoneno' => $d['phone'] ?? $d['telephoneno'] ?? $d['phone_number'] ?? $d['telephone'] ?? null,
            'email' => $d['email'] ?? null,
            'photo' => $d['photo'] ?? $d['photo_base64'] ?? $d['image'] ?? null,
            'address' => is_array($d['residence'] ?? null) ? ($d['residence']['address'] ?? null) : ($d['address'] ?? null),
            'reference_id' => $json['reference_id'] ?? null,
        ], fn($v) => $v !== null && $v !== '');
    }
}
