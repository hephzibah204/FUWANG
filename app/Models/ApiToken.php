<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ApiToken extends Model
{
    protected $fillable = [
        'user_id',
        'name',
        'token_hash',
        'last_four',
        'abilities',
        'rate_limit_per_minute',
        'last_used_at',
        'expires_at',
        'revoked_at',
        'environment','ip_allowlist','last_used_ip','rotated_from_id','grace_expires_at',
        'daily_spend_cap_kobo','suspended_at','suspension_reason',
    ];

    protected $casts = [
        'abilities' => 'array',
        'last_used_at' => 'datetime',
        'expires_at' => 'datetime',
        'revoked_at' => 'datetime','ip_allowlist'=>'array','grace_expires_at'=>'datetime','suspended_at'=>'datetime','daily_spend_cap_kobo'=>'integer',
    ];

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}

