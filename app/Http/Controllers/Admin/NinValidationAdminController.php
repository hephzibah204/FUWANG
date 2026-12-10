<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\VerificationResult;
use App\Models\User;
use App\Models\ApiCenter;
use App\Models\SystemSetting;
use App\Http\Controllers\Service\VerificationController;
use App\Services\WalletService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Symfony\Component\HttpFoundation\StreamedResponse;

class NinValidationAdminController extends Controller
{
    public function index(Request $request)
    {
        $query = VerificationResult::whereIn('service_type', ['validation', 'nin_validation'])
            ->with(['user:id,fullname,email,number'])
            ->orderBy('created_at', 'desc');

        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }

        if ($request->filled('q')) {
            $q = trim((string) $request->q);
            $query->where(function ($sub) use ($q) {
                $sub->where('reference_id', 'like', '%' . $q . '%')
                    ->orWhere('identifier', 'like', '%' . $q . '%')
                    ->orWhere('response_data->nin', 'like', '%' . $q . '%')
                    ->orWhere('response_data->validation_reason', 'like', '%' . $q . '%')
                    ->orWhereHas('user', function ($uq) use ($q) {
                        $uq->where('fullname', 'like', '%' . $q . '%')
                           ->orWhere('email', 'like', '%' . $q . '%');
                    });
            });
        }

        $requests = $query->paginate(20)->withQueryString();
        $currentMode = SystemSetting::get('nin_validation_mode', 'auto');

