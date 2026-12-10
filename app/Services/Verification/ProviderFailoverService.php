<?php

namespace App\Services\Verification;

use App\Models\ApiCenter;
use App\Models\CustomApi;
use App\Models\VerificationResult;
use App\Services\DataVerify\DataVerifyClient;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Rescues verification work when the first processing route
 * reports a failure.
 *
 * Owner ruling 2026-12-08: when the balance is low on the primary
 * route and jobs start failing, the work must automatically switch
 * to another supported provider BEFORE the customer is told it
 * failed. Submission already fails over this way; this service
 * covers the later moment where a job that was accepted is
 * reported failed at status-check time.
 *
 * Scope, deliberately:
 * - Validation and IPE clearance records routed through
 *   Robosttech are resubmitted once to DataVerify, the other
 *   supported route for those services.
 * - At most one switch per record (failover_attempted flag), so a
 *   genuinely rejected record still ends as failed, with its
 *   refund, on the second failure.
 * - Admin decisions are never overridden: this runs only on
 *   provider-reported failures, never on a manual admin rejection.
 */
class ProviderFailoverService
{
    public function tryFailover(VerificationResult $record): bool
    {
        if (!in_array($record->service_type, ['validation', 'nin_validation', 'ipe_clearance'], true)) {
            return false;
        }

        $data = is_array($record->response_data) ? $record->response_data : [];
        if ($record->isTerminal() || !empty($data['refunded'])) {
            return false;
        }
        if (!empty($data['failover_attempted'])) {
            return false;
        }

        // NB: provider_name has a display accessor that bands it for
        // non-admin requests; routing decisions need the raw value.
        $route = strtolower((string) ($record->getRawOriginal('provider_name') ?? $record->provider_name) . ' ' . (string) ($data['service_mode'] ?? ''));
        if (!str_contains($route, 'robost')) {
            return false;
        }

        $serviceTypes = in_array($record->service_type, ['validation', 'nin_validation'], true)
            ? ['validation', 'nin_validation', 'nin_verification']
            : ['ipe_clearance', 'clearance', 'clearance_request'];

        $dvProvider = CustomApi::query()
            ->whereIn('service_type', $serviceTypes)
            ->where('status', true)
            ->where(function ($q) {
                $q->where('provider_identifier', 'dataverify')
                    ->orWhere('endpoint', 'like', '%dataverify%');
            })
            ->first();

        if (!$this->hasDataVerifyCredentials($dvProvider)) {
            return false;
        }

        // Atomic claim (P2-04): two status checks racing must not
        // both resubmit and double-charge at the second provider.
        $lock = Cache::lock('failover-claim:' . $record->id, 180);
        if (!$lock->get()) {
            return false;
        }
        try {
            $claimed = DB::transaction(function () use ($record) {
                $fresh = VerificationResult::where('id', $record->id)->lockForUpdate()->first();
                $freshData = is_array($fresh?->response_data) ? $fresh->response_data : [];
                if (!$fresh || $fresh->isTerminal() || !empty($freshData['failover_attempted']) || !empty($freshData['failover_claimed_at'])) {
                    return false;
                }
                $freshData['failover_claimed_at'] = now()->toDateTimeString();
                // Stable client reference for this record across routes.
                $freshData['client_reference'] = $freshData['client_reference'] ?? $fresh->reference_id;
                $fresh->response_data = $freshData;
                $fresh->save();
                return true;
            });
            if (!$claimed) {
                return false;
            }
            $record->refresh();
            $data = is_array($record->response_data) ? $record->response_data : $data;

            $client = new DataVerifyClient($dvProvider);

            if (in_array($record->service_type, ['validation', 'nin_validation'], true)) {
                $type = (string) ($data['validation_type'] ?? $this->validationTypeFor((string) ($data['validation_reason'] ?? '')));
                $res = $client->submitNinValidation((string) $record->identifier, $type);
            } else {
                $res = $client->submitIpeClearance((string) $record->identifier);
            }

            if (!($res['ok'] ?? false)) {
                $resMessage = strtolower((string) ($res['message'] ?? ''));
                if (str_contains($resMessage, 'already') && (str_contains($resMessage, 'exist') || str_contains($resMessage, 'submitted') || str_contains($resMessage, 'processing'))) {
                    $data['failover_attempted'] = true;
                    $data['failover_already_exists'] = true;
                    $record->response_data = $data;
                    $record->status = 'waiting_for_review';
                    $record->save();
                    return true;
                }
                Log::warning('Provider failover resubmission was not accepted', [
                    'record_id' => $record->id,
                    'service_type' => $record->service_type,
                    'message' => $res['message'] ?? null,
                ]);
                return false;
            }

            $data['failover_attempted'] = true;
            $data['failover_from'] = $record->getRawOriginal('provider_name') ?? $record->provider_name;
            $data['failover_at'] = now()->toDateTimeString();
            $data['transaction_id'] = $res['transaction_id'] ?? null;
            $data['api_response'] = $res['data'] ?? [];
            $data['service_mode'] = 'DataVerify API';

            $record->provider_name = $dvProvider?->name ?: 'DataVerify';
            $record->status = 'waiting_for_review';
            $record->admin_note = $record->service_type === 'validation'
                ? 'Submitted to DataVerify validation team (processing).'
                : 'Submitted to DataVerify for clearance processing.';
            $record->response_data = $data;
            $record->save();

            Log::info('Verification record failed over to the alternate provider', [
                'record_id' => $record->id,
                'service_type' => $record->service_type,
            ]);

            return true;
        } catch (\Throwable $e) {
            Log::warning('Provider failover failed: ' . $e->getMessage(), [
                'record_id' => $record->id,
                'service_type' => $record->service_type,
            ]);
            return false;
        } finally {
            $lock->release();
        }
    }

    private function validationTypeFor(string $reason): string
    {
        return match (strtolower($reason)) {
            'sim_validation', 'sim', 'sim card', 'sim validation', 'sim card validation' => 'sim_validation',
            'bank_validation', 'bank', 'bvn', 'bvn validation', 'bank validation' => 'bank_validation',
            'modification_validation', 'modification', 'data modification', 'name modification' => 'modification_validation',
            'photographic_error', 'photo', 'photo error', 'photographic error' => 'photographic_error',
            default => 'no_record_found',
        };
    }

    private function hasDataVerifyCredentials(?CustomApi $provider): bool
    {
        if (trim((string) ($provider?->api_key ?? '')) !== '') {
            return true;
        }

        $customKey = trim((string) (CustomApi::where('provider_identifier', 'dataverify')->where('status', true)->value('api_key') ?? ''));
        if ($customKey !== '') {
            return true;
        }

        $apiCenter = ApiCenter::first();
        if (trim((string) ($apiCenter?->dataverify_api_key ?? '')) !== '') {
            return true;
        }

        return trim((string) (env('DATAVERIFY_API_KEY') ?: '')) !== '';
    }
}
