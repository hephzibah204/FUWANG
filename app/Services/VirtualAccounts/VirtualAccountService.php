<?php

namespace App\Services\VirtualAccounts;

use App\Models\BankDetail;
use App\Models\User;
use App\Models\VirtualAccount;
use App\Services\VirtualAccounts\Providers\FlutterwaveVirtualAccountProvider;
use App\Services\VirtualAccounts\Providers\MonnifyVirtualAccountProvider;
use App\Services\VirtualAccounts\Providers\PalmpayVirtualAccountProvider;
use App\Services\VirtualAccounts\Providers\PaystackVirtualAccountProvider;
use App\Services\VirtualAccounts\Providers\PayvesselVirtualAccountProvider;
use App\Services\VirtualAccounts\Providers\VirtualAccountProvider;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class VirtualAccountService
{
    public const MAX_ACCOUNTS_PER_USER = 4;

    /**
     * @return array{status:bool, accounts:array<int,array<string,mixed>>, providers:array<string,mixed>}
     */
    public function ensureAccounts(User $user, bool $force = false): array
    {
        $providers = $this->providers();

        $providerStatus = [];

        DB::transaction(function () use ($user, $force, $providers, &$providerStatus) {
            if (!$force) {
                $this->importLegacyBankDetails($user);
            }

            $existing = VirtualAccount::query()
                ->where('user_id', $user->id)
                ->whereIn('status', ['active', 'pending'])
                ->lockForUpdate()
                ->get();

            $count = $existing->count();
            if ($count >= self::MAX_ACCOUNTS_PER_USER && !$force) {
                foreach ($providers as $provider) {
                    $providerStatus[$provider->name()] = ['ok' => true, 'skipped' => true, 'message' => 'Account limit reached.'];
                }
                return;
            }

            foreach ($providers as $provider) {
                if ($count >= self::MAX_ACCOUNTS_PER_USER) {
                    $providerStatus[$provider->name()] = ['ok' => true, 'skipped' => true, 'message' => 'Account limit reached.'];
                    continue;
                }

                if (!$provider->supportsVirtualAccounts()) {
                    $providerStatus[$provider->name()] = ['ok' => false, 'message' => 'Bank transfer accounts are not available right now.'];
                    continue;
                }

                $already = VirtualAccount::query()
                    ->where('user_id', $user->id)
                    ->where('gateway', $provider->name())
                    ->whereIn('status', ['active', 'pending'])
                    ->exists();

                if ($already && !$force) {
                    $providerStatus[$provider->name()] = ['ok' => true, 'skipped' => true];
                    continue;
                }

                if ($force) {
                    VirtualAccount::query()
                        ->where('user_id', $user->id)
                        ->where('gateway', $provider->name())
                        ->whereIn('status', ['active', 'pending'])
                        ->delete();
                }

                $providerStatus[$provider->name()] = $this->createAccount($user, $provider);
                $newCount = VirtualAccount::query()
                    ->where('user_id', $user->id)
                    ->whereIn('status', ['active', 'pending'])
                    ->count();
                $count = $newCount;
            }
        });

        $accounts = $this->extractAccounts($user);
        $pending = VirtualAccount::query()
            ->where('user_id', $user->id)
            ->where('status', 'pending')
            ->exists();
        // Success means at least one account the customer can pay
        // into now. A pending or blank row is not success.
        return [
            'status' => $accounts !== [],
            'pending' => $pending,
            'message' => $accounts !== []
                ? 'Your bank transfer accounts are ready.'
                : ($pending
                    ? 'Your bank transfer account is still being set up. It is not ready to receive transfers yet.'
                    : 'Bank transfer accounts are not ready yet. Please try again later or use another funding method.'),
            'accounts' => $accounts,
            'providers' => $providerStatus,
        ];
    }

    public function getAccountsForUser(User $user): Collection
    {
        return VirtualAccount::query()
            ->where('user_id', $user->id)
            ->orderByRaw("CASE status WHEN 'active' THEN 1 WHEN 'pending' THEN 2 WHEN 'failed' THEN 3 ELSE 4 END")
            ->orderBy('created_at', 'desc')
            ->get();
    }

    public function presentAccounts(User $user): array
    {
        return $this->extractAccounts($user);
    }

    private function createAccount(User $user, VirtualAccountProvider $provider): array
    {
        $audit = app(VirtualAccountAuditService::class);
        $audit->log(null, $user->id, $provider->name(), 'create_request', 'started');

        $result = $provider->create($user);
        if (!$result->ok || trim((string) $result->accountNumber) === '') {
            $message = $result->message ?: 'Your bank transfer account is not ready yet. Please try again later.';
            $audit->log(null, $user->id, $provider->name(), 'create_failed', 'failed', $message);
            return ['ok' => false, 'message' => $message];
        }
        // A blank bank name can never be presented as usable.
        if (trim((string) $result->bankName) === '' && $result->status === 'active') {
            $result->status = 'pending';
        }

        $existing = VirtualAccount::query()
            ->where('user_id', $user->id)
            ->where('gateway', $provider->name())
            ->where('account_number', $result->accountNumber)
            ->first();

        if ($existing) {
            // Persist the latest provider-reported status instead of
            // keeping whatever the row was first stored with.
            $existing->update([
                'bank_name' => $result->bankName,
                'account_name' => $result->accountName,
                'status' => $result->status ?: 'pending',
                'reference' => $result->reference ?: $existing->reference,
                'provider_customer_reference' => $result->providerCustomerReference ?: $existing->provider_customer_reference,
                'provider_account_reference' => $result->providerAccountReference ?: $existing->provider_account_reference,
                'activated_at' => $result->status === 'active' ? ($existing->activated_at ?: now()) : null,
                'last_synced_at' => now(),
            ]);
            $account = $existing;
        } else {
            try {
                $account = VirtualAccount::create([
                    'user_id' => $user->id,
                    'gateway' => $provider->name(),
                    'account_number' => $result->accountNumber,
                    'bank_name' => $result->bankName,
                    'account_name' => $result->accountName,
                    'currency' => $result->currency ?: 'NGN',
                    'status' => $result->status ?: 'pending',
                    'reference' => $result->reference,
                    'provider_customer_reference' => $result->providerCustomerReference,
                    'provider_account_reference' => $result->providerAccountReference,
                    'meta' => $result->meta,
                    'activated_at' => ($result->status === 'active') ? now() : null,
                    'last_synced_at' => now(),
                ]);
            } catch (\Throwable $e) {
                $existing = VirtualAccount::query()
                    ->where('user_id', $user->id)
                    ->where('gateway', $provider->name())
                    ->where('account_number', $result->accountNumber)
                    ->first();
                if ($existing) {
                    $account = $existing;
                } else {
                    throw $e;
                }
            }
        }

        if (!isset($account)) {
            $audit->log(null, $user->id, $provider->name(), 'create_failed', 'failed', 'Unable to persist virtual account');
            return ['ok' => false, 'message' => 'Your bank transfer account could not be saved. Please try again later.'];
        }

        $audit->log($account, $user->id, $provider->name(), 'create_success', 'succeeded', null, [
            'account_number_last4' => substr((string) $account->account_number, -4),
            'bank_name' => $account->bank_name,
            'status' => $account->status,
        ]);

        return ['ok' => true, 'status' => $account->status];
    }

    public static function isUsable(VirtualAccount $account): bool
    {
        return $account->status === 'active'
            && trim((string) $account->account_number) !== ''
            && trim((string) $account->bank_name) !== '';
    }

    public function hasPendingAccounts(User $user): bool
    {
        return VirtualAccount::query()
            ->where('user_id', $user->id)
            ->where('status', 'pending')
            ->exists();
    }

    private function extractAccounts(User $user): array
    {
        // Only accounts the customer can pay into now are presented.
        // Pending or blank accounts stay hidden until they are active
        // with an account number and a bank name.
        return $this->getAccountsForUser($user)
            ->filter(fn (VirtualAccount $a) => self::isUsable($a))
            ->map(fn (VirtualAccount $a) => [
                'gateway' => $a->gateway,
                'provider_group' => $a->gateway,
                'provider_group_label' => trim((string) $a->bank_name),
                'bank' => trim((string) $a->bank_name),
                'accountNumber' => trim((string) $a->account_number),
                'accountName' => $a->account_name,
                'status' => $a->status,
            ])
            ->values()
            ->all();
    }

    private function importLegacyBankDetails(User $user): void
    {
        $hasAny = VirtualAccount::query()->where('user_id', $user->id)->exists();
        if ($hasAny) {
            return;
        }

        $detail = BankDetail::query()->where('email', $user->email)->first();
        if (!$detail) {
            return;
        }

        $candidates = [];
        if ($detail->psb9) {
            $candidates[] = ['gateway' => 'payvessel', 'bank' => '9PSB', 'account' => (string) $detail->psb9];
        }
        if ($detail->palmpay) {
            $candidates[] = ['gateway' => 'palmpay', 'bank' => 'PalmPay', 'account' => (string) $detail->palmpay];
        }

        $monnifyBanks = [
            ['bank' => 'GTBank', 'account' => $detail->GTBank_account],
            ['bank' => 'Moniepoint', 'account' => $detail->Moniepoint_account],
            ['bank' => 'Wema', 'account' => $detail->Wema_account],
            ['bank' => 'Sterling', 'account' => $detail->Sterling_account],
        ];
        foreach ($monnifyBanks as $row) {
            if (!empty($row['account'])) {
                $candidates[] = ['gateway' => 'monnify', 'bank' => $row['bank'], 'account' => (string) $row['account']];
                break;
            }
        }

        $audit = app(VirtualAccountAuditService::class);
        $slots = self::MAX_ACCOUNTS_PER_USER;
        foreach ($candidates as $c) {
            if ($slots <= 0) {
                break;
            }

            $exists = VirtualAccount::query()
                ->where('user_id', $user->id)
                ->where('gateway', $c['gateway'])
                ->where('account_number', $c['account'])
                ->exists();
            if ($exists) {
                continue;
            }

            $va = VirtualAccount::create([
                'user_id' => $user->id,
                'gateway' => $c['gateway'],
                'account_number' => $c['account'],
                'bank_name' => $c['bank'],
                'account_name' => $detail->account_name,
                'currency' => $detail->currency_code ?: 'NGN',
                'status' => 'active',
                'activated_at' => now(),
                'last_synced_at' => now(),
                'meta' => ['source' => 'bank_details'],
            ]);

            $audit->log($va, $user->id, $va->gateway, 'import_legacy', 'succeeded', null, [
                'bank_name' => $va->bank_name,
            ]);

            $slots--;
        }
    }

    /**
     * @return array<int,VirtualAccountProvider>
     */
    private function providers(): array
    {
        return [
            app(PayvesselVirtualAccountProvider::class),
            app(MonnifyVirtualAccountProvider::class),
            app(PalmpayVirtualAccountProvider::class),
            app(PaystackVirtualAccountProvider::class),
            app(FlutterwaveVirtualAccountProvider::class),
        ];
    }
}
