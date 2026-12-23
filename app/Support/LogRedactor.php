<?php
namespace App\Support;
class LogRedactor {
 private const KEYS=['password','password_confirmation','token','api_token','secret','credit_card','cvv','nin','bvn','share_code','sharecode','selfie','photo','image','authorization','x-api-token','tracking_id'];
 public static function redact(mixed $data): mixed {
  if(is_array($data)){foreach($data as $k=>$v){$data[$k]=is_string($k)&&self::sensitive($k)?'[REDACTED]':self::redact($v);}return $data;}
  if(is_string($data)&&strlen($data)>200&&preg_match('/^[A-Za-z0-9+\/=]+$/',$data)) return '[REDACTED]';
  return $data;
 }
 private static function sensitive(string $k): bool {$k=strtolower($k);foreach(self::KEYS as $s){if($k===$s||str_contains($k,$s))return true;}return false;}
}
