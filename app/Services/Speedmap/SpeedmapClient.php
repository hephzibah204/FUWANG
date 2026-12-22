<?php
namespace App\Services\Speedmap;
use App\Models\CustomApi;
use App\Models\SystemSetting;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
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
    public function verifyNin(string $nin): array
    { return $this->call('/v1/verify/nin/advanced', ['method'=>'nin','nin'=>preg_replace('/\D/','',$nin),'reason'=>$this->config['reason'],'consent'=>['obtained'=>true]], preg_replace('/\D/','',$nin)); }
    public function verifyShareCode(string $code): array
    { return $this->call('/v1/verify/nin/advanced', ['method'=>'share_code','share_code'=>strtoupper(trim($code)),'reason'=>$this->config['reason']]); }
    public function verifySelfie(string $nin, string $selfieBase64): array
    { return $this->call('/v1/verify/nin/advanced', ['method'=>'in_person','nin'=>preg_replace('/\D/','',$nin),'selfie_image'=>$this->normalizeBase64($selfieBase64),'reason'=>$this->config['reason']], preg_replace('/\D/','',$nin)); }
    public function verifyPhone(string $phone): array
    { return $this->call('/v1/verify/phone', ['phone'=>trim($phone),'reason'=>$this->config['reason'],'consent'=>['obtained'=>true]]); }
    public function verifyBvn(string $bvn): array
    { return $this->call('/v1/verify/bvn', ['method'=>'core','bvn'=>preg_replace('/\D/','',$bvn),'reason'=>$this->config['reason'],'consent'=>['obtained'=>true]], null, preg_replace('/\D/','',$bvn)); }
    private function normalizeBase64(string $s): string
    { return str_contains($s, ',') && str_starts_with($s, 'data:') ? explode(',', $s, 2)[1] : $s; }
    private function call(string $path, array $payload, ?string $expectedNin = null, ?string $expectedBvn = null): array
    {
        try {
            $res = Http::withToken($this->config['api_key'])->acceptJson()->timeout(30)
                ->withHeaders(['Idempotency-Key' => 'fuwa-' . hash('sha256', $path . json_encode($payload) . now()->format('YmdHi'))])
                ->post($this->config['base_url'] . $path, $payload);
        } catch (\Throwable $e) {
            Log::warning('Speedmap request failed', ['error' => $e->getMessage()]);
            return ['ok'=>false,'message'=>'Verification service is temporarily unavailable.','data'=>[],'http_status'=>null,'terminal'=>false];
        }
        $json = $res->json();
        if (!is_array($json)) return ['ok'=>false,'message'=>'Invalid response from verification service.','data'=>[],'http_status'=>$res->status(),'terminal'=>false];
        $status = strtolower((string)($json['status'] ?? ''));
        $data = is_array($json['data'] ?? null) ? $json['data'] : [];
        if ($status === 'verified' && $this->hasEvidence($data, $expectedNin, $expectedBvn)) {
            return ['ok'=>true,'message'=>'Verification successful','data'=>$this->mapData($data, $json),'http_status'=>$res->status(),'terminal'=>false];
        }
        if ($status === 'verified') {
            return ['ok'=>false,'message'=>'Provider returned no usable result.','data'=>[],'http_status'=>$res->status(),'terminal'=>false];
        }
        $msg = (string)($json['error']['message'] ?? $json['message'] ?? 'Verification failed');
        $terminal = in_array($status, ['not_found','failed'], true) && $res->status() < 500;
        if ($res->status() === 202 || $status === 'pending') { $msg = 'Verification is still being processed.'; $terminal = false; }
        return ['ok'=>false,'message'=>$msg,'data'=>[],'http_status'=>$res->status(),'terminal'=>$terminal,
            'response_code'=>(string)($json['error']['code'] ?? '')];
    }
    private function hasEvidence(array $d, ?string $nin, ?string $bvn): bool
    {
        $name = trim((string)($d['first_name'] ?? $d['firstname'] ?? '')) !== '' || trim((string)($d['last_name'] ?? $d['surname'] ?? '')) !== '';
        if (!$name) return false;
        if ($nin !== null && isset($d['nin']) && preg_replace('/\D/','',(string)$d['nin']) !== $nin) return false;
        if ($bvn !== null && isset($d['bvn']) && preg_replace('/\D/','',(string)$d['bvn']) !== $bvn) return false;
        return true;
    }
    private function mapData(array $d, array $json): array
    {
        return array_filter([
            'firstname' => $d['first_name'] ?? $d['firstname'] ?? null,
            'surname' => $d['last_name'] ?? $d['surname'] ?? null,
            'middlename' => $d['middle_name'] ?? $d['middlename'] ?? null,
            'nin' => $d['nin'] ?? null, 'bvn' => $d['bvn'] ?? null,
            'birthdate' => $d['date_of_birth'] ?? $d['birthdate'] ?? null,
            'gender' => isset($d['gender']) ? strtoupper((string)$d['gender']) : null,
            'telephoneno' => $d['phone'] ?? $d['telephoneno'] ?? null,
            'email' => $d['email'] ?? null,
            'photo' => $d['photo'] ?? null,
            'address' => is_array($d['residence'] ?? null) ? ($d['residence']['address'] ?? null) : ($d['address'] ?? null),
            'reference_id' => $json['reference_id'] ?? null,
        ], fn($v) => $v !== null && $v !== '');
    }
}
