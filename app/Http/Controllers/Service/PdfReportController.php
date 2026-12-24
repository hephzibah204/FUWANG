<?php

namespace App\Http\Controllers\Service;

use App\Http\Controllers\Controller;
use App\Models\VerificationResult;
use App\Models\ApiCenter;
use App\Models\ApiToken;
use App\Models\CustomApi;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

class PdfReportController extends Controller
{
    /** In-memory scrub before a customer report renders. Never saved. */
    private function scrubForCustomer(VerificationResult $result): VerificationResult
    {
        $blocked = ['admin_note','provider','provider_name','provider_id','_provider','network_band','band','service_mode','api_response','provider_last_status','robosttech_last_status','dataverify_last_status','_meta','wallet_transaction_id','_transaction_id','transaction_id','amount_paid','balance','provider_balance','wallet_balance','units','wallet_units','validation_units','_billing_amount_kobo','billing','smart_failover','primary_attempted','failover_reason','failure_reason','primary_failure_reason','submit_failed','refunded_amount','user_email','user_phone'];
        $scrub = function ($data) use (&$scrub, $blocked) {
            if (!is_array($data)) return $data;
            $out = [];
            foreach ($data as $key => $value) {
                $k = strtolower((string) $key);
                if (in_array($k, $blocked, true) || str_starts_with($k, '_')) continue;
                if (is_string($value) && preg_match('/robosttech|dataverify|vuvaa|verifyme|prembly|qoreid|speedmap|ninauth/i', $value)) continue;
                $out[$key] = $scrub($value);
            }
            return $out;
        };
        $result->response_data = $scrub(is_array($result->response_data) ? $result->response_data : []);
        $result->admin_note = $result->isSuccessful() ? 'Completed successfully.' : ($result->isFailed() ? 'This request was not successful.' : 'This request is being processed.');
        $result->forceFill(['provider_name' => '']);
        return $result;
    }
    public function verificationReport(Request $request, int $id)
    {
        $result = VerificationResult::findOrFail($id);

        if (!$this->authorizeResultAccess($request, $result)) {
            abort(403, 'Unauthorized access to verification report.');
        }

        // Dedicated user-friendly clearance certificate & report for IPE Clearance
        if (in_array($result->service_type, ['ipe_clearance', 'clearance', 'clearance_request', 'clearance_status'], true)) {
            return $this->clearanceReport($request, $id);
        }

        // Dedicated user-friendly certificate & report for Personalization
        if ($result->service_type === 'personalization') {
            return $this->personalizationReport($request, $id);
        }

        $result = $this->scrubForCustomer($result);
        if ($request->boolean('html') || $request->boolean('print') || !$request->has('download')) {
            $autoPrint = $request->boolean('print');
            $isPdf = false;
            return response()->view('pdf.verification_report', compact('result', 'autoPrint', 'isPdf'));
        }

        $pdf = Pdf::loadView('pdf.verification_report', compact('result'));

        return $pdf->download('Verification_Report_' . $result->reference_id . '.pdf');
    }

    /**
     * Render user-friendly HTML report or PDF certificate for IPE Clearance
     */
    public function clearanceReport(Request $request, int $id)
    {
        $result = VerificationResult::findOrFail($id);

        if (!$this->authorizeResultAccess($request, $result)) {
            abort(403, 'Unauthorized access to clearance report.');
        }

        $result = $this->scrubForCustomer($result);
        $autoPrint = $request->boolean('print');
        $isPdf = $request->boolean('download');

        if ($isPdf) {
            $pdf = Pdf::loadView('reports.ipe_clearance_report', compact('result', 'isPdf', 'autoPrint'));
            return $pdf->download('IPE_Clearance_' . $result->reference_id . '.pdf');
        }

        return response()->view('reports.ipe_clearance_report', compact('result', 'isPdf', 'autoPrint'));
    }

