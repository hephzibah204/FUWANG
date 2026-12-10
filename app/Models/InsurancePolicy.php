<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class InsurancePolicy extends Model
{
    protected $fillable = [
        'user_id',
        'reference',
        'plate_number',
        'insured_name',
        'variation_code',
        'amount',
        'certificate_url',
        'policy_number',
        'status',
        'provider_response',
    ];

    protected $casts = [
        'amount' => 'float',
        'provider_response' => 'array',
    ];

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
