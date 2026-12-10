<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class IdempotencyKey extends Model
{
    protected $fillable = ['scope', 'user_id', 'key_hash', 'payload_hash', 'status', 'reference', 'response', 'expires_at'];

    protected $casts = ['response' => 'array', 'expires_at' => 'datetime'];
}