    /**
     * Render user-friendly HTML report or PDF certificate for Personalization
     */
    public function personalizationReport(Request $request, int $id)
    {
        $result = VerificationResult::findOrFail($id);

        if (!$this->authorizeResultAccess($request, $result)) {
            abort(403, 'Unauthorized access to personalization report.');
        }

        // Live check provider to get real outcome, user_data, NIN, and pdf_base64
        $result = $this->syncPersonalizationStatus($result);

        // Normalize response data so slip fields are unpacked and consistent
        $result->response_data = $this->normalizeNinSlipPayload($result->response_data, (string) $result->identifier);
        $result = $this->scrubForCustomer($result);

        $autoPrint = $request->boolean('print');
        $isPdf = $request->boolean('download');

        if ($isPdf) {
            // 1. If provider returned the ready-to-print NIN slip PDF (base64) as documented, serve it directly!
            $pdfBase64 = $result->response_data['pdf_base64']
                ?? $result->response_data['data']['pdf_base64']
                ?? $result->response_data['user_data']['pdf_base64']
                ?? null;

            if ($result->isSuccessful() && !empty($pdfBase64) && is_string($pdfBase64)) {
                $bin = base64_decode($pdfBase64);
                if ($bin !== false && strlen($bin) > 100) {
                    return $this->buildPdfResponse($bin, 'regular_slip', (string) $result->reference_id);
                }
            }

            // 2. Otherwise render using our DomPDF-safe regular slip template (matching provider layout)
            $viewName = $result->isSuccessful() ? 'pdf.nin_regular_slip' : 'pdf.verification_report';
            $pdf = Pdf::loadView($viewName, compact('result'));
            $bin = $pdf->output();

            return $this->buildPdfResponse($bin, 'regular_slip', (string) $result->reference_id);
        }

        return response()->view('reports.personalization_report', compact('result', 'isPdf', 'autoPrint'));
    }

