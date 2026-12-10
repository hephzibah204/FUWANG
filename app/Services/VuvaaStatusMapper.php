<?php
namespace App\Services;

class VuvaaStatusMapper
{
    private const STATUS_CODES = [
        '200' => ['status' => 'successful', 'message' => 'Verification successful.', 'uiState' => 'completed'],
        '00' => ['status' => 'successful', 'message' => 'Verification successful.', 'uiState' => 'completed'],
        '51' => ['status' => 'error', 'message' => 'Verification is temporarily unavailable. Please try again shortly.', 'uiState' => 'error'],
        '99' => ['status' => 'pending', 'message' => 'Verification is still being processed.', 'uiState' => 'verifying'],
    ];

    public static function map(string $statusCode): array
    {
        return self::STATUS_CODES[$statusCode] ?? [
            'status' => 'unknown',
            'message' => 'Verification status could not be confirmed. Please try again shortly.',
            'uiState' => 'error'
        ];
    }
}
