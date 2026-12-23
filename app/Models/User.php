<?php

namespace App\Models;

use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Auth\Passwords\CanResetPassword;
use Illuminate\Contracts\Auth\CanResetPassword as CanResetPasswordContract;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use App\Mail\PasswordResetMail;
use App\Models\EmailLog;
use App\Notifications\QueuedVerifyEmail;
use Spatie\Activitylog\Traits\LogsActivity;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Models\Activity;

class User extends Authenticatable implements CanResetPasswordContract, MustVerifyEmail
{
    /** @use HasFactory<\Database\Factories\UserFactory> */
    use LogsActivity, HasFactory, Notifiable, CanResetPassword;

    protected static function booted(): void
    {
        static::creating(function (User $user) {
            if (empty($user->username)) {
                $user->username = static::generateUniqueUsername($user->email ?? '');
            } else {
                // Defensive guard: ensure any username strictly fits within 20 characters (legacy MySQL schema compatibility)
                if (strlen($user->username) > 20) {
                    $user->username = static::generateUniqueUsername($user->username);
                }
            }
        });
    }

    public static function generateUniqueUsername(?string $emailOrBase = null): string
    {
        $base = !empty($emailOrBase) ? explode('@', $emailOrBase)[0] : 'user';
        $clean = \Illuminate\Support\Str::lower(preg_replace('/[^a-zA-Z0-9_]/', '', $base));
        if ($clean === '') {
            $clean = 'user';
        }

        // Limit base so base + suffix strictly never exceeds 20 characters
        do {
            $suffix = '_' . random_int(1000, 9999);
            $candidate = \Illuminate\Support\Str::limit($clean, max(1, 20 - strlen($suffix)), '') . $suffix;
        } while (static::where('username', $candidate)->exists());

        return $candidate;
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logFillable()
            ->logOnlyDirty()
            ->dontSubmitEmptyLogs();
    }

    public function tapActivity(Activity $activity, string $eventName)
    {
        $activity->description = "{$eventName}d";
    }

    public function shouldLogEvent(string $eventName): bool
    {
        if (app()->environment('testing')) {
            return false;
        }

        return true;
    }

    public function sendPasswordResetNotification($token)
    {
        if (!$this->email) {
            return;
        }

        $mailable = new PasswordResetMail($this, (string) $token);

        if (Schema::hasTable('email_logs')) {
            EmailLog::query()->create([
                'id' => $mailable->emailLogId,
                'user_id' => $this->id,
                'to_email' => $this->email,
                'type' => 'password_reset',
                'subject' => $mailable->envelope()->subject,
                'status' => 'queued',
                'metadata' => [
                    'scope' => 'security',
                ],
            ]);
        }
        try {
            Mail::to($this->email)->send($mailable);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::error('Password reset email sending failed: ' . $e->getMessage());
        }
    }