        return view('admin.verifications.nin_validation.index', compact('requests', 'currentMode'));
    }

    /**
     * Switch Operating Mode between Manual Reporting and Robosttech API
     */
    public function updateMode(Request $request)
    {
        $request->validate([
            'mode' => 'required|string|in:manual,robosttech,dataverify,auto,api',
        ]);

        $mode = $request->mode === 'api' ? 'auto' : $request->mode;

        SystemSetting::set('nin_validation_mode', $mode, 'services');

        $label = match($mode) {
            'dataverify' => 'DataVerify API',
            'robosttech' => 'Robosttech API',
            'auto' => 'Auto (Smart Failover: DataVerify & Robosttech)',
            default => 'Manual Reporting',
        };

        return back()->with('success', "NIN Validation operating mode switched to {$label}.");
    }

    /**
     * Show detail view of a single validation request
     */
    public function show($id)
    {
        $request = VerificationResult::whereIn('service_type', ['nin_validation','validation'])->with(['user:id,fullname,email,number'])->findOrFail($id);
        return view('admin.verifications.nin_validation.show', compact('request'));
    }

    /**
     * Update validation status, admin note, or result data
     */
    public function updateStatus(Request $request, $id)
    {
        $request->validate([
            'status' => 'required|string|in:pending,waiting_for_review,successful,failed',
            'nin' => 'nullable|string|max:20',
            'admin_note' => 'nullable|string|max:1000'
        ]);

        $verification = VerificationResult::whereIn('service_type', ['nin_validation','validation'])->findOrFail($id);
        if ($verification->isTerminal() && $verification->canonical() !== $request->status) {
            return back()->with('error', 'This record is already final. Its status cannot be changed without a money reversal.');
        }
        $user = User::findOrFail($verification->user_id);
        $oldStatus = $verification->status;

        $responseData = $verification->response_data ?? [];

        if ($request->filled('nin')) {
            $ninDigits = preg_replace('/\D+/', '', (string) $request->nin);
            if (!preg_match('/^\d{11}$/', $ninDigits)) {
                return back()->with('error', 'NIN must be exactly 11 digits.');
            }
            $responseData['nin'] = $ninDigits;
        }
        if ($request->status === 'successful') {
            $evidenceNin = preg_replace('/\D+/', '', (string) ($responseData['nin'] ?? ''));
            $identifierNin = preg_replace('/\D+/', '', (string) $verification->identifier);
            if (strlen($evidenceNin) !== 11 && strlen($identifierNin) !== 11) {
                return back()->with('error', 'Cannot mark successful without the validated 11-digit NIN on record.');
            }
        }

        $verification->update([
            'status' => $request->status,
            'admin_note' => $request->admin_note,
            'response_data' => $responseData,
        ]);

        // Handle failure and refund
        $refundFailed = false;
        if ($request->status === 'failed' && $oldStatus !== 'failed') {
            $price = (float) ($responseData['amount_paid'] 
                ?? \App\Models\VerificationPrice::first()->validation_price 
                ?? 700);
            $wallet = app(WalletService::class);
            $ref = $wallet->refundForVerification(
                $user,
                $price,
                'NIN Validation Rejected: ' . ($request->admin_note ?: 'Request unsuccessful'),
                $verification
            );
            if ($ref) {
                $responseData['refunded'] = true;
                $responseData['refunded_amount'] = $price;
                $responseData['refunded_at'] = now()->toDateTimeString();
                $verification->response_data = $responseData;
                $verification->save();
            } else {
                $refundFailed = true;
            }
        }

        $redirect = back()->with('success', 'NIN Validation status updated to ' . ucfirst($request->status));
        if ($refundFailed) {
            $redirect->with('error', 'Status updated, but the refund could NOT be applied: the original wallet debit could not be matched. Do not tell the customer they were refunded. Escalate this record.');
        }

        return $redirect;
    }

    /**
     * Bulk Download all/filtered NIN Validation Requests as CSV
     */
    public function exportCsv(Request $request): StreamedResponse
    {
        $query = VerificationResult::whereIn('service_type', ['validation', 'nin_validation'])
            ->with(['user:id,fullname,email,number'])
            ->orderBy('created_at', 'desc');

        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }

        if ($request->filled('q')) {
            $q = trim((string) $request->q);
            $query->where(function ($sub) use ($q) {
                $sub->where('reference_id', 'like', '%' . $q . '%')
                    ->orWhere('identifier', 'like', '%' . $q . '%')
                    ->orWhere('response_data->nin', 'like', '%' . $q . '%')
                    ->orWhere('response_data->validation_reason', 'like', '%' . $q . '%')
                    ->orWhereHas('user', function ($uq) use ($q) {
                        $uq->where('fullname', 'like', '%' . $q . '%')
                           ->orWhere('email', 'like', '%' . $q . '%');
                    });
            });
        }

        $filename = 'nin_validation_requests_' . date('Y-m-d_His') . '.csv';

        return response()->streamDownload(function () use ($query) {
            $handle = fopen('php://output', 'w');

            // Header Row
            fputcsv($handle, [
                'ID',
                'Reference ID',
                'Engine',
                'NIN / Identifier',
                'Reason / Category',
                'Status',
                'Admin Note',
                'Applicant Name',
                'Applicant Email',
                'Applicant Phone',
                'Amount Paid',
                'Submitted At'
            ]);

            $query->chunk(100, function ($rows) use ($handle) {
                foreach ($rows as $row) {
                    $d = $row->response_data ?? [];
                    fputcsv($handle, [
                        $row->id,
                        $row->reference_id ?? '',
                        $row->provider_name ?? 'ADMIN_MANUAL',
                        $row->identifier,
                        $d['validation_reason'] ?? ($d['category'] ?? 'NIN Validation'),
                        $row->status,
                        $row->admin_note ?? '',
                        $row->user->fullname ?? ($d['user_name'] ?? 'N/A'),
                        $row->user->email ?? ($d['user_email'] ?? 'N/A'),
                        $row->user->phone ?? ($d['user_phone'] ?? 'N/A'),
                        $d['amount_paid'] ?? 700,
                        $row->created_at->format('Y-m-d H:i:s'),
                    ]);
                }
            });

            fclose($handle);
        }, $filename, [
            'Content-Type' => 'text/csv',
            'Content-Disposition' => "attachment; filename=\"{$filename}\"",
        ]);
    }

    /**
     * Bulk Upload NIN Validation Results CSV
     */
    public function importCsv(Request $request)
    {
        $request->validate([
            'file' => 'required|file|mimes:csv,txt|max:5120',
        ]);

        $file = $request->file('file');
        $handle = fopen($file->getRealPath(), 'r');

        if (!$handle) {
            return back()->with('error', 'Unable to open uploaded CSV file.');
        }

        $headers = fgetcsv($handle);
        if (!$headers) {
            fclose($handle);
            return back()->with('error', 'The uploaded file appears to be empty.');
        }

        $headers = array_map(fn($h) => strtolower(trim((string) $h)), $headers);

        $refIdx = array_search('reference id', $headers);
        if ($refIdx === false) $refIdx = array_search('reference', $headers);
        if ($refIdx === false) $refIdx = array_search('ref', $headers);

        $ninIdx = array_search('nin / identifier', $headers);
        if ($ninIdx === false) $ninIdx = array_search('nin', $headers);
        if ($ninIdx === false) $ninIdx = array_search('identifier', $headers);

        $statusIdx = array_search('status', $headers);
        $noteIdx   = array_search('admin note', $headers);
        if ($noteIdx === false) $noteIdx = array_search('note', $headers);
        if ($noteIdx === false) $noteIdx = array_search('remarks', $headers);

        if ($statusIdx === false || ($refIdx === false && $ninIdx === false)) {
            fclose($handle);
            return back()->with('error', 'Invalid CSV format. Header must contain at least "Reference ID" (or "NIN") and "Status".');
        }

        $processed = 0;
        $failedCount = 0;
        $successCount = 0;
        $refundCount = 0;
        $wallet = app(WalletService::class);

        while (($row = fgetcsv($handle)) !== false) {
            if (empty(array_filter($row))) continue;

            $reference = $refIdx !== false ? trim((string) ($row[$refIdx] ?? '')) : '';
            $nin = $ninIdx !== false ? trim((string) ($row[$ninIdx] ?? '')) : '';
            $statusRaw = trim((string) ($row[$statusIdx] ?? ''));
            $adminNote = $noteIdx !== false ? trim((string) ($row[$noteIdx] ?? '')) : null;

            $normStatus = strtolower($statusRaw);
            $finalStatus = match($normStatus) {
                'successful', 'success', 'cleared', 'completed', 'valid', 'validated', 'passed' => 'successful',
                'failed', 'fail', 'rejected', 'reject', 'invalid' => 'failed',
                'waiting_for_review', 'under review', 'review', 'in_progress', 'pending' => 'waiting_for_review',
                default => null,
            };

            if (!$finalStatus) continue;

            $query = VerificationResult::whereIn('service_type', ['validation', 'nin_validation']);
            if (!empty($reference)) {
                $query->where('reference_id', $reference);
            } elseif (!empty($nin)) {
                $query->where(function($q) use ($nin) {
                    $q->where('identifier', $nin)
                      ->orWhere('response_data->nin', $nin);
                });
            } else {
                continue;
            }

            $record = $query->first();
            if (!$record) continue;

            $oldStatus = $record->status;
            $d = $record->response_data ?? [];

            if ($finalStatus === 'successful') {
                $evidenceNin = preg_replace('/\D+/', '', (string) ($d['nin'] ?? ''));
                $identifierNin = preg_replace('/\D+/', '', (string) $record->identifier);
                $rowNin = preg_replace('/\D+/', '', $nin);
                if (strlen($evidenceNin) !== 11 && strlen($identifierNin) !== 11 && strlen($rowNin) !== 11) {
                    continue;
                }
                if (strlen($rowNin) === 11) {
                    $d['nin'] = $rowNin;
                }
            }

            $record->status = $finalStatus;
            if ($adminNote) {
                $record->admin_note = $adminNote;
            }

            // Refund if transitioned to failed
            if ($finalStatus === 'failed' && $oldStatus !== 'failed') {
                $user = User::find($record->user_id);
                if ($user) {
                    $price = (float) ($d['amount_paid'] 
                        ?? \App\Models\VerificationPrice::first()->validation_price 
                        ?? 700);
                    $ref = $wallet->refundForVerification(
                        $user,
                        $price,
                        'NIN Validation Rejected (Bulk Update): ' . ($adminNote ?: 'Request unsuccessful'),
                        $record
                    );
                    if ($ref) {
                        $d['refunded'] = true;
                        $d['refunded_amount'] = $price;
                        $d['refunded_at'] = now()->toDateTimeString();
                        $refundCount++;
                    }
                }
            }

            $record->response_data = $d;
            $record->save();

            $processed++;
            if ($finalStatus === 'successful') $successCount++;
            if ($finalStatus === 'failed') $failedCount++;
        }

        fclose($handle);

        return back()->with('success', "Bulk update complete! Processed: {$processed} records. Successful: {$successCount}, Failed: {$failedCount} (Refunded: {$refundCount}).");
    }

    /**
     * Manually sync a validation request from Provider API (Robosttech or DataVerify)
     */
    public function syncRobosttech($id)
    {
        $verification = VerificationResult::whereIn('service_type', ['nin_validation','validation'])->findOrFail($id);
        if ($verification->isTerminal()) {
            return back()->with('error', 'This record is already final and cannot be re-polled.');
        }
        $providerName = strtolower((string) ($verification->provider_name ?? ''));
        $responseData = $verification->response_data ?? [];
        $currentMode = SystemSetting::get('nin_validation_mode', 'auto');

        $controller = new VerificationController();
        $dvProvider = \App\Models\CustomApi::where('provider_identifier', 'dataverify')->where('status', true)->first();
        $hasDv = $controller->hasDataVerifyCredentials($dvProvider);
        $hasRobost = $controller->hasRobosttechCredentials();

        $isDv = str_contains($providerName, 'dataverify');

        // If provider is DataVerify or system is in Auto/DataVerify mode
        if ($isDv && $hasDv) {
            try {
                $dvClient = new \App\Services\DataVerify\DataVerifyClient($dvProvider);
                $nin = $verification->identifier ?: ($responseData['nin'] ?? null);
                $txId = $responseData['transaction_id'] ?? $responseData['api_response']['transaction_id'] ?? null;

                $statusRes = $dvClient->checkNinValidationStatus((string) $nin, $txId);
                $responseData['dataverify_sync'] = $statusRes['data'] ?? [];

                if ($statusRes['status'] === 'successful') {
                    $verification->status = 'successful';
                    $verification->admin_note = $statusRes['message'] ?: 'Validated via DataVerify API sync.';
                } elseif ($statusRes['status'] === 'failed') {
                    $verification->status = 'failed';
                    $verification->admin_note = $statusRes['error_detail'] ?: $statusRes['message'] ?: 'Rejected via DataVerify API sync.';
                    if (empty($responseData['refunded'])) {
                        $user = User::find($verification->user_id);
                        if ($user) {
                            $refundAmount = (float) ($responseData['amount_paid'] ?? \App\Models\VerificationPrice::first()->validation_price ?? 700);
                            $wallet = app(WalletService::class);
                            $ref = $wallet->refundForVerification(
                                $user,
                                $refundAmount,
                                'NIN Validation Rejected (DataVerify Sync): ' . $verification->admin_note,
                                $verification
                            );
                            if ($ref) {
                                $responseData['refunded'] = true;
                                $responseData['refunded_amount'] = $refundAmount;
                                $responseData['refunded_at'] = now()->toDateTimeString();
                            }
                        }
                    }
                }

                $verification->response_data = $responseData;
                $verification->save();

                return back()->with('success', 'DataVerify API sync completed. Current Status: ' . ucfirst($verification->status));
            } catch (\Throwable $e) {
                if (!$hasRobost) {
                    return back()->with('error', 'DataVerify sync failed: ' . $e->getMessage());
                }
            }
        }

        // Otherwise sync with Robosttech
        $robostProvider = \App\Models\CustomApi::where('provider_identifier', 'robosttech')->where('status', true)->first();
        $apiCenter = ApiCenter::first();
        $robostKey = $controller->getRobosttechApiKey($robostProvider);

        if ($robostKey === '') {
            return back()->with('error', 'This provider is not configured. Add its API key in admin settings before syncing.');
        }

        $endpoint = $controller->resolveRobostEndpoint(
            (string) ($apiCenter?->robosttech_endpoint_validation ?: $robostProvider?->endpoint ?: 'https://robosttech.com/api'),
            'validation_status'
        );

        try {
            $ninToQuery = $verification->identifier ?: ($responseData['nin'] ?? '');
            // Strictly follow Robosttech validation_status documentation: payload {"nin": "..."}
            $response = Http::timeout(30)->withHeaders([
                'api-key' => $robostKey,
                'Accept' => 'application/json',
                'Content-Type' => 'application/json'
            ])->post($endpoint, [
                'nin' => $ninToQuery,
            ]);

            if ($response->successful()) {
                $data = $response->json();
                $responseData['robosttech_sync'] = $data;

                $apiStatus = strtolower((string) ($data['status'] ?? $data['data']['status'] ?? ''));
                $isSuccess = is_array($data) && \App\Services\Verification\EvidenceGate::classifyJob($data) === 'successful';
                $isInProgress = ($data['in-progress'] ?? $data['in_progress'] ?? false) === true || in_array($apiStatus, ['sent', 'uploaded', 'pending', 'processing']);
                $isFailed = ($data['success'] ?? true) === false && !$isInProgress && in_array($apiStatus, ['failed', 'rejected', 'error', 'invalid', 'false', '0']);

                if ($isSuccess) {
                    $verification->status = 'successful';
                    $verification->admin_note = $data['message'] ?? 'Validated via Robosttech API sync.';
                } elseif ($isFailed) {
                    $verification->admin_note = $data['message'] ?? 'Rejected via Robosttech API sync.';
                    if (app(\App\Services\Verification\ProviderFailoverService::class)->tryFailover($verification)) {
                        $verification->refresh();
                        $responseData = $verification->response_data ?? [];
                    } elseif (empty($responseData['refunded'])) {
                        $verification->status = 'failed';
                        $user = User::find($verification->user_id);
                        if ($user) {
                            $refundAmount = (float) ($responseData['amount_paid'] ?? \App\Models\VerificationPrice::first()->validation_price ?? 700);
                            $wallet = app(WalletService::class);
                            $ref = $wallet->refundForVerification(
                                $user,
                                $refundAmount,
                                'NIN Validation Rejected (API Sync): ' . $verification->admin_note,
                                $verification
                            );
                            if ($ref) {
                                $responseData['refunded'] = true;
                                $responseData['refunded_amount'] = $refundAmount;
                                $responseData['refunded_at'] = now()->toDateTimeString();
                            }
                        }
                    }
                }

                $verification->response_data = $responseData;
                $verification->save();

                return back()->with('success', 'Robosttech API sync completed. Current Status: ' . ucfirst($verification->status));
            }

            // Fallback to DataVerify if Robosttech returned error
            if ($hasDv) {
                try {
                    $dvClient = new \App\Services\DataVerify\DataVerifyClient($dvProvider);
                    $nin = $verification->identifier ?: ($responseData['nin'] ?? null);
                    $txId = $responseData['transaction_id'] ?? $responseData['api_response']['transaction_id'] ?? null;
                    $statusRes = $dvClient->checkNinValidationStatus((string) $nin, $txId);
                    if ($statusRes['status'] === 'successful') {
                        $verification->status = 'successful';
                        $verification->admin_note = $statusRes['message'] ?: 'Validated via DataVerify API sync fallback.';
                        $responseData['dataverify_sync'] = $statusRes['data'] ?? [];
                        $verification->response_data = $responseData;
                        $verification->save();
                        return back()->with('success', 'DataVerify API fallback sync completed. Current Status: ' . ucfirst($verification->status));
                    }
                } catch (\Throwable $ignore) {}
            }

            return back()->with('error', 'Robosttech API returned error (HTTP ' . $response->status() . '): ' . ($response->json()['message'] ?? 'Unknown response'));
        } catch (\Throwable $e) {
            // Fallback to DataVerify if connection to Robosttech failed
            if ($hasDv) {
                try {
                    $dvClient = new \App\Services\DataVerify\DataVerifyClient($dvProvider);
                    $nin = $verification->identifier ?: ($responseData['nin'] ?? null);
                    $txId = $responseData['transaction_id'] ?? $responseData['api_response']['transaction_id'] ?? null;
                    $statusRes = $dvClient->checkNinValidationStatus((string) $nin, $txId);
                    if ($statusRes['status'] === 'successful') {
                        $verification->status = 'successful';
                        $verification->admin_note = $statusRes['message'] ?: 'Validated via DataVerify API sync fallback.';
                        $responseData['dataverify_sync'] = $statusRes['data'] ?? [];
                        $verification->response_data = $responseData;
                        $verification->save();
                        return back()->with('success', 'DataVerify API fallback sync completed. Current Status: ' . ucfirst($verification->status));
                    }
                } catch (\Throwable $ignore) {}
            }
            return back()->with('error', 'Sync failed: ' . $e->getMessage());
        }
    }
}
