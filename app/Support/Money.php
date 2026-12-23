<?php
namespace App\Support;
/** Integer-kobo boundary: convert once, never float-drift. */
class Money {
 public static function toKobo(float|int|string $naira): int { return (int) round(((float)$naira)*100); }
 public static function fromKobo(int $kobo): float { return $kobo/100; }
 public static function normalize(float $naira): float { return self::fromKobo(self::toKobo($naira)); }
}