    public function ninSlip(Request $request, int $id, string $type)
    {
        $result = VerificationResult::findOrFail($id);
        if (!$this->authorizeResultAccess($request, $result)) {
            abort(403, 'Unauthorized access to verification slip.');
        }
        if (!in_array($type, ['standard_slip', 'regular_slip', 'premium_slip', 'vnin_slip'])) {
            abort(404);
        }

        if ($result->service_type === 'personalization') {
            $result = $this->syncPersonalizationStatus($result);
        }

        // P1-21: a slip is proof of a completed NIN service. Refuse
        // other services (BVN, validation, clearance), unfinished
        // records, and records with no real 11-digit NIN in the
        // provider result. The submitted identifier is never
        // promoted to a NIN.
        $slipServices = ['nin', 'nin_verification', 'nin_face_verification', 'personalization', 'vuvaa_verify_nin', 'vuvaa_share_code', 'vuvaa_in_person_verification'];
        if (!in_array($result->service_type, $slipServices, true)) {
            abort(403, 'A NIN slip is not available for this service.');
        }
        if (!$result->isSuccessful()) {
            abort(403, 'A NIN slip is available only after this request completes successfully.');
        }
        $gateData = is_array($result->response_data) ? $result->response_data : [];
        $gateNin = preg_replace('/\D+/', '', (string) ($gateData['nin'] ?? $gateData['data']['nin'] ?? $gateData['user_data']['nin'] ?? ''));
        $hasProviderPdf = !empty($gateData['pdf_base64']) || !empty($gateData['data']['pdf_base64']) || !empty($gateData['user_data']['pdf_base64']);
        if (strlen($gateNin) !== 11 && !$hasProviderPdf) {
            abort(403, 'No completed NIN record is attached to this request yet.');
        }

        $providerName = strtolower((string) ($result->provider_name ?? ''));
        $fallbackReason = 'unknown';

        $result->response_data = $this->normalizeNinSlipPayload($result->response_data, (string) $result->identifier);

        $rawProvider = strtolower(
            (string) ($result->getRawOriginal('provider_name')
                ?: $result->provider_name
                ?: $result->response_data['provider']
                ?? $result->response_data['_provider']
                ?? '')
        );
        // Vuvaa premium-card path, reused for Speedmap: render in-house
        // premium ID card from returned data+photo, never a provider slip endpoint.
        $isRobost = str_contains($rawProvider, 'robosttech') || str_contains($rawProvider, 'robost') || str_contains($rawProvider, 'vuvaa') || str_contains($rawProvider, 'speedmap') || $result->service_type === 'personalization';

        if ($isRobost) {
            $pdfBase64 = $result->response_data['pdf_base64']
                ?? $result->response_data['data']['pdf_base64']
                ?? $result->response_data['user_data']['pdf_base64']
                ?? null;

            if (!empty($pdfBase64) && is_string($pdfBase64) && request()->boolean('download')) {
                $bin = base64_decode($pdfBase64);
                if ($bin !== false && strlen($bin) > 100) {
                    return $this->buildPdfResponse($bin, $type, (string) $result->reference_id);
                }
            }

            if (!empty($pdfBase64) && is_string($pdfBase64) && in_array($type, ['regular_slip', 'standard_slip'], true)) {
                $bin = base64_decode($pdfBase64);
                if ($bin !== false && strlen($bin) > 100) {
                    $this->cacheNinSlipBinary($result, $type, $bin, 'provider_pdf_base64');
                    return $this->buildPdfResponse($bin, $type, (string) $result->reference_id);
                }
            }

            // For Robosttech verification (without provider pdf_base64), strictly use our in-house premium slip
            $effectiveType = empty($pdfBase64) ? 'premium_slip' : $type;
            $viewName = empty($pdfBase64) ? 'pdf.nin_premium_slip' : match ($type) {
                'regular_slip' => 'pdf.nin_regular_slip',
                'standard_slip' => 'pdf.nin_standard_slip',
                'vnin_slip' => 'pdf.nin_vnin_slip',
                default => 'pdf.nin_premium_slip',
            };

            if (request()->boolean('html') || request()->boolean('print')) {
                $autoPrint = request()->boolean('print');
                return response()->view($viewName, compact('result', 'autoPrint'));
            }

            $cachedResponse = $this->serveCachedNinSlip($result, $effectiveType);
            if ($cachedResponse !== null) {
                $cachedSource = data_get($result->response_data, '_cached_slips.' . $effectiveType . '.source');
                if ($cachedSource === 'in_house_premium_slip' || $cachedSource === 'in_house_slip' || $cachedSource === 'provider_pdf_base64' || $cachedSource === 'internal_fallback') {
                    return $cachedResponse;
                }
            }

            Log::info('NIN slip generating in-house slip for Robosttech', [
                'result_id' => $result->id,
                'reference_id' => $result->reference_id,
                'provider_name' => $result->provider_name,
                'type' => $effectiveType,
            ]);

            $pdf = Pdf::loadView($viewName, compact('result'));
            $bin = $pdf->output();
            $cacheTag = empty($pdfBase64) ? 'in_house_premium_slip' : 'in_house_slip';
            $this->cacheNinSlipBinary($result, $effectiveType, $bin, $cacheTag);
            if ($type !== $effectiveType) {
                $this->cacheNinSlipBinary($result, $type, $bin, $cacheTag);
            }

            return $this->buildPdfResponse($bin, $effectiveType, (string) $result->reference_id);
        }

        if (request()->boolean('html') || request()->boolean('print')) {
            $view = match ($type) {
                'premium_slip' => 'pdf.nin_premium_slip',
                'regular_slip' => 'pdf.nin_regular_slip',
                'vnin_slip' => 'pdf.nin_vnin_slip',
                default => 'pdf.nin_standard_slip',
            };
            $autoPrint = request()->boolean('print');
            return response()->view($view, compact('result', 'autoPrint'));
        }

        $cachedResponse = $this->serveCachedNinSlip($result, $type);
        if ($cachedResponse !== null) {
            return $cachedResponse;
        }

        // Prefer official provider slip endpoints if configured
        try {
            $apiCenter = ApiCenter::first();
            $mode = $result->response_data['_verification_mode'] ?? null;
            $isPhoneMode = $mode === 'phone';
            $nin = $result->response_data['nin'] ?? null;
            if (!$nin) {
                // Fallback: extract digits from identifier
                $nin = preg_replace('/\D+/', '', (string) $result->identifier);
                if ($nin && strlen($nin) !== 11) {
                    $nin = null;
                }
            }

            $endpoint = null;
            $expectsPhone = false;
            if ($apiCenter && $apiCenter->dataverify_api_key) {
                if ($type === 'premium_slip') {
                    $preferPhone = \App\Models\SystemSetting::get('dataverify_use_phone_slip_for_phone_mode', 'false') === 'true';
                    if ($preferPhone && $isPhoneMode) {
                        $endpoint = trim((string) ($apiCenter->dataverify_endpoint_premium_slip_phone ?? ''));
                        if ($endpoint === '') {
                            $endpoint = 'https://dataverify.org/developers/nin_slips/nin_premium_phone';
                        }
                        $expectsPhone = true;
                    } else {
                        $endpoint = trim((string) ($apiCenter->dataverify_endpoint_premium_slip ?? ''));
                        if ($endpoint === '') {
                            $endpoint = 'https://dataverify.org/developers/nin_slips/nin_premium';
                        }
                    }
                } elseif ($type === 'standard_slip') {
                    $endpoint = trim((string) ($apiCenter->dataverify_endpoint_standard_slip ?? ''));
                    if ($endpoint === '' || str_contains($endpoint, '/developers/standard_slip')) {
                        $endpoint = 'https://dataverify.org/developers/nin_slips/nin_standard';
                    }
                } elseif ($type === 'regular_slip') {
                    $endpoint = trim((string) ($apiCenter->dataverify_endpoint_regular_slip ?? ''));
                    if ($endpoint === '' || str_contains($endpoint, '/developers/regular_slip')) {
                        $endpoint = 'https://dataverify.org/developers/nin_slips/nin_regular';
                    }
                } elseif ($type === 'vnin_slip') {
                    $endpoint = trim((string) ($apiCenter->dataverify_endpoint_vnin_slip ?? ''));
                }
            }

            $demoLookup = $result->response_data['_lookup'] ?? null;
            $isPremiumDemoEndpoint = $type === 'premium_slip'
                && $apiCenter
                && $apiCenter->dataverify_api_key
                && !empty($apiCenter->dataverify_endpoint_premium_slip)
                && (str_contains((string) $apiCenter->dataverify_endpoint_premium_slip, 'nin_premium_demo') || str_contains((string) $apiCenter->dataverify_endpoint_premium_slip, 'nin_premium_demo.php'));
            if (!$endpoint && $isPremiumDemoEndpoint && is_array($demoLookup)) {
                $endpoint = $apiCenter->dataverify_endpoint_premium_slip;
            }

            if ($endpoint) {
                $endpoint = \App\Services\DataVerify\DataVerifyClient::normalizeDomain($endpoint);
            }

            Log::info('NIN slip endpoint decision', [
                'result_id' => $result->id,
                'reference_id' => $result->reference_id,
                'type' => $type,
                'provider_name' => $result->provider_name,
                'verification_mode' => $mode,
                'is_phone_mode' => $isPhoneMode,
                'expects_phone' => $expectsPhone,
                'is_premium_demo_endpoint' => $isPremiumDemoEndpoint,
                'endpoint' => $endpoint,
                'nin_present' => !empty($nin),
                'api_center_present' => (bool) $apiCenter,
                'dataverify_key_present' => (bool) ($apiCenter && $apiCenter->dataverify_api_key),
            ]);

            if ($endpoint) {
                // Build payload for DataVerify slip endpoints
                $payload = ['api_key' => $apiCenter->dataverify_api_key];
                if ($isPremiumDemoEndpoint) {
                    $gender = (string) ($demoLookup['gender'] ?? '');
                    $gender = strtolower($gender);
                    if ($gender === 'male') $gender = 'm';
                    if ($gender === 'female') $gender = 'f';
                    $payload['firstname'] = (string) ($demoLookup['firstname'] ?? '');
                    $payload['lastname'] = (string) ($demoLookup['lastname'] ?? '');
                    $payload['dob'] = (string) ($demoLookup['dob'] ?? '');
                    $payload['gender'] = $gender;
                } elseif ($expectsPhone) {
                    $phone = $result->response_data['telephoneno'] ?? $result->response_data['phone'] ?? null;
                    if (!$phone) {
                        // Fallback: try identifier as phone
                        $digits = preg_replace('/\D+/', '', (string) $result->identifier);
                        if ($digits && strlen($digits) >= 10) {
                            $phone = $digits;
                        }
                    }
                    if ($phone) {
                        $payload['phone'] = $phone;
                    }
                } else {
                    if ($nin) {
                        $payload['nin'] = $nin;
                    }
                }

                if (!$isPremiumDemoEndpoint) {
                    if ($expectsPhone && empty($payload['phone'])) {
                        $fallbackReason = 'missing_phone_payload';
                        Log::warning('NIN slip fallback: required phone missing', [
                            'result_id' => $result->id,
                            'reference_id' => $result->reference_id,
                            'type' => $type,
                            'endpoint' => $endpoint,
                        ]);
                        throw new \Exception('Phone is required to generate slip.');
                    }
                    if (!$expectsPhone && empty($payload['nin'])) {
                        $fallbackReason = 'missing_nin_payload';
                        Log::warning('NIN slip fallback: required NIN missing', [
                            'result_id' => $result->id,
                            'reference_id' => $result->reference_id,
                            'type' => $type,
                            'endpoint' => $endpoint,
                        ]);
                        throw new \Exception('NIN is required to generate slip.');
                    }
                }

                Log::info('NIN slip remote request', [
                    'result_id' => $result->id,
                    'reference_id' => $result->reference_id,
                    'type' => $type,
                    'endpoint' => $endpoint,
                    'payload_keys' => array_keys($payload),
                ]);

                $resp = Http::timeout(60)
                    ->withHeaders(['Content-Type' => 'application/json'])
                    ->post($endpoint, $payload);

                if ($resp->successful()) {
                    $ct = strtolower((string) ($resp->header('Content-Type') ?? ''));
                    $body = $resp->body();
                    Log::info('NIN slip remote response', [
                        'result_id' => $result->id,
                        'reference_id' => $result->reference_id,
                        'type' => $type,
                        'endpoint' => $endpoint,
                        'status' => $resp->status(),
                        'content_type' => $ct,
                    ]);
                    // If provider returns a PDF directly
                    if (str_contains($ct, 'application/pdf') || str_starts_with($body, '%PDF')) {
                        $this->cacheNinSlipBinary($result, $type, $body, 'dataverify_direct_pdf');
                        return $this->buildPdfResponse($body, $type, (string) $result->reference_id);
                    }
                    // If JSON wrapper with base64 or URL
                    $json = $resp->json();
                    if (is_array($json)) {
                        // Common patterns: pdf_base64, pdf, file, url
                        $b64 = $json['pdf_base64'] ?? $json['pdf'] ?? null;
                        if (is_string($b64) && preg_match('/^[A-Za-z0-9+\/=\r\n]+$/', $b64)) {
                            $bin = base64_decode($b64, true);
                            if ($bin !== false) {
                                $this->cacheNinSlipBinary($result, $type, $bin, 'dataverify_pdf_base64');
                                return $this->buildPdfResponse($bin, $type, (string) $result->reference_id);
                            }
                        }
                        $url = $json['url'] ?? $json['file'] ?? null;
                        if (is_string($url) && filter_var($url, FILTER_VALIDATE_URL)) {
                            $fileResp = Http::timeout(60)->get($url);
                            if ($fileResp->successful()) {
                                $bin = $fileResp->body();
                                $this->cacheNinSlipBinary($result, $type, $bin, 'dataverify_remote_url');
                                return $this->buildPdfResponse($bin, $type, (string) $result->reference_id);
                            }
                        }
                    }
                    // Fall through to internal rendering if not a recognizable PDF
                    $fallbackReason = 'remote_success_but_unrecognized_pdf_format';
                    Log::warning('NIN slip fallback: remote success but unusable content', [
                        'result_id' => $result->id,
                        'reference_id' => $result->reference_id,
                        'type' => $type,
                        'endpoint' => $endpoint,
                    ]);
                } else {
                    $fallbackReason = 'remote_http_failure';
                    Log::warning('NIN slip remote request failed', [
                        'result_id' => $result->id,
                        'reference_id' => $result->reference_id,
                        'type' => $type,
                        'endpoint' => $endpoint,
                        'status' => $resp->status(),
                        'body' => $resp->body(),
                    ]);
                }
            } else {
                $fallbackReason = 'no_endpoint_configured';
                Log::warning('NIN slip fallback: endpoint not configured', [
                    'result_id' => $result->id,
                    'reference_id' => $result->reference_id,
                    'type' => $type,
                    'provider_name' => $result->provider_name,
                ]);
            }
        } catch (\Throwable $e) {
            // On any error, fall back to internal slip rendering
            Log::warning('NIN slip fallback exception', [
                'result_id' => $result->id,
                'reference_id' => $result->reference_id,
                'type' => $type,
                'provider_name' => $result->provider_name,
                'reason' => $fallbackReason,
                'error' => $e->getMessage(),
            ]);
        }

        // Internal slip rendering fallback
        Log::info('NIN slip internal PDF rendering', [
            'result_id' => $result->id,
            'reference_id' => $result->reference_id,
            'type' => $type,
            'provider_name' => $result->provider_name,
            'reason' => $fallbackReason,
        ]);
        $view = match ($type) {
            'premium_slip' => 'pdf.nin_premium_slip',
            'regular_slip' => 'pdf.nin_regular_slip',
            'vnin_slip' => 'pdf.nin_vnin_slip',
            default => 'pdf.nin_standard_slip',
        };
        $pdf = Pdf::loadView($view, compact('result'));
        $bin = $pdf->output();
        $this->cacheNinSlipBinary($result, $type, $bin, 'internal_fallback');
        return $this->buildPdfResponse($bin, $type, (string) $result->reference_id);
    }