    public function sendEmailVerificationNotification()
    {
        $this->notify(new QueuedVerifyEmail);
    }

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'fullname',
        'number',
        'phone',
        'phone_number',
        'username',
        'email',
        'google_id',
        'google_avatar',
        'avatar',
        'password',
        'transaction_pin',
        'reseller_id',
        'referral_id',
        'referred_user_id',
        'online_status',
        'user_status',
        'kyc_tier',
        'kyc_rejection_reason',
        'completed_tours',
        'api_access_status',
        'email_verified_at',
        'api_application_details',
        'api_custom_pricing',
        'nin_mod_consent',
        'nin_mod_consent_at',
        'dpa_accepted_at',
        'dpa_version',
        'terms_accepted_at',
        'terms_version',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'transaction_pin',
        'remember_token',
        'google2fa_secret',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'transaction_pin' => 'hashed',
            'completed_tours' => 'array',
            'nin_mod_consent' => 'boolean',
            'nin_mod_consent_at' => 'datetime',
            'api_application_details' => 'array',
            'dpa_accepted_at' => 'datetime',
            'terms_accepted_at' => 'datetime',
            'api_custom_pricing' => 'array',
        ];
    }

    /**
     * Resolve effective developer API pricing for this user, supporting custom pricing overrides.
     */
    public function getDeveloperApiPrice(string $key, float $default = 0.0): float
    {
        $custom = $this->api_custom_pricing;
        if (is_array($custom)) {
            if (isset($custom[$key]) && is_numeric($custom[$key]) && (float)$custom[$key] > 0) {
                return (float) $custom[$key];
            }
            $shortKey = str_replace(['developer_api_', '_price'], '', $key);
            if (isset($custom[$shortKey]) && is_numeric($custom[$shortKey]) && (float)$custom[$shortKey] > 0) {
                return (float) $custom[$shortKey];
            }
        }

        $systemVal = \App\Models\SystemSetting::get($key, $default);
        if ($systemVal === null || $systemVal === '' || (!str_contains($key, 'fee') && is_numeric($systemVal) && (float)$systemVal <= 0 && $default > 0)) {
            return (float) $default;
        }

        return (float) $systemVal;
    }

    public function hasCustomApiPricing(): bool
    {
        return ! empty($this->api_custom_pricing) && is_array($this->api_custom_pricing);
    }

    /**
     * Get the wallet balance record for this user.
     */
    public function balance()
    {
        return $this->hasOne(AccountBalance::class, 'user_id', 'id');
    }

    public function apiTokens()
    {
        return $this->hasMany(ApiToken::class, 'user_id', 'id');
    }

    public function developerApiRequestLogs()
    {
        return $this->hasMany(DeveloperApiRequestLog::class, 'user_id', 'id');
    }

    public function referrer()
    {
        return $this->belongsTo(User::class, 'referred_user_id', 'id');
    }

    public function referredUsers()
    {
        return $this->hasMany(User::class, 'referred_user_id', 'id');
    }

    public function referralsMade()
    {
        return $this->hasMany(Referral::class, 'referrer_user_id', 'id');
    }

    public function referralRecord()
    {
        return $this->hasOne(Referral::class, 'referred_user_id', 'id');
    }

    /**
     * Get the transactions for this user.
     */
    public function transactions()
    {
        return $this->hasMany(Transaction::class, 'user_email', 'email');
    }

    /**
     * Get the verification results for this user.
     */
    public function verificationResults()
    {
        return $this->hasMany(VerificationResult::class);
    }
    
    public function hasCompletedTour($tour)
    {
        return in_array($tour, $this->completed_tours ?? []);
    }

    public function logisticsProfile()
    {
        return $this->hasOne(LogisticsProfile::class);
    }

    /**
     * Get API access status, respecting explicit statuses ('approved', 'pending', 'rejected', 'revoked', 'suspended').
     * If setting 'api_approve_by_default' is enabled, unassigned users are auto-approved; otherwise 'none' (requires application).
     */
    public function getApiAccessStatusAttribute($value)
    {
        $explicitStatuses = ['approved', 'pending', 'rejected', 'revoked', 'suspended'];
        if (in_array(strtolower((string) $value), $explicitStatuses, true)) {
            return $value;
        }

        // If explicitly reviewed or set to none by admin, do not auto-approve
        if (strtolower((string) $value) === 'none' && !empty($this->api_application_details['reviewed_by'])) {
            return 'none';
        }

        // Query the settings value dynamically (defaults to false so developers must apply first)
        $approveByDefault = filter_var(\App\Models\SystemSetting::get('api_approve_by_default', false), FILTER_VALIDATE_BOOL);
        if ($approveByDefault) {
            return 'approved';
        }

        return $value ?: 'none';
    }

    public function parcelAgent()
    {
        return $this->hasOne(\App\Models\ParcelAgent::class);
    }

    public function enrollmentAgent()
    {
        return $this->hasOne(\App\Models\EnrollmentAgent::class, 'user_id', 'id');
    }

    public function isEnrollmentAgent(): bool
    {
        return (bool) $this->enrollmentAgent;
    }

    public function isApprovedEnrollmentAgent(): bool
    {
        return $this->enrollmentAgent && ($this->enrollmentAgent->isApproved() || $this->enrollmentAgent->status !== 'rejected');
    }

    public function activeDashboardMode(): string
    {
        if (!$this->isEnrollmentAgent()) {
            return 'user';
        }

        return session('active_dashboard_mode', 'agency');
    }

    /**
     * Get the user's wallet balance from AccountBalance.
     */
    public function getWalletBalanceAttribute(): float
    {
        return (float) ($this->balance?->user_balance ?? 0);
    }

    /**
     * Alias 'phone' and 'phone_number' to 'number' column for backwards compatibility and view access.
     */
    public function getPhoneAttribute(): ?string
    {
        return $this->number;
    }

    public function setPhoneAttribute($value): void
    {
        $this->attributes['number'] = $value;
    }

    public function getPhoneNumberAttribute(): ?string
    {
        return $this->number;
    }

    public function setPhoneNumberAttribute($value): void
    {
        $this->attributes['number'] = $value;
    }

    /**
     * Get the resolved public URL for the user's avatar.
     */
    public function getAvatarUrlAttribute(): ?string
    {
        if (!empty($this->avatar)) {
            if (str_starts_with($this->avatar, 'http://') || str_starts_with($this->avatar, 'https://') || str_starts_with($this->avatar, '//')) {
                return $this->avatar;
            }
            return \Illuminate\Support\Facades\Storage::url($this->avatar);
        }

        if (!empty($this->google_avatar)) {
            return $this->google_avatar;
        }

        return null;
    }

    /**
     * Verify a transaction PIN. Legacy plaintext values are compared
     * constant-time and rehashed immediately on success (D3).
     */
    public function verifyTransactionPin(string $candidate): bool
    {
        $stored = $this->getRawOriginal('transaction_pin') ?? $this->attributes['transaction_pin'] ?? null;
        if ($stored === null || $stored === '') {
            return false;
        }
        $stored = (string) $stored;
        if (\Illuminate\Support\Facades\Hash::isHashed($stored)) {
            return \Illuminate\Support\Facades\Hash::check($candidate, $stored);
        }
        if (! hash_equals($stored, $candidate)) {
            return false;
        }
        $this->forceFill(['transaction_pin' => $candidate])->save();
        return true;
    }
}
