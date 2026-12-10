<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class VtuTransaction extends Model
{
    public function user()
    {
        return $this->belongsTo(User::class);
    }

    protected $fillable = [
        'user_id',
        'custom_api_id',
        'service_type',
        'direction',
        'amount',
        'fee',
        'total',
        'transaction_id',
        'status',
        'request_payload',
        'response_payload',
        'provider_reference',
        'error_message',
    ];

    public function setProviderReferenceAttribute($value): void
    {
        // Column widened to text in Batch 15; cap defensively so a
        // long provider reference can never 500 the settlement.
        $this->attributes['provider_reference'] = $value !== null ? substr((string) $value, 0, 1000) : null;
    }

    protected $casts = [
        'request_payload' => 'array',
        'response_payload' => 'array',
        'amount' => 'float',
        'fee' => 'float',
        'total' => 'float',
    ];
}