    private function normalizeNinSlipPayload($payload, string $identifier): array
    {
        $data = is_array($payload) ? $payload : [];
        $nestedCandidates = [];
        foreach (['data', 'result', 'payload', 'response', 'record', 'details', 'user_data', 'user'] as $k) {
            if (isset($data[$k]) && is_array($data[$k])) {
                $nestedCandidates[] = $data[$k];
            }
        }

        $get = function (array $keys) use ($data, $nestedCandidates) {
            foreach ($keys as $key) {
                if (array_key_exists($key, $data) && $data[$key] !== null && $data[$key] !== '') {
                    return $data[$key];
                }
                foreach ($nestedCandidates as $nested) {
                    if (array_key_exists($key, $nested) && $nested[$key] !== null && $nested[$key] !== '') {
                        return $nested[$key];
                    }
                }
            }
            return null;
        };

        $nin = $get(['nin', 'NIN', 'nin_number', 'ninNo', 'nin_no', 'id_number']);
        $ninDigits = preg_replace('/\D+/', '', (string) ($nin ?? ''));
        // Never promote the submitted identifier to a NIN: only a
        // NIN returned in the provider result may print on a slip.
        if (strlen($ninDigits) === 11) {
            $data['nin'] = $ninDigits;
        } elseif (!empty($nin)) {
            $data['nin'] = $nin;
        }

        $data['tracking_id'] = $data['tracking_id'] ?? $get(['tracking_id', 'trackingId', 'trackingNo', 'tracking_no']) ?? $identifier;

        $data['firstname'] = $data['firstname'] ?? $get(['firstname', 'first_name', 'firstName', 'given_name', 'givenName']);
        $data['middlename'] = $data['middlename'] ?? $get(['middlename', 'middle_name', 'middleName']);
        $data['lastname'] = $data['lastname'] ?? $get(['lastname', 'last_name', 'lastName', 'surname']);

        $dob = $data['birthdate'] ?? $data['dob'] ?? $get(['birthdate', 'dob', 'dateOfBirth', 'date_of_birth']);
        if (is_string($dob) && $dob !== '') {
            $data['dob'] = $dob;
        }

        $gender = $data['gender'] ?? $get(['gender', 'sex']);
        if (is_string($gender) && $gender !== '') {
            $g = strtolower(trim($gender));
            if ($g === 'male') $g = 'm';
            if ($g === 'female') $g = 'f';
            $data['gender'] = strtoupper($g);
        }

        $photo = $get(['photo', 'image', 'passport', 'photo_base64', 'photoBase64', 'image_base64', 'imageBase64']);
        if (is_string($photo) && $photo !== '') {
            $data['photo'] = $photo;
        }

        $phone = $data['telephoneno'] ?? $data['phone'] ?? $get(['telephoneno', 'phone', 'phoneNumber', 'phone_number', 'msisdn']);
        if ($phone !== null && $phone !== '') {
            $data['phone'] = $phone;
        }

        return $data;
    }

