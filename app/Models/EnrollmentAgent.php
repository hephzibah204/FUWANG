<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class EnrollmentAgent extends Model
{
    use HasFactory;

    protected $table = 'enrollment_agents';

    protected $fillable = [
        'user_id',
        'agent_type',
        'company_agent_code',
        'is_fast_tracked',
        'full_name',
        'phone_number',
        'state',
        'residential_address',
        'office_address',
        'bvn',
        'nin',
        'nin_verified',
        'nin_verification_meta',
        'nin_server_status',
        'has_machine',
        'machine_imei',
        'utility_bill_path',
        'picture_path',
        'shop_picture_paths',
        'bank_name',
        'bank_code',
        'bank_account_number',
        'bank_account_name',
        'business_registration_number',
        'business_registration_doc_path',
        'status',
        'rejection_reason',
        'accepted_terms',
        'terms_accepted_at',
        'onboarding_step',
        'total_enrollments',
        'monthly_enrollments',
        'is_mva_of_month',
        'meta',
        'approved_at',
        // License accreditation fields
        'license_status',
        'license_fee_amount',
        'license_fee_paid',
        'license_payment_method',
        'license_payment_reference',
        'license_proof_path',
        'license_proof_meta',
        'license_paid_at',
        'license_verified_by',
        'license_verified_at',
        'license_rejection_reason',
        'license_admin_notes',
    ];

    protected $casts = [
        'nin_verified' => 'boolean',
        'nin_verification_meta' => 'array',
        'has_machine' => 'boolean',
        'accepted_terms' => 'boolean',
        'is_fast_tracked' => 'boolean',
        'is_mva_of_month' => 'boolean',
        'meta' => 'array',
        'shop_picture_paths' => 'array',
        'approved_at' => 'datetime',
        'terms_accepted_at' => 'datetime',
        'total_enrollments' => 'integer',
        'monthly_enrollments' => 'integer',
        'license_fee_amount' => 'decimal:2',
        'license_fee_paid' => 'decimal:2',
        'license_proof_meta' => 'array',
        'license_paid_at' => 'datetime',
        'license_verified_at' => 'datetime',
    ];

    /**
     * Every registered agent gets a unique agent code (owner ruling
     * 2026-12-23). Roster/existing agents keep the code they claimed
     * with; new agents are issued AG-{id} at registration and it is
     * stored, not just displayed. The unique index on
     * company_agent_code backs this up.
     */
    protected static function booted(): void
    {
        static::created(function (self $agent) {
            if (empty(trim((string) $agent->company_agent_code))) {
                $agent->forceFill(['company_agent_code' => static::generateAgentCode($agent->id)])->saveQuietly();
            }
        });
    }

    public static function generateAgentCode(int $id): string
    {
        $base = 'AG-' . str_pad((string) $id, 5, '0', STR_PAD_LEFT);
        $code = $base;
        $suffix = 2;
        while (static::where('company_agent_code', $code)->where('id', '!=', $id)->exists()) {
            $code = $base . '-' . $suffix++;
        }

        return $code;
    }

    public function displayCode(): string
    {
        return $this->company_agent_code ?: ('AG-' . str_pad((string) $this->id, 5, '0', STR_PAD_LEFT));
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function licenseVerifiedBy(): BelongsTo
    {
        return $this->belongsTo(Admin::class, 'license_verified_by');
    }

    public function licenseTransactions()
    {
        return $this->hasMany(AgentLicenseTransaction::class, 'agent_id')->latest();
    }

    public function isLicensePaid(): bool
    {
        return in_array($this->license_status, ['paid', 'waived'], true);
    }

    /**
     * How many NIN licenses this agent holds: one per completed license
     * transaction (agents may buy more than one license, owner request
     * 2026-11-27). Falls back to 1 for legacy paid agents with no
     * transaction rows.
     */
    public function licensesOwned(): int
    {
        $completed = AgentLicenseTransaction::where('agent_id', $this->id)
            ->where('status', 'completed')
            ->count();

        return max($completed, $this->isLicensePaid() ? 1 : 0);
    }

    /**
     * Anti-scam activation verification (owner question 2026-11-28): a
     * per-agent activation code that exists ONLY inside the agent's
     * logged-in account. It rides inside the WhatsApp onboarding message,
     * and the admin approves activation only when the code sent matches
     * this record, so a copied or forwarded message from a stranger's
     * number proves nothing on its own.
     */
    public function activationCode(): ?string
    {
        $code = data_get($this->meta, 'activation_code');

        return $code ? (string) $code : null;
    }

    public function ensureActivationCode(): string
    {
        $code = $this->activationCode();
        $expiresAt = data_get($this->meta, 'activation_code_expires_at');
        if ($code && $expiresAt && now()->lessThanOrEqualTo(\Carbon\Carbon::parse($expiresAt))) {
            return $code;
        }

        return $this->rotateActivationCode();
    }

    public function rotateActivationCode(): string
    {
        $code = 'ACT-' . strtoupper(Str::random(8));
        $meta = (array) ($this->meta ?? []);
        $meta['activation_code'] = $code;
        $meta['activation_code_expires_at'] = now()->addDays(30)->toDateTimeString();
        $this->update(['meta' => $meta]);
        $this->meta = $meta;

        return $code;
    }

    public function ensureIdVerifyToken(): string
    {
        $token = data_get($this->meta, 'id_verify_token');
        if ($token) {
            return (string) $token;
        }
        $token = Str::random(40);
        $meta = (array) ($this->meta ?? []);
        $meta['id_verify_token'] = $token;
        $this->update(['meta' => $meta]);
        $this->meta = $meta;

        return $token;
    }

    public function activationStatus(): ?string
    {
        $status = data_get($this->meta, 'activation_status');

        return $status ? (string) $status : null;
    }

    /**
     * Admin-managed onboarding status (owner request 2026-11-28): staff
     * move an agent through Pending Review -> Onboarding Ongoing ->
     * Onboarded as the NIMC process progresses. Defaults to Pending
     * Review until staff set otherwise.
     */
    public const ONBOARDING_STATUSES = [
        'pending_review' => 'Pending Review',
        'ongoing' => 'Onboarding Ongoing',
        'onboarded' => 'Onboarded',
    ];

    public function onboardingStatus(): string
    {
        $status = (string) (data_get($this->meta, 'onboarding_status') ?: 'pending_review');

        return array_key_exists($status, self::ONBOARDING_STATUSES) ? $status : 'pending_review';
    }

    public function onboardingStatusLabel(): string
    {
        return self::ONBOARDING_STATUSES[$this->onboardingStatus()];
    }

    /**
     * The documents an agent must upload before paying for a license
     * (owner request 2026-11-27): the same pair the onboarding portal
     * marks "* Required" and compliance acceptance already demands.
     *
     * @return string[] labels of the documents still missing
     */
    /**
     * Everything an agent must have on file before paying for the NIN
     * License (owner ruling 2026-12-08): Utility Bill, Passport
     * Picture, BVN number, pictures of their shop or office, and bank
     * bank account details. The CAC certificate is
     * optional and never blocks payment.
     */
    public function missingRequiredDocuments(): array
    {
        $missing = [];
        if (!$this->documentFileExists($this->utility_bill_path)) {
            $missing[] = 'Utility Bill';
        }
        if (!$this->documentFileExists($this->picture_path)) {
            $missing[] = 'Passport Picture';
        }
        if (empty($this->bvn)) {
            $missing[] = 'BVN';
        }
        $shopPictures = array_filter((array) ($this->shop_picture_paths ?? []), fn ($path) => $this->documentFileExists($path));
        if (empty($shopPictures)) {
            $missing[] = 'Shop or Office Picture';
        }
        if (empty($this->bank_name) || empty($this->bank_account_number) || empty($this->bank_account_name)) {
            $missing[] = 'Bank Account Details';
        }

        return $missing;
    }

    private function documentFileExists(?string $path): bool
    {
        if (empty($path)) {
            return false;
        }
        if (str_starts_with($path, 'http://') || str_starts_with($path, 'https://')) {
            return true;
        }

        return Storage::disk('public')->exists($path)
            || file_exists(public_path('storage/' . $path))
            || file_exists(storage_path('app/private/' . $path));
    }

    public function getShopPictureUrlsAttribute(): array
    {
        $urls = [];
        foreach ($this->shop_picture_paths ?? [] as $path) {
            if (str_starts_with($path, 'http://') || str_starts_with($path, 'https://')) {
                $urls[] = $path;
            } else {
                $urls[] = route('agent.media', ['path' => $path]);
            }
        }

        return $urls;
    }

    public function hasAllRequiredDocuments(): bool
    {
        return $this->missingRequiredDocuments() === [];
    }

    public function isLicensePendingReview(): bool
    {
        return $this->license_status === 'pending_review';
    }

    public function isLicenseUnpaid(): bool
    {
        return empty($this->license_status) || $this->license_status === 'unpaid';
    }

    public static function configuredLicensePrice(string $key): ?float
    {
        $value = SystemSetting::get($key);

        return is_numeric($value) && (float) $value > 0 ? (float) $value : null;
    }

    public static function licensePromoEndsAt(): ?string
    {
        $value = SystemSetting::get('agent_license_promo_ends_at');

        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }

    public static function isPromoActive(): bool
    {
        $promoEndsAt = self::licensePromoEndsAt();
        if ($promoEndsAt === null || self::configuredLicensePrice('agent_license_promo_price') === null) {
            return false;
        }

        try {
            return now()->lessThanOrEqualTo(\Carbon\Carbon::parse($promoEndsAt));
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * The licence fee has one source: admin pricing settings. Returning
     * null is deliberate when it is not configured, so callers must stop
     * instead of quoting or charging an invented fallback fee.
     */
    public static function getEffectiveLicenseFee(): ?float
    {
        return self::configuredLicensePrice(
            self::isPromoActive() ? 'agent_license_promo_price' : 'agent_license_regular_price'
        );
    }

    public function isApproved(): bool
    {
        return $this->status === 'approved';
    }

    public function isFullyActivated(): bool
    {
        return $this->isApproved() && ! empty($this->picture_path);
    }

    public function isPending(): bool
    {
        return $this->status === 'pending';
    }

    public function isRejected(): bool
    {
        return $this->status === 'rejected';
    }

    public function isSuspended(): bool
    {
        return $this->status === 'suspended';
    }

    public function isExistingAgent(): bool
    {
        return $this->agent_type === 'existing';
    }

    public function isNewAgent(): bool
    {
        return $this->agent_type === 'new';
    }

    public function isOnboardingSubmitted(): bool
    {
        return $this->onboarding_step === 'submitted';
    }

    public function incrementEnrollmentCount(int $count = 1): void
    {
        $this->increment('total_enrollments', $count);
        $this->increment('monthly_enrollments', $count);
        static::recalculateMva();
    }

    /**
     * Automatically recalculate and assign MVP/MVA based on highest total_enrollments.
     * The approved agent with the highest total_enrollments (> 0) is awarded MVP status.
     */
    public static function recalculateMva(): ?self
    {
        $topAgent = static::where('status', 'approved')
            ->where('total_enrollments', '>', 0)
            ->orderByDesc('total_enrollments')
            ->orderByDesc('monthly_enrollments')
            ->first();

        if ($topAgent) {
            // Clear flag on all other agents
            static::query()
                ->where('id', '!=', $topAgent->id)
                ->where('is_mva_of_month', true)
                ->update(['is_mva_of_month' => false]);

            // Ensure top agent is flagged in DB and memory
            static::query()
                ->where('id', $topAgent->id)
                ->update(['is_mva_of_month' => true]);

            $topAgent->is_mva_of_month = true;
        } else {
            static::query()
                ->where('is_mva_of_month', true)
                ->update(['is_mva_of_month' => false]);
        }

        return $topAgent;
    }

    public function getHealthScore(): int
    {
        $score = 0;
        if ($this->isApproved()) {
            $score += 40;
        }
        if (!empty($this->picture_path)) {
            $score += 25;
        }
        if ($this->nin_verified) {
            $score += 25;
        }
        if (!empty($this->machine_imei)) {
            $score += 10;
        }
        return $score;
    }

    public function getCurrentTier(): array
    {
        $count = (int) $this->monthly_enrollments;
        if ($count >= 120) {
            return ['name' => 'Platinum Tier', 'badge' => 'bg-danger', 'color' => '#f43f5e', 'bonus' => 'No bonus scheme is active', 'next' => 'Max Level', 'needed' => 0];
        }
        if ($count >= 75) {
            return ['name' => 'Gold Tier', 'badge' => 'bg-warning text-dark', 'color' => '#eab308', 'bonus' => 'No bonus scheme is active', 'next' => 'Platinum Tier', 'needed' => 120 - $count];
        }
        if ($count >= 30) {
            return ['name' => 'Silver Tier', 'badge' => 'bg-info text-dark', 'color' => '#06b6d4', 'bonus' => 'No bonus scheme is active', 'next' => 'Gold Tier', 'needed' => 75 - $count];
        }
        return ['name' => 'Bronze Tier', 'badge' => 'bg-secondary', 'color' => '#94a3b8', 'bonus' => 'No bonus scheme is active', 'next' => 'Silver Tier', 'needed' => 30 - $count];
    }

    public function getPictureUrlAttribute(): ?string
    {
        if (empty($this->picture_path)) {
            return null;
        }

        if (str_starts_with($this->picture_path, 'http://') || str_starts_with($this->picture_path, 'https://')) {
            return $this->picture_path;
        }

        return route('agent.media', ['path' => $this->picture_path]);
    }

    public function getUtilityBillUrlAttribute(): ?string
    {
        if (empty($this->utility_bill_path)) {
            return null;
        }

        if (str_starts_with($this->utility_bill_path, 'http://') || str_starts_with($this->utility_bill_path, 'https://')) {
            return $this->utility_bill_path;
        }

        return route('agent.media', ['path' => $this->utility_bill_path]);
    }

    public function getBusinessDocUrlAttribute(): ?string
    {
        if (empty($this->business_registration_doc_path)) {
            return null;
        }

        if (str_starts_with($this->business_registration_doc_path, 'http://') || str_starts_with($this->business_registration_doc_path, 'https://')) {
            return $this->business_registration_doc_path;
        }

        return route('agent.media', ['path' => $this->business_registration_doc_path]);
    }

    public function getLicenseProofUrlAttribute(): ?string
    {
        if (empty($this->license_proof_path)) {
            return null;
        }

        if (str_starts_with($this->license_proof_path, 'http://') || str_starts_with($this->license_proof_path, 'https://')) {
            return $this->license_proof_path;
        }

        return route('agent.media', ['path' => $this->license_proof_path]);
    }

    public function getPictureLocalPathAttribute(): ?string
    {
        if (empty($this->picture_path)) {
            return null;
        }

        $candidates = [
            storage_path('app/public/' . $this->picture_path),
            public_path('storage/' . $this->picture_path),
            storage_path('app/' . $this->picture_path),
            public_path($this->picture_path),
        ];

        foreach ($candidates as $candidate) {
            if (file_exists($candidate) && !is_dir($candidate)) {
                return $candidate;
            }
        }

        return null;
    }
}

