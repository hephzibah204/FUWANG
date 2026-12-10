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

class IpeClearanceAdminController extends Controller
{
    public function index(Request $request)
    {
        $query = VerificationResult::whereIn('service_type', ['ipe_clearance', 'clearance', 'clearance_request'])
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
                    ->orWhere('response_data->new_tracking_id', 'like', '%' . $q . '%')
                    ->orWhereHas('user', function ($uq) use ($q) {
                        $uq->where('fullname', 'like', '%' . $q . '%')
                           ->orWhere('email', 'like', '%' . $q . '%');
                    });
            });
        }

        $requests = $query->paginate(20)->withQueryString();
        $currentMode = SystemSetting::get('ipe_clearance_mode', 'robosttech');

        return view('admin.verifications.ipe_clearance.index', compact('requests', 'currentMode'));
    }

    /**
     * Switch Operating Mode between Manual Reporting, DataVerify API, and Robosttech API
     */
    public function updateMode(Request $request)
    {
        $request->validate([
            'mode' => 'required|string|in:manual,robosttech,dataverify,auto,api',
        ]);

        $mode = $request->mode === 'api' ? 'auto' : $request->mode;

        SystemSetting::set('ipe_clearance_mode', $mode, 'services');

        $label = match($mode) {
            'robosttech' => 'Robosttech API',
            'dataverify' => 'DataVerify API',
            'auto' => 'Auto (Smart Failover: DataVerify & Robosttech)',
            default => 'Manual Reporting'
        };

        return back()->with('success', "IPE Clearance operating mode switched to {$label}.");
    }

    /**
     * Manually sync a request status from Provider API (DataVerify or Robosttech)
     */
    public function syncRobosttech($id)
    {
        $verification = VerificationResult::whereIn('service_type', ['ipe_clearance','clearance','clearance_request'])->findOrFail($id);
        if ($verification->isTerminal()) {
            return back()->with('error', 'This record is already final and cannot be re-polled.');
        }
        $providerLower = strtolower((string) ($verification->provider_name ?? ''));
        $exData = $verification->response_data ?? [];
        $currentMode = SystemSetting::get('ipe_clearance_mode', 'auto');

        $controller = new VerificationController();
        $dvProvider = \App\Models\CustomApi::where('provider_identifier', 'dataverify')->where('status', true)->first();
        $hasDv = $controller->hasDataVerifyCredentials($dvProvider);
        $hasRobost = $controller->hasRobosttechCredentials();

        $isDv = str_contains($providerLower, 'dataverify');

        // Handle DataVerify Provider first if indicated or if Robosttech is unavailable
        if ($isDv && $hasDv) {
            try {
                $dvClient = new \App\Services\DataVerify\DataVerifyClient($dvProvider);
                $txId = $exData['transaction_id'] ?? null;
                $dvRes = $dvClient->checkIpeClearanceStatus($verification->identifier, $txId);

                if ($dvRes['ok'] ?? false) {
                    $responseData = $exData;
                    $responseData['dataverify_sync'] = $dvRes['data'] ?? [];
                    $newTid = \App\Models\VerificationResult::extractNewTrackingId($dvRes['data'] ?? [], $verification->identifier)
                        ?: ($dvRes['new_tracking_id'] ?? null);

                    if ($dvRes['status'] === 'successful') {
                        $verification->status = 'successful';
                        if ($newTid) {
                            $responseData['new_tracking_id'] = $newTid;
                        }
                        if (!empty($dvRes['new_nin'])) {
                            $responseData['new_nin'] = $dvRes['new_nin'];
                        }
                        $verification->admin_note = $dvRes['message'] ?? 'Cleared via DataVerify sync.';
                    } elseif ($dvRes['status'] === 'failed') {
                        $verification->status = 'failed';
                        $verification->admin_note = $dvRes['message'] ?? 'Rejected via DataVerify sync.';
                        if (empty($responseData['refunded'])) {
                            $user = User::find($verification->user_id);
                            if ($user) {
                                $refundAmount = (float) ($responseData['amount_paid'] ?? \App\Models\VerificationPrice::first()->ipe_clearance_price ?? 700);
                                $wallet = app(WalletService::class);
                                $ref = $wallet->refundForVerification(
                                    $user,
                                    $refundAmount,
                                    'IPE Clearance Rejected (DataVerify Sync): ' . $verification->admin_note,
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
                }
            } catch (\Throwable $e) {
                if (!$hasRobost) {
                    return back()->with('error', 'DataVerify sync failed: ' . $e->getMessage());
                }
            }
        }

        // Handle Robosttech Provider
        $apiCenter = ApiCenter::first();
        $customRobost = \App\Models\CustomApi::where('provider_identifier', 'robosttech')->where('status', true)->first();
        $apiKey = $controller->getRobosttechApiKey($customRobost);

        if ($apiKey === '') {
            return back()->with('error', 'This provider is not configured. Add its API key in admin settings before syncing.');
        }

        $endpoint = $controller->resolveRobostEndpoint(
            (string) ($apiCenter?->robosttech_endpoint_clearance_status ?: $customRobost?->endpoint ?: 'https://robosttech.com/api'),
            'clearance_status'
        );

        try {
            // Strictly follow Robosttech clearance_status API documentation: payload {"tracking_id": "..."}
            $response = Http::timeout(30)->withHeaders([
                'api-key' => $apiKey,
                'Accept' => 'application/json',
                'Content-Type' => 'application/json'
            ])->post($endpoint, [
                'tracking_id' => $verification->identifier,
            ]);

            if ($response->successful()) {
                $data = $response->json();
                $responseData = $verification->response_data ?? [];
                $responseData['robosttech_sync'] = $data;

                $apiStatus = strtolower((string) ($data['status'] ?? $data['data']['status'] ?? ''));
                $newTid = \App\Models\VerificationResult::extractNewTrackingId($data, $verification->identifier);

                // Cleared means a NEW tracking ID was issued; a bare
                // status:true is only a successful API call.
                if (!empty($newTid)) {
                    $verification->status = 'successful';
                    $responseData['new_tracking_id'] = $newTid;
                    $verification->admin_note = $data['message'] ?? 'Cleared via Robosttech API sync.';
                } elseif (in_array($apiStatus, ['failed', 'rejected'])) {
                    $verification->admin_note = $data['message'] ?? 'Rejected via Robosttech API sync.';
                    if (app(\App\Services\Verification\ProviderFailoverService::class)->tryFailover($verification)) {
                        $verification->refresh();
                        $responseData = $verification->response_data ?? [];
                    } elseif (empty($responseData['refunded'])) {
                        $verification->status = 'failed';
                        $user = User::find($verification->user_id);
                        if ($user) {
                            $refundAmount = (float) ($responseData['amount_paid'] ?? \App\Models\VerificationPrice::first()->ipe_clearance_price ?? 700);
                            $wallet = app(WalletService::class);
                            $ref = $wallet->refundForVerification(
                                $user,
                                $refundAmount,
                                'IPE Clearance Rejected (API Sync): ' . $verification->admin_note,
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

            // If Robosttech fails and DataVerify hasn't been tried yet, try DataVerify as fallback
            if ($hasDv) {
                try {
                    $dvClient = new \App\Services\DataVerify\DataVerifyClient($dvProvider);
                    $txId = $exData['transaction_id'] ?? null;
                    $dvRes = $dvClient->checkIpeClearanceStatus($verification->identifier, $txId);
                    if ($dvRes['ok'] ?? false) {
                        $responseData = $exData;
                        $responseData['dataverify_sync'] = $dvRes['data'] ?? [];
                        if ($dvRes['status'] === 'successful') {
                            $verification->status = 'successful';
                            $newTid = \App\Models\VerificationResult::extractNewTrackingId($dvRes['data'] ?? [], $verification->identifier) ?: ($dvRes['new_tracking_id'] ?? null);
                            if ($newTid) $responseData['new_tracking_id'] = $newTid;
                            $verification->admin_note = $dvRes['message'] ?? 'Cleared via DataVerify sync fallback.';
                            $verification->response_data = $responseData;
                            $verification->save();
                            return back()->with('success', 'DataVerify API fallback sync completed. Current Status: ' . ucfirst($verification->status));
                        }
                    }
                } catch (\Throwable $ignore) {}
            }

            return back()->with('error', 'Robosttech API returned error (HTTP ' . $response->status() . '): ' . ($response->json()['message'] ?? 'Unknown response'));
        } catch (\Throwable $e) {
            if ($hasDv) {
                try {
                    $dvClient = new \App\Services\DataVerify\DataVerifyClient($dvProvider);
                    $txId = $exData['transaction_id'] ?? null;
                    $dvRes = $dvClient->checkIpeClearanceStatus($verification->identifier, $txId);
                    if ($dvRes['ok'] ?? false) {
                        $responseData = $exData;
                        $responseData['dataverify_sync'] = $dvRes['data'] ?? [];
                        if ($dvRes['status'] === 'successful') {
                            $verification->status = 'successful';
                            $newTid = \App\Models\VerificationResult::extractNewTrackingId($dvRes['data'] ?? [], $verification->identifier) ?: ($dvRes['new_tracking_id'] ?? null);
                            if ($newTid) $responseData['new_tracking_id'] = $newTid;
                            $verification->admin_note = $dvRes['message'] ?? 'Cleared via DataVerify sync fallback.';
                            $verification->response_data = $responseData;
                            $verification->save();
                            return back()->with('success', 'DataVerify API fallback sync completed. Current Status: ' . ucfirst($verification->status));
                        }
                    }
                } catch (\Throwable $ignore) {}
            }
            return back()->with('error', 'Sync failed: ' . $e->getMessage());
        }
    }

    public function show($id)
    {
        $request = VerificationResult::whereIn('service_type', ['ipe_clearance','clearance','clearance_request'])->with(['user:id,fullname,email,number'])->findOrFail($id);
        return view('admin.verifications.ipe_clearance.show', compact('request'));
    }

    public function updateStatus(Request $request, $id)
    {
        $request->validate([
            'status' => 'required|string|in:pending,waiting_for_review,successful,failed',
            'new_tracking_id' => 'nullable|string|max:120',
            'nin' => 'nullable|string|max:20',
            'admin_note' => 'nullable|string|max:1000'
        ]);

        $verification = VerificationResult::whereIn('service_type', ['ipe_clearance','clearance','clearance_request'])->findOrFail($id);
        if ($verification->isTerminal() && $verification->canonical() !== $request->status) {
            return back()->with('error', 'This record is already final. Its status cannot be changed without a money reversal.');
        }
        $user = User::findOrFail($verification->user_id);
        $oldStatus = $verification->status;

        $responseData = $verification->response_data ?? [];

        if ($request->status === 'successful') {
            $newTid = $request->filled('new_tracking_id')
                ? trim((string) $request->new_tracking_id)
                : trim((string) ($responseData['new_tracking_id'] ?? ''));
            // P1-24: cleared means a NEW tracking ID was issued.
            // Same ID, or none, cannot be marked successful.
            if ($newTid === '' || strtoupper($newTid) === strtoupper(trim((string) $verification->identifier))
                || !preg_match('/^[A-Za-z0-9\-]{8,30}$/', $newTid)) {
                return back()->with('error', 'Cannot mark successful without a new tracking ID different from the submitted one.');
            }
            $responseData['new_tracking_id'] = $newTid;
        }
        if ($request->filled('nin') && !preg_match('/^\d{11}$/', preg_replace('/\D+/', '', (string) $request->nin))) {
            return back()->with('error', 'NIN must be exactly 11 digits.');
        }

        if ($request->filled('nin')) {
            $responseData['nin'] = trim((string) $request->nin);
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
                ?? \App\Models\VerificationPrice::first()->ipe_clearance_price 
                ?? 700);
            $wallet = app(WalletService::class);
            $refundFailed = !$wallet->refundForVerification(
                $user,
                $price,
                'IPE Clearance Rejected: ' . ($request->admin_note ?: 'Request unsuccessful'),
                $verification
            );
        }

        $redirect = back()->with('success', 'IPE Clearance status updated to ' . ucfirst($request->status));
        if ($refundFailed) {
            $redirect->with('error', 'Status updated, but the refund could NOT be applied: the original wallet debit could not be matched. Do not tell the customer they were refunded. Escalate this record.');
        }

        return $redirect;
    }

    /**
     * Bulk Download all/filtered IPE Clearance Requests as CSV
     */
    public function exportCsv(Request $request): StreamedResponse
    {
        $query = VerificationResult::whereIn('service_type', ['ipe_clearance', 'clearance', 'clearance_request'])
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
                    ->orWhere('response_data->new_tracking_id', 'like', '%' . $q . '%')
                    ->orWhereHas('user', function ($uq) use ($q) {
                        $uq->where('fullname', 'like', '%' . $q . '%')
                           ->orWhere('email', 'like', '%' . $q . '%');
                    });
            });
        }

        $filename = 'ipe_clearance_requests_' . date('Y-m-d_His') . '.csv';

        return response()->streamDownload(function () use ($query) {
            $handle = fopen('php://output', 'w');

            // Header Row
            fputcsv($handle, [
                'ID',
                'Reference ID',
                'Tracking ID',
                'NIN',
                'Category',
                'Status',
                'New Tracking ID',
                'Admin Note',
                'Applicant Name',
                'Applicant Email',
                'Applicant Phone',
                'Amount Paid',
                'Submitted At',
            ]);

            $query->chunk(200, function ($records) use ($handle) {
                foreach ($records as $r) {
                    $d = $r->response_data ?? [];
                    fputcsv($handle, [
                        $r->id,
                        $r->reference_id,
                        $r->identifier,
                        $d['nin'] ?? '',
                        $d['category'] ?? 'Improcessing Error',
                        $r->status,
                        $d['new_tracking_id'] ?? '',
                        $r->admin_note ?? '',
                        $r->user->fullname ?? ($d['user_name'] ?? 'N/A'),
                        $r->user->email ?? ($d['user_email'] ?? 'N/A'),
                        $r->user->phone ?? ($d['user_phone'] ?? 'N/A'),
                        $d['amount_paid'] ?? 700,
                        $r->created_at->format('Y-m-d H:i:s'),
                    ]);
                }
            });

            fclose($handle);
        }, $filename, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Cache-Control' => 'no-store, no-cache',
        ]);
    }

    /**
     * Bulk Upload IPE Clearance Results CSV
     */
    public function importCsv(Request $request)
    {
        $request->validate([
            'file' => 'required|file|mimes:csv,txt|max:5120',
        ]);

        $file = $request->file('file');
        $handle = fopen($file->getRealPath(), 'r');
        if (!$handle) {
            return back()->with('error', 'Unable to read the uploaded CSV file.');
        }

        $headers = fgetcsv($handle);
        if (!$headers) {
            fclose($handle);
            return back()->with('error', 'The uploaded file is empty.');
        }

        // Clean headers: lowercase and trim
        $headerMap = [];
        foreach ($headers as $index => $col) {
            $headerMap[strtolower(trim($col))] = $index;
        }

        // Identify key columns
        $refCol = $headerMap['reference id'] ?? $headerMap['reference'] ?? $headerMap['reference_id'] ?? null;
        $trackingCol = $headerMap['tracking id'] ?? $headerMap['tracking_id'] ?? $headerMap['identifier'] ?? null;
        $idCol = $headerMap['id'] ?? null;
        $statusCol = $headerMap['status'] ?? null;
        $newTrackingCol = $headerMap['new tracking id'] ?? $headerMap['new_tracking_id'] ?? $headerMap['new tracking'] ?? null;
        $ninCol = $headerMap['nin'] ?? null;
        $noteCol = $headerMap['admin note'] ?? $headerMap['admin_note'] ?? $headerMap['remarks'] ?? $headerMap['note'] ?? null;

        if ($refCol === null && $trackingCol === null && $idCol === null) {
            fclose($handle);
            return back()->with('error', 'CSV must contain at least "Reference ID", "Tracking ID", or "ID" column.');
        }

        $processed = 0;
        $updated = 0;
        $refunded = 0;
        $refundFailures = 0;
        $errors = 0;

        $wallet = app(WalletService::class);

        while (($row = fgetcsv($handle)) !== false) {
            if (empty(array_filter($row))) {
                continue;
            }
            $processed++;

            $query = VerificationResult::whereIn('service_type', ['ipe_clearance', 'clearance', 'clearance_request']);

            $record = null;
            if ($idCol !== null && !empty($row[$idCol])) {
                $record = (clone $query)->find(trim($row[$idCol]));
            }
            if (!$record && $refCol !== null && !empty($row[$refCol])) {
                $record = (clone $query)->where('reference_id', trim($row[$refCol]))->first();
            }
            if (!$record && $trackingCol !== null && !empty($row[$trackingCol])) {
                $record = (clone $query)->where('identifier', trim($row[$trackingCol]))->first();
            }

            if (!$record) {
                $errors++;
                continue;
            }

            $rawStatus = $statusCol !== null ? strtolower(trim($row[$statusCol])) : '';
            $status = null;
            if (in_array($rawStatus, ['successful', 'cleared', 'success', 'passed', 'ready'])) {
                $status = 'successful';
            } elseif (in_array($rawStatus, ['failed', 'rejected', 'fail', 'error'])) {
                $status = 'failed';
            } elseif (in_array($rawStatus, ['pending', 'waiting_for_review', 'under_review', 'review'])) {
                $status = 'waiting_for_review';
            }

            $resp = $record->response_data ?? [];

            $rowNewTid = $newTrackingCol !== null ? trim((string) ($row[$newTrackingCol] ?? '')) : '';
            $rowNin = $ninCol !== null ? trim((string) ($row[$ninCol] ?? '')) : '';
            if ($rowNin !== '' && !preg_match('/^\d{11}$/', preg_replace('/\D+/', '', $rowNin))) {
                $errors++;
                continue;
            }
            if ($status === 'successful') {
                $evidenceTid = $rowNewTid !== '' ? $rowNewTid : trim((string) ($resp['new_tracking_id'] ?? ''));
                if ($evidenceTid === '' || strtoupper($evidenceTid) === strtoupper(trim((string) $record->identifier))
                    || !preg_match('/^[A-Za-z0-9\-]{8,30}$/', $evidenceTid)) {
                    // Ready/passed without a new tracking ID is
                    // not clearance. Row rejected, record untouched.
                    $errors++;
                    continue;
                }
                $resp['new_tracking_id'] = $evidenceTid;
            } elseif ($rowNewTid !== '' && strtoupper($rowNewTid) !== strtoupper(trim((string) $record->identifier))) {
                $resp['new_tracking_id'] = $rowNewTid;
            }
            if ($rowNin !== '') {
                $resp['nin'] = preg_replace('/\D+/', '', $rowNin);
            }

            $adminNote = $noteCol !== null ? trim($row[$noteCol]) : null;
            $oldStatus = $record->status;

            $updateData = ['response_data' => $resp];
            if ($status !== null) {
                $updateData['status'] = $status;
            }
            if ($adminNote !== null && $adminNote !== '') {
                $updateData['admin_note'] = $adminNote;
            }

            $record->update($updateData);
            $updated++;

            // Refund when marked failed, including retry of a
            // previously failed record whose refund never posted.
            // Count only verified credits (P1-16).
            if ($status === 'failed' && $record->user_id && empty($resp['refunded'])) {
                $user = User::find($record->user_id);
                if ($user) {
                    $refundAmount = (float) ($resp['amount_paid']
                        ?? \App\Models\VerificationPrice::first()?->ipe_clearance_price
                        ?? 700);
                    if ($wallet->refundForVerification(
                        $user,
                        $refundAmount,
                        'IPE Clearance Rejected (Bulk Update): ' . ($adminNote ?: 'Request unsuccessful'),
                        $record
                    )) {
                        $refunded++;
                        $resp['refunded'] = true;
                        $resp['refunded_amount'] = $refundAmount;
                        $record->response_data = $resp;
                        $record->save();
                    } else {
                        $refundFailures++;
                    }
                }
            }
        }

        fclose($handle);

        $msg = "Bulk upload completed. Processed: {$processed}, Updated: {$updated}";
        if ($refunded > 0) {
            $msg .= ", Auto-refunded failed: {$refunded}";
        }
        if (($refundFailures ?? 0) > 0) {
            $msg .= ", Refunds that did not post: {$refundFailures} (admins alerted, re-upload the row to retry)";
        }
        if ($errors > 0) {
            $msg .= ", Rejected/unmatched rows: {$errors} (successful rows need a new tracking ID different from the submitted one)";
        }

        return back()->with('success', $msg);
    }
}