    private function serveCachedNinSlip(VerificationResult $result, string $type)
    {
        $responseData = is_array($result->response_data) ? $result->response_data : [];
        $cached = data_get($responseData, '_cached_slips.' . $type);
        if (!is_array($cached) || ($cached['v'] ?? null) !== 2) {
            return null;
        }

        $disk = (string) ($cached['disk'] ?? 'local');
        $path = trim((string) ($cached['path'] ?? ''));
        if ($path === '') {
            return null;
        }

        if (!Storage::disk($disk)->exists($path)) {
            Log::warning('NIN slip cache entry points to missing file', [
                'result_id' => $result->id,
                'reference_id' => $result->reference_id,
                'type' => $type,
                'disk' => $disk,
                'path' => $path,
            ]);
            return null;
        }

        $bin = Storage::disk($disk)->get($path);
        Log::info('NIN slip served from cache', [
            'result_id' => $result->id,
            'reference_id' => $result->reference_id,
            'type' => $type,
            'disk' => $disk,
            'path' => $path,
            'source' => (string) ($cached['source'] ?? 'unknown'),
        ]);

        return $this->buildPdfResponse($bin, $type, (string) $result->reference_id);
    }

    private function cacheNinSlipBinary(VerificationResult $result, string $type, string $bin, string $source): void
    {
        $disk = 'local';
        $path = 'private/nin-slips/' . $result->user_id . '/' . $result->id . '/' . $type . '.pdf';

        try {
            Storage::disk($disk)->put($path, $bin);

            $responseData = is_array($result->response_data) ? $result->response_data : [];
            $responseData['_cached_slips'] = is_array($responseData['_cached_slips'] ?? null)
                ? $responseData['_cached_slips']
                : [];
            $responseData['_cached_slips'][$type] = [
                'v' => 2,
                'disk' => $disk,
                'path' => $path,
                'source' => $source,
                'size_bytes' => strlen($bin),
                'cached_at' => now()->toIso8601String(),
            ];

            $result->response_data = $responseData;
            $result->save();

            Log::info('NIN slip cached to storage', [
                'result_id' => $result->id,
                'reference_id' => $result->reference_id,
                'type' => $type,
                'disk' => $disk,
                'path' => $path,
                'source' => $source,
                'size_bytes' => strlen($bin),
            ]);
        } catch (\Throwable $e) {
            Log::warning('NIN slip cache write failed', [
                'result_id' => $result->id,
                'reference_id' => $result->reference_id,
                'type' => $type,
                'source' => $source,
                'error' => $e->getMessage(),
            ]);
        }
    }

