<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class NinAuthWebhookEvent extends Model
{
    protected $table = 'ninauth_webhook_events';

    protected $fillable = [
        'event_type',
        'verification_id',
        'payload',
        'headers',
        'status',
        'report_payload',
        'report_fetched_at',
    ];

    protected $casts = [
        'payload' => 'array',
        'headers' => 'array',
        'report_payload' => 'array',
        'report_fetched_at' => 'datetime',
    ];
}