    private function buildPdfResponse(string $bin, string $type, string $referenceId)
    {
        $name = strtoupper($type) . '_' . $referenceId . '.pdf';
        $disposition = request()->boolean('download') ? 'attachment' : 'inline';

        return response($bin, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => $disposition . '; filename="' . $name . '"',
        ]);
    }

    private function authorizeResultAccess(Request $request, VerificationResult $result): bool
    {
        // 1. Signed URL (URL::temporarySignedRoute / URL::signedRoute)
        if ($request->hasValidSignature()) {
            return true;
        }

        // 2. Admin guard authentication (admin panel session)
        if (Auth::guard('admin')->check() || Auth::guard('auction_admin')->check()) {
            return true;
        }

        // 3. Authenticated Web User / Default Guard
        $user = Auth::user() ?? Auth::guard('web')->user() ?? $request->user();
        if ($user) {
            // Admin or super_admin role
            if (in_array($user->role ?? '', ['admin', 'super_admin'], true) || !empty($user->is_admin)) {
                return true;
            }

            // Direct owner
            if ((int) $result->user_id === (int) $user->id) {
                return true;
            }

            // Approved enrollment agent
            if (isset($user->enrollmentAgent) && $user->enrollmentAgent?->status === 'approved') {
                if ((int) $result->user_id === (int) $user->id) {
                    return true;
                }
            }
        }

        // 4. API Token check (Bearer token, X-Api-Token header, or api_token / token query parameter)
        $rawToken = $request->bearerToken()
            ?? $request->header('X-Api-Token')
            ?? $request->header('X-API-Token')
            ?? $request->query('api_token')
            ?? $request->query('token');

        if ($rawToken && is_string($rawToken)) {
            $cleanToken = trim($rawToken);
            if (str_starts_with($cleanToken, 'nx_')) {
                $cleanToken = substr($cleanToken, 3);
            }
            $tokenHash = hash('sha256', $cleanToken);
            $apiToken = ApiToken::where('token_hash', $tokenHash)
                ->whereNull('revoked_at')
                ->where(function ($q) {
                    $q->whereNull('expires_at')->orWhere('expires_at', '>', now());
                })
                ->first();

            if ($apiToken && $apiToken->user) {
                $tokenUser = $apiToken->user;
                if ((int) $tokenUser->id === (int) $result->user_id
                    || in_array($tokenUser->role ?? '', ['admin', 'super_admin'], true)
                    || !empty($tokenUser->is_admin)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Poll provider status endpoint live for Personalization to retrieve real outcome, NIN, user_data, and pdf_base64
     */
    public function syncPersonalizationStatus(VerificationResult $result): VerificationResult
    {
        if ($result->service_type !== 'personalization') {
            return $result;
        }

        $responseData = is_array($result->response_data) ? $result->response_data : [];

        $hasNin = !empty($responseData['nin']) || !empty($responseData['user_data']['nin']) || !empty($responseData['data']['nin']);
        $hasPdf = !empty($responseData['pdf_base64']) || !empty($responseData['data']['pdf_base64']) || !empty($responseData['user_data']['pdf_base64']);
        $isAlreadyComplete = $result->isSuccessful() && ($hasNin || $hasPdf);

        if ($isAlreadyComplete) {
            return $result;
        }

        $trackingId = trim((string) ($result->identifier ?: ($responseData['tracking_id'] ?? '')));
        if ($trackingId === '') {
            return $result;
        }

        $rawProvider = strtolower((string) ($result->getRawOriginal('provider_name') ?? $result->provider_name ?? ''));
        $isDv = str_contains($rawProvider, 'dataverify') || strtolower((string)($responseData['network_band'] ?? '')) === 'band 2';

        if ($isDv) {
            try {
                $dvProvider = CustomApi::where('provider_identifier', 'dataverify')->where('status', true)->first();
                $dvClient = new \App\Services\DataVerify\DataVerifyClient($dvProvider);
                $txId = $responseData['transaction_id'] ?? null;
                $dvRes = $dvClient->checkPersonalizationStatus($trackingId, $txId);

                if ($dvRes['ok'] ?? false) {
                    $apiData = $dvRes['data'] ?? [];
                    $mergedData = array_merge($responseData, is_array($apiData) ? $apiData : []);
                    if (!empty($dvRes['nin'])) {
                        $mergedData['nin'] = $dvRes['nin'];
                    }
                    if (!empty($dvRes['user_data'])) {
                        $mergedData['user_data'] = $dvRes['user_data'];
                        foreach (['firstname', 'first_name', 'lastname', 'last_name', 'middlename', 'middle_name', 'dob', 'birthdate', 'gender', 'sex', 'photo', 'image', 'photo_base64', 'photoBase64', 'nin', 'phone', 'telephoneno'] as $f) {
                            if (isset($dvRes['user_data'][$f]) && (!isset($mergedData[$f]) || $mergedData[$f] === '')) {
                                $mergedData[$f] = $dvRes['user_data'][$f];
                            }
                        }
                    }
                    if (!empty($dvRes['pdf_base64'])) {
                        $mergedData['pdf_base64'] = $dvRes['pdf_base64'];
                    }

                    if ($dvRes['status'] === 'successful') {
                        $result->status = 'successful';
                        $result->admin_note = 'Personalization completed.';
                    } elseif ($dvRes['status'] === 'failed') {
                        $result->status = 'failed';
                        $result->admin_note = 'Personalization was not successful.';
                    }
                    $result->response_data = $mergedData;
                    $result->save();
                    return $result;
                }
            } catch (\Throwable $e) {
                Log::warning('DataVerify personalization report sync error: ' . $e->getMessage());
            }
        }

        $apiCenter = ApiCenter::first();
        $robostProvider = CustomApi::where('provider_identifier', 'robosttech')->where('status', true)->first();
        $verificationCtrl = app(VerificationController::class);
        $apiKey = $verificationCtrl->getRobosttechApiKey($robostProvider);
        if (empty($apiKey)) {
            return $result;
        }

        $endpoint = $verificationCtrl->resolveRobostEndpoint(
            (string) ($apiCenter?->robosttech_endpoint_personalization ?: $robostProvider?->endpoint ?: 'https://robosttech.com/api'),
            'personalization_status'
        );

        try {
            $response = Http::timeout(25)->withHeaders([
                'api-key' => $apiKey,
                'Accept' => 'application/json',
                'Content-Type' => 'application/json',
            ])->post($endpoint, [
                'tracking_id' => $trackingId,
                'number' => $trackingId,
            ]);

            if ($response->successful()) {
                $apiData = $response->json();
                if (is_array($apiData)) {
                    $rawReqStatus = $apiData['request_status'] ?? $apiData['data']['request_status'] ?? null;
                    if (!$rawReqStatus && is_string($apiData['status'] ?? null)) {
                        $rawReqStatus = $apiData['status'];
                    }
                    if (!$rawReqStatus && is_string($apiData['data']['status'] ?? null)) {
                        $rawReqStatus = $apiData['data']['status'];
                    }
                    $resStatus = strtolower(trim((string) $rawReqStatus));

                    // Personalisation keeps the same tracking ID
                    // and returns a printable NIN slip. Done on
                    // terminal success plus slip evidence only.
                    $classification = \App\Services\Verification\EvidenceGate::classifyPersonalization($apiData);
                    $isFailed = $classification === 'failed';
                    $isCompleted = $classification === 'successful';

                    $mergedData = array_merge($responseData, $apiData);
                    $userData = $apiData['user_data'] ?? $apiData['data']['user_data'] ?? $apiData['data'] ?? [];
                    if (is_array($userData)) {
                        $mergedData['user_data'] = $userData;
                        foreach (['firstname', 'first_name', 'lastname', 'last_name', 'middlename', 'middle_name', 'dob', 'birthdate', 'gender', 'sex', 'photo', 'image', 'photo_base64', 'photoBase64', 'nin', 'phone', 'telephoneno'] as $f) {
                            if (isset($userData[$f]) && (!isset($mergedData[$f]) || $mergedData[$f] === '')) {
                                $mergedData[$f] = $userData[$f];
                            }
                        }
                    }

                    $nin = $apiData['nin'] ?? $apiData['data']['nin'] ?? ($userData['nin'] ?? null);
                    if ($nin) {
                        $mergedData['nin'] = $nin;
                    }

                    $pdfBase64 = $apiData['pdf_base64'] ?? $apiData['data']['pdf_base64'] ?? ($userData['pdf_base64'] ?? null);
                    if (!empty($pdfBase64)) {
                        $mergedData['pdf_base64'] = $pdfBase64;
                    }

                    if ($isCompleted) {
                        $result->status = 'successful';
                        $result->admin_note = 'Personalization completed.';
                    } elseif ($isFailed) {
                        $result->status = 'failed';
                        $result->admin_note = 'Personalization was not successful.';
                    }

                    $result->response_data = $mergedData;
                    $result->save();
                }
            }
        } catch (\Throwable $e) {
            Log::warning('Personalization sync failed on report access', [
                'result_id' => $result->id,
                'identifier' => $trackingId,
                'error' => $e->getMessage(),
            ]);
        }

        return $result;
    }
}
