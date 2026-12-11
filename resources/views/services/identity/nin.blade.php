@extends('layouts.nexus')

@section('title', 'NIN Verification Suite | ' . config('app.name'))

@section('content')
<div class="service-page fade-in">
    <!-- Service Header -->
    <x-nexus.service-header
        title="NIN Verification Suite"
        subtitle="Direct NIMC access for real-time identity validation and record retrieval."
        icon="fa-regular fa-id-card"
        icon-class="nin-bg"
    >
        <x-slot name="badges">
            <span class="badge-accent"><i class="fa-solid fa-shield-halved"></i> NIMC Certified</span>
            <span class="badge-accent"><i class="fa-solid fa-bolt"></i> < 3s Response</span>
            @if(!empty($isAgent))
                <span class="badge-accent text-success"><i class="fa-solid fa-tag"></i> Agent Rate ({{ rtrim(rtrim(number_format(\App\Services\Pricing\PriceResolverService::agentDiscountPercent(),1),'0'),'.') }}% Wholesale)</span>
            @endif
        </x-slot>
    </x-nexus.service-header>

    <div class="row">
        <div class="col-lg-12">
            <!-- Main Tabs: Verify | Vault -->
            <div class="tab-strip mb-4">
                <button class="s-tab active" onclick="switchMainPanel('verify', this)">Verify NIN</button>
                <button class="s-tab" onclick="switchMainPanel('vault', this)">Past checks ({{ $myResults->count() }})</button>
            </div>

            <!-- ═══════════════ VERIFY PANEL ═══════════════ -->
            <div id="panel-verify" class="main-panel active">
                <div class="row">
                    <div class="col-lg-8">
                        <div class="panel-card p-4 mb-4" id="searchPanel">
                            @if(session('status'))
                                <div class="alert alert-success mb-4">
                                    <i class="fa-solid fa-circle-check me-2"></i>{{ session('status') }}
                                </div>
                            @endif
                            @if($errors->any())
                                <div class="alert alert-danger mb-4">
                                    <i class="fa-solid fa-circle-xmark me-2"></i>{{ $errors->first() }}
                                </div>
                            @endif

                            <!-- Mobile Mode Selector Dropdown (visible only on small screens < 768px) -->
                            <div class="mobile-mode-picker d-md-none mb-3">
                                <label for="mobileModeSelect" class="small text-muted font-weight-600 mb-1 d-flex align-items-center justify-content-between">
                                    <span><i class="fa-solid fa-sliders me-1 text-primary"></i> Verification Mode</span>
                                    <span class="badge badge-accent py-1 px-2" id="mobilePriceBadge">₦{{ number_format($prices['nin'], 2) }}</span>
                                </label>
                                <div class="input-wrap">
                                    <i class="fa-solid fa-layer-group"></i>
                                    <select id="mobileModeSelect" class="form-control" onchange="switchModeFromMobile(this.value)">
                                        <option value="nin" {{ ($initialMode ?? 'nin') === 'nin' ? 'selected' : '' }}>Standard NIN Lookup</option>
                                        <option value="selfie" {{ ($initialMode ?? 'nin') === 'selfie' ? 'selected' : '' }}>Face (Selfie)</option>
                                        <option value="phone" {{ ($initialMode ?? 'nin') === 'phone' ? 'selected' : '' }}>Phone Lookup</option>
                                        <option value="tracking" {{ ($initialMode ?? 'nin') === 'tracking' ? 'selected' : '' }}>Tracking ID</option>
                                        <option value="validation" {{ ($initialMode ?? 'nin') === 'validation' ? 'selected' : '' }}>NIN Validation</option>
                                        <option value="validation_status" {{ ($initialMode ?? 'nin') === 'validation_status' ? 'selected' : '' }}>Validation Status</option>
                                        <option value="demographic" {{ ($initialMode ?? 'nin') === 'demographic' ? 'selected' : '' }}>Demographic Search</option>
                                        <option value="share_code" {{ ($initialMode ?? 'nin') === 'share_code' ? 'selected' : '' }}>Share Code</option>
                                        <option value="requery" {{ ($initialMode ?? 'nin') === 'requery' ? 'selected' : '' }}>Requery</option>
                                    </select>
                                </div>
                            </div>

                            <!-- Lookup Mode Tabs (NIN / Phone / Tracking ID / Demographic) -->
                            <div class="nin-tabs d-none d-md-flex mb-4">
                                <button type="button" class="nin-tab {{ ($initialMode ?? 'nin') === 'nin' ? 'active' : '' }}" data-mode="nin" onclick="switchMode('nin', this)"><i class="fa-regular fa-id-card me-1.5"></i> Standard NIN</button>
                                <button type="button" class="nin-tab {{ ($initialMode ?? 'nin') === 'selfie' ? 'active' : '' }}" data-mode="selfie" onclick="switchMode('selfie', this)"><i class="fa-solid fa-camera me-1.5"></i> Face (Selfie)</button>
                                <button type="button" class="nin-tab {{ ($initialMode ?? 'nin') === 'phone' ? 'active' : '' }}" data-mode="phone" onclick="switchMode('phone', this)"><i class="fa-solid fa-phone me-1.5"></i> Phone Lookup</button>
                                <button type="button" class="nin-tab {{ ($initialMode ?? 'nin') === 'tracking' ? 'active' : '' }}" data-mode="tracking" onclick="switchMode('tracking', this)"><i class="fa-solid fa-fingerprint me-1.5"></i> Tracking ID</button>
                                <button type="button" class="nin-tab {{ ($initialMode ?? 'nin') === 'validation' ? 'active' : '' }}" data-mode="validation" onclick="switchMode('validation', this)"><i class="fa-solid fa-file-shield me-1.5"></i> Validation</button>
                                <button type="button" class="nin-tab {{ ($initialMode ?? 'nin') === 'validation_status' ? 'active' : '' }}" data-mode="validation_status" onclick="switchMode('validation_status', this)"><i class="fa-solid fa-rotate me-1.5"></i> Status</button>
                                <button type="button" class="nin-tab {{ ($initialMode ?? 'nin') === 'demographic' ? 'active' : '' }}" data-mode="demographic" onclick="switchMode('demographic', this)"><i class="fa-solid fa-users me-1.5"></i> Demographic</button>
                                <button type="button" class="nin-tab {{ ($initialMode ?? 'nin') === 'share_code' ? 'active' : '' }}" data-mode="share_code" onclick="switchMode('share_code', this)"><i class="fa-solid fa-key me-1.5"></i> Share Code</button>
                                <button type="button" class="nin-tab {{ ($initialMode ?? 'nin') === 'requery' ? 'active' : '' }}" data-mode="requery" onclick="switchMode('requery', this)"><i class="fa-solid fa-clock-rotate-left me-1.5"></i> Requery</button>
                            </div>

                            <div class="consent-box mb-4">
                                <i class="fa-solid fa-user-shield"></i>
                                <span>By submitting, you confirm you have obtained the subject's explicit consent per NDPR guidelines. Queries are logged for compliance.</span>
                            </div>

                            <form id="verifyForm" action="{{ route('services.nin.verify') }}" method="POST" enctype="multipart/form-data">
                                @csrf
                                <input type="hidden" name="_nin_verify_json" value="1">
                                <input type="hidden" id="modeInput" name="mode" value="{{ $initialMode ?? 'nin' }}">

                                <!-- NIN / Phone / Tracking ID Input (hidden for Demographic) -->
                                <div class="form-group mb-4" id="numberGroup">
                                    <label for="number" class="font-weight-600 mb-2" id="number-label">
                                        @if(($initialMode ?? 'nin') === 'validation')
                                            NIN to Validate
                                        @elseif(($initialMode ?? 'nin') === 'validation_status')
                                            NIN to Check Status
                                        @else
                                            National Identification Number (NIN)
                                        @endif
                                    </label>
                                    <div class="input-wrap">
                                        <i class="fa-regular fa-id-card" id="number-icon"></i>
                                        <input type="text" id="number" name="number" class="form-control" placeholder="{{ (($initialMode ?? 'nin') === 'validation') ? 'Enter 11-digit NIN (record not found case)' : ((($initialMode ?? 'nin') === 'validation_status') ? 'Enter the NIN used for validation' : 'Enter 11-digit NIN') }}" maxlength="25" required>
                                    </div>
                                    <p class="small text-muted mt-2">Verification Fee: <span class="text-white fw-bold" id="priceDisplay">₦{{ number_format($prices['nin'], 2) }}</span>@if(!empty($isAgent)) <span class="badge bg-success-soft text-success ms-2 fw-normal"><i class="fa-solid fa-tag me-1"></i>{{ rtrim(rtrim(number_format(\App\Services\Pricing\PriceResolverService::agentDiscountPercent(),1),'0'),'.') }}% Agent Discount Applied</span>@endif</p>
                                </div>

                                <div class="form-group mb-4" id="selfieGroup" style="display:none;">
                                    <label for="selfie" class="font-weight-600 mb-2 small text-muted">Selfie Image</label>
                                    <div class="input-wrap">
                                        <i class="fa-solid fa-camera"></i>
                                        <input type="file" id="selfie" name="selfie" class="form-control" accept="image/*" capture="user">
                                    </div>
                                    <div class="mt-3" id="selfiePreviewWrap" style="display:none;">
                                        <img id="selfiePreview" src="" alt="Selfie preview" style="max-width: 160px; border-radius: 12px; border: 1px solid rgba(255,255,255,0.15);">
                                    </div>
                                </div>

                                <div class="form-group mb-4" id="shareCodeGroup" style="display:none;">
                                    <label for="share_code" class="font-weight-600 mb-2" id="share-code-label">Share Code</label>
                                    <div class="input-wrap">
                                        <i class="fa-solid fa-key"></i>
                                        <input type="text" id="share_code" name="share_code" class="form-control" placeholder="Enter 6-character share code" maxlength="64">
                                    </div>
                                </div>

                                <div class="form-group mb-4" id="shareReasonGroup" style="display:none;">
                                    <label for="share_reason" class="font-weight-600 mb-2 small text-muted">Reason for Share Code Verification</label>
                                    <div class="input-wrap">
                                        <i class="fa-solid fa-clipboard-check"></i>
                                        <select id="share_reason" name="share_reason" class="form-control">
                                            <option value="">Select a reason</option>
                                            <option value="nyscCheck">NYSC Check</option>
                                            <option value="bank_kyc">Bank / KYC</option>
                                            <option value="financialProducts">Financial Products</option>
                                            <option value="employmentRecruitment">Employment Recruitment</option>
                                            <option value="educationAdmission">Education Admission</option>
                                            <option value="passportImmigration">Passport / Immigration</option>
                                            <option value="telecommunicationSimReg">SIM Registration</option>
                                            <option value="physicalAccess">Physical Access</option>
                                            <option value="logicalVirtualAccess">Logical Virtual Access</option>
                                            <option value="other">Other</option>
                                        </select>
                                    </div>
                                </div>

                                <div class="form-group mb-4" id="shareReasonOtherGroup" style="display:none;">
                                    <label for="share_reason_other" class="font-weight-600 mb-2 small text-muted">Other Reason</label>
                                    <div class="input-wrap">
                                        <i class="fa-solid fa-pen"></i>
                                        <input type="text" id="share_reason_other" name="share_reason_other" class="form-control" placeholder="Enter reason" maxlength="120">
                                    </div>
                                </div>

                                <div class="form-group mb-4" id="requeryGroup" style="display:none;">
                                    <label for="reference_id" class="font-weight-600 mb-2">Reference ID</label>
                                    <div class="input-wrap">
                                        <i class="fa-solid fa-rotate"></i>
                                        <input type="text" id="reference_id" name="reference_id" class="form-control" placeholder="Enter reference_id from a previous request" maxlength="120">
                                    </div>
                                </div>

                                <!-- Demographic-only fields -->
                                <div id="identityFields" style="{{ ($initialMode ?? 'nin') === 'demographic' ? '' : 'display:none;' }}">
                                    <div class="row">
                                        <div class="col-md-4 col-sm-6 mb-3">
                                            <label for="firstname" class="font-weight-600 mb-2 small text-muted">First Name <span class="text-danger">*</span></label>
                                            <div class="input-wrap">
                                                <i class="fa-solid fa-user"></i>
                                                <input type="text" id="firstname" name="firstname" class="form-control" placeholder="WASILA">
                                            </div>
                                        </div>
                                        <div class="col-md-4 col-sm-6 mb-3">
                                            <label for="middlename" class="font-weight-600 mb-2 small text-muted">Middle Name <span class="text-muted">(Optional)</span></label>
                                            <div class="input-wrap">
                                                <i class="fa-solid fa-user"></i>
                                                <input type="text" id="middlename" name="middlename" class="form-control" placeholder="Optional">
                                            </div>
                                        </div>
                                        <div class="col-md-4 col-sm-12 mb-3">
                                            <label for="lastname" class="font-weight-600 mb-2 small text-muted">Last Name (Surname) <span class="text-danger">*</span></label>
                                            <div class="input-wrap">
                                                <i class="fa-solid fa-user"></i>
                                                <input type="text" id="lastname" name="lastname" class="form-control" placeholder="BALA">
                                            </div>
                                        </div>
                                        <div class="col-md-6 col-sm-6 mb-3">
                                            <label for="gender" class="font-weight-600 mb-2 small text-muted">Gender <span class="text-danger">*</span></label>
                                            <div class="input-wrap">
                                                <i class="fa-solid fa-venus-mars"></i>
                                                <select id="gender" name="gender" class="form-control">
                                                    <option value="">Select Gender</option>
                                                    <option value="female">Female</option>
                                                    <option value="male">Male</option>
                                                </select>
                                            </div>
                                        </div>
                                        <div class="col-md-6 col-sm-6 mb-3">
                                            <label for="dob" class="font-weight-600 mb-2 small text-muted">Date of Birth <span class="text-danger">*</span></label>
                                            <div class="input-wrap">
                                                <i class="fa-solid fa-calendar"></i>
                                                <input type="date" id="dob" name="dob" class="form-control" placeholder="YYYY-MM-DD">
                                            </div>
                                            <small class="text-muted">Select or enter date of birth (e.g. 2009-01-01)</small>
                                        </div>
                                    </div>
                                </div>

                                <!-- Output Type -->
                                <div class="form-group mb-4" id="outputTypeGroup" style="{{ in_array(($initialMode ?? 'nin'), ['validation', 'validation_status'], true) ? 'display:none;' : '' }}">
                                    <label class="font-weight-600 mb-2 small text-muted section-label"><i class="fa-solid fa-file-lines" aria-hidden="true"></i> Output Slip / Document Format</label>
                                    <div class="output-type-cards">
                                        <label class="output-card active" for="ot_premium">
                                            <input type="radio" id="ot_premium" name="output_type" value="premium_slip" class="d-none" checked>
                                            <div class="output-card-inner">
                                                <i class="fa-solid fa-address-card text-warning"></i>
                                                <div class="output-card-text">
                                                    <strong>Premium Slip</strong>
                                                    <small>Plastic Card Format</small>
                                                </div>
                                            </div>
                                        </label>
                                        <label class="output-card" for="ot_regular">
                                            <input type="radio" id="ot_regular" name="output_type" value="regular_slip" class="d-none">
                                            <div class="output-card-inner">
                                                <i class="fa-regular fa-id-card text-info"></i>
                                                <div class="output-card-text">
                                                    <strong>Regular Slip</strong>
                                                    <small>Color Official Format</small>
                                                </div>
                                            </div>
                                        </label>
                                        <label class="output-card" for="ot_standard">
                                            <input type="radio" id="ot_standard" name="output_type" value="standard_slip" class="d-none">
                                            <div class="output-card-inner">
                                                <i class="fa-regular fa-file-pdf text-primary"></i>
                                                <div class="output-card-text">
                                                    <strong>Standard Slip</strong>
                                                    <small>Standard Printable</small>
                                                </div>
                                            </div>
                                        </label>
                                        <label class="output-card" for="ot_vnin">
                                            <input type="radio" id="ot_vnin" name="output_type" value="vnin_slip" class="d-none">
                                            <div class="output-card-inner">
                                                <i class="fa-solid fa-qrcode text-success"></i>
                                                <div class="output-card-text">
                                                    <strong>Virtual Token Slip</strong>
                                                    <small>Virtual Token Slip</small>
                                                </div>
                                            </div>
                                        </label>
                                        <label class="output-card" for="ot_info">
                                            <input type="radio" id="ot_info" name="output_type" value="info_page" class="d-none">
                                            <div class="output-card-inner">
                                                <i class="fa-solid fa-display text-muted"></i>
                                                <div class="output-card-text">
                                                    <strong>On-Screen Data</strong>
                                                    <small>Only</small>
                                                </div>
                                            </div>
                                        </label>
                                    </div>
                                </div>

                                <!-- Purpose -->
                                <div class="form-group mb-4">
                                    <label for="purpose" class="font-weight-600 mb-2 small text-muted section-label"><i class="fa-solid fa-shield-halved" aria-hidden="true"></i> Purpose of Verification</label>
                                    <div class="input-wrap">
                                        <i class="fa-solid fa-clipboard-list"></i>
                                        <select id="purpose" name="purpose" class="form-control">
                                            <option>KYC / Customer Onboarding</option>
                                            <option>Employment Background Check</option>
                                            <option>Financial Transaction Compliance</option>
                                            <option>Other</option>
                                        </select>
                                    </div>
                                </div>

                                <div class="form-group mb-4" id="validationReasonGroup" style="{{ (($initialMode ?? 'nin') === 'validation') ? '' : 'display:none;' }}">
                                    <label for="validation_reason" class="font-weight-600 mb-2 small text-muted">Reason for Validation</label>
                                    <div class="input-wrap">
                                        <i class="fa-solid fa-triangle-exclamation"></i>
                                        <select id="validation_reason" name="validation_reason" class="form-control">
                                            <option value="">Select a reason</option>
                                            <option value="sim_registration_record_not_found">SIM Registration (Record Not Found)</option>
                                            <option value="bank_kyc_record_not_found">Bank / KYC (Record Not Found)</option>
                                            <option value="government_portal_record_not_found">Government Portal (Record Not Found)</option>
                                            <option value="nin_mismatch_correction">NIN Mismatch / Correction</option>
                                            <option value="other">Other</option>
                                        </select>
                                    </div>
                                    <p class="small text-muted mt-2 mb-0"><i class="fa-solid fa-circle-info me-1"></i> NIN Validation is not instant. It submits your NIN for processing and may take 1 to 3 days.</p>
                                </div>

                                <!-- Provider / Advanced Routing (shown when multiple providers available) -->
                                @if(isset($ninProviders) && $ninProviders->count() >= 1)
                                    <div class="form-group mb-4" id="providerSelectionGroup">
                                        <label for="api_provider_id" class="font-weight-600 mb-2 section-label" id="provider-label"><i class="fa-solid fa-wifi" aria-hidden="true"></i> Select Network Band</label>
                                        <div class="input-wrap">
                                            <i class="fa-solid fa-server"></i>
                                            <select id="api_provider_id" name="api_provider_id" class="form-control" onchange="updateVerificationTypes()">
                                                <option value="" selected>Automatic (recommended)</option>
                                                @foreach($ninProviders as $provider)
                                                    <option value="{{ $provider->id }}"
                                                            data-preferred="{{ ($preferredProviderId ?? null) === $provider->id ? '1' : '0' }}"
                                                            data-types="{{ json_encode($provider->verificationTypes->where('status', true)->map(fn ($t) => ['key' => $t->type_key, 'label' => $t->label, 'price' => $t->price])->values()) }}">
                                                        Band {{ $loop->iteration }}
                                                    </option>
                                                @endforeach
                                            </select>
                                        </div>
                                        <p class="small text-muted mt-2 mb-0" id="provider-hint"><i class="fa-solid fa-circle-info me-1"></i> Automatic tries another route if the first one does not respond.</p>
                                    </div>
                                    
                                    <div class="alert alert-warning py-2 px-3 small" id="noProviderWarning" style="display: none;">
                                        <i class="fa-solid fa-triangle-exclamation me-1"></i> No active network band supports the selected verification mode.
                                    </div>
                                    
                                    <div class="form-group mb-4" id="verificationTypeGroup" style="display: none;">
                                        <label for="verification_type" class="font-weight-600 mb-2 small text-muted">Verification Type</label>
                                        <select id="verification_type" name="verification_type" class="form-control">
                                            <!-- Populated dynamically via JS -->
                                        </select>
                                    </div>
                                @endif

                                <button type="submit" class="btn btn-primary btn-lg w-100" id="verify-btn">
                                    <i class="fa-solid fa-magnifying-glass me-2"></i> Verify Identity
                                </button>
                            </form>
                            <div id="ninResponseNotice" class="mt-3" style="display:none;"></div>

                            <!-- Result Section with Skeleton Loader -->
                            <div id="resultContainer" class="mt-4" style="display: none;">
                                <div id="skeletonLoader" style="display: none;">
                                    <div class="p-4 text-center">
                                        <div class="spinner-border text-primary mb-3" style="width: 3rem; height: 3rem;" role="status"></div>
                                        <p class="text-muted">Accessing NIMC Secure Gateway...</p>
                                    </div>
                                </div>

                                <div id="resultContent" class="fade-in">
                                    <!-- Result data injected here by JS -->
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- Sidebar -->
                    <div class="col-lg-4">
                        <div class="panel-card p-4 mb-4">
                            <h3 class="h6 fw-bold mb-3">Verification Tips</h3>
                            <ul class="list-unstyled small text-muted">
                                <li class="mb-2"><i class="fa-solid fa-circle-check text-success me-2"></i> Ensure the 11 digits are typed correctly.</li>
                                <li class="mb-2"><i class="fa-solid fa-circle-check text-success me-2"></i> Only verified records yield full data sets.</li>
                                <li class="mb-2"><i class="fa-solid fa-circle-check text-success me-2"></i> Your account will be charged only on success.</li>
                                <li class="mb-2"><i class="fa-solid fa-circle-check text-success me-2"></i> Failed lookups are automatically refunded.</li>
                            </ul>
                        </div>

                        <div class="panel-card p-4 mb-4">
                            <h3 class="h6 fw-bold mb-3">Lookup Modes</h3>
                            <div class="mode-info mb-3">
                                <strong class="text-white d-block mb-1"><i class="fa-solid fa-hashtag me-1 text-primary"></i> NIN Lookup</strong>
                                <span class="small text-muted">Verify directly using the 11-digit NIN number.</span>
                            </div>
                            <div class="mode-info mb-3">
                                <strong class="text-white d-block mb-1"><i class="fa-solid fa-phone me-1 text-success"></i> Phone Lookup</strong>
                                <span class="small text-muted">Look up NIN using the registered phone number: ₦{{ number_format($prices['phone'], 2) }}</span>
                            </div>
                            <div class="mode-info mb-3">
                                <strong class="text-white d-block mb-1"><i class="fa-solid fa-fingerprint me-1 text-warning"></i> Tracking ID</strong>
                                <span class="small text-muted">Retrieve NIN details via NIMC tracking ID: ₦{{ number_format($prices['tracking'], 2) }}</span>
                            </div>
                        </div>

                        <div class="kyc-banner">
                            <i class="fa-solid fa-bolt"></i>
                            <div class="kyc-text">
                                <strong>Developer APIs</strong>
                                <p>Integrate NIN verification into your own app.</p>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            <!-- ═══════════════ VAULT PANEL ═══════════════ -->
            <div id="panel-vault" class="main-panel" style="display: none;">
                <div class="panel-card p-4">
                    <h3 class="h6 fw-bold mb-4">NIN Verification History</h3>
                    <div class="table-responsive">
                        <table class="table admin-table">
                            <thead>
                                <tr>
                                    <th>Reference</th>
                                    <th>Name</th>
                                    <th>Identifier</th>
                                    <th>Date</th>
                                    <th class="text-end">Action</th>
                                </tr>
                            </thead>
                            <tbody>
                                @forelse($myResults as $res)
                                    <tr>
                                        <td><code class="text-primary">{{ $res->reference_id }}</code></td>
                                        <td>
                                            @php
                                                $fName = $res->response_data['firstname'] ?? 'N/A';
                                                $lName = $res->response_data['lastname'] ?? $res->response_data['surname'] ?? '';
                                                $fullName = trim($fName . ' ' . $lName);
                                                echo $fullName !== 'N/A' && strlen($fullName) > 4 ? substr($fullName, 0, 2) . '***' . substr($fullName, -2) : $fullName;
                                            @endphp
                                        </td>
                                        <td>
                                            @php
                                                $ident = $res->identifier;
                                                echo strlen($ident) > 6 ? substr($ident, 0, 3) . '****' . substr($ident, -3) : $ident;
                                            @endphp
                                        </td>
                                        <td>{{ $res->created_at->format('M d, Y') }}</td>
                                        <td class="text-end">
                                            @php
                                                $rd = is_array($res->response_data) ? $res->response_data : [];
                                                $safeKeys = ['nin','number','NIN','firstname','firstName','lastname','surname','lastName','middlename','middleName','gender','birthdate','dob','dateOfBirth','telephoneno','phone1','phone','residence_address','residence_AdressLine1','residenceAddressLine1','address','self_origin_state','state','self_origin_lga','lga','residence_state','residenceTown','residence_lga','maritalstatus','emplymentstatus','employment_status','religion','nationality','photo','image'];
                                                $safeResult = array_intersect_key($rd, array_flip($safeKeys));
                                            @endphp
                                            <button class="btn btn-xs btn-outline-primary" onclick='viewVaultResult(@json($safeResult), {{ $res->id }})'>
                                                <i class="fa fa-eye"></i> View
                                            </button>
                                            @if($res->id)
                                                @php
                                                    $ot = $res->response_data['_requested_output_type'] ?? 'premium_slip';
                                                    $allowed = ['standard_slip', 'regular_slip', 'premium_slip', 'vnin_slip'];
                                                    if (!in_array($ot, $allowed, true)) $ot = 'premium_slip';
                                                @endphp
                                                @if(in_array($res->service_type, ['nin_verification', 'nin_face_verification'], true))
                                                    <a href="{{ route('services.nin.slip', ['id' => $res->id, 'type' => $ot]) }}" class="btn btn-xs btn-outline-light ms-1">
                                                        <i class="fa fa-id-card"></i> Slip
                                                    </a>
                                                @endif
                                                <a href="{{ route('services.verification.report', $res->id) }}" class="btn btn-xs btn-outline-light ms-1">
                                                    <i class="fa fa-file-pdf"></i> Report PDF
                                                </a>
                                            @endif
                                        </td>
                                    </tr>
                                @empty
                                    <tr>
                                        <td colspan="6" class="text-center py-5">
                                            <div class="empty-state" style="opacity: 0.7;">
                                                <i class="fa-solid fa-box-open text-muted mb-3" style="font-size: 3rem;"></i>
                                                <h6 class="text-white fw-bold">No past checks yet</h6>
                                                <p class="text-muted small mb-0">No records found. Completed verifications will securely appear here.</p>
                                            </div>
                                        </td>
                                    </tr>
                                @endforelse
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>
@endsection

@push('styles')
<style>
    /* ── Service Header ── */
    .service-header-card { background: rgba(255,255,255,0.03); border: var(--border-glass); border-radius: 20px; padding: 24px; display: flex; align-items: center; gap: 20px; }
    .sh-icon { width: 60px; height: 60px; border-radius: 16px; display: flex; align-items: center; justify-content: center; font-size: 1.5rem; flex-shrink: 0; }
    .nin-bg { background: rgba(45,196,175, 0.1); color: #0E7C66; border: 1px solid rgba(45,196,175, 0.2); }
    .sh-text h1 { font-size: 1.5rem; font-weight: 800; margin: 0; }
    .sh-text p { margin: 4px 0 0; color: var(--clr-text-muted); font-size: 0.95rem; }
    .sh-badges { gap: 10px; }
    .badge-accent { background: rgba(255,255,255,0.05); border: var(--border-glass); padding: 6px 12px; border-radius: 50px; font-size: 0.75rem; font-weight: 600; color: var(--clr-text-muted); }

    /* ── Main Tabs (Verify / Vault) ── */
    .tab-strip { display: flex; gap: 0; border-bottom: 2px solid rgba(255,255,255,0.05); margin-bottom: 20px; }
    .s-tab { padding: 12px 25px; background: none; border: none; color: var(--clr-text-muted); font-weight: 600; font-size: 0.85rem; cursor: pointer; border-bottom: 2px solid transparent; transition: 0.3s; }
    .s-tab.active { color: #0E7C66; border-bottom-color: #0E7C66; }
    .main-panel { display: none; }
    .main-panel.active { display: block; }

    /* ── Lookup Mode Tabs (NIN / Phone / Tracking ID) ── */
    .nin-tabs {
        display: flex;
        gap: 8px;
        border-bottom: 1px solid rgba(255,255,255,0.06);
        padding-bottom: 12px;
        overflow-x: auto;
        -webkit-overflow-scrolling: touch;
        scroll-behavior: smooth;
        scrollbar-width: none;
    }
    .nin-tabs::-webkit-scrollbar { display: none; }
    .nin-tab {
        background: rgba(255,255,255,0.03);
        border: 1px solid rgba(255,255,255,0.08);
        border-radius: 999px;
        color: var(--clr-text-muted);
        font-size: 0.8rem;
        font-weight: 600;
        padding: 8px 16px;
        white-space: nowrap;
        transition: all 0.2s ease;
        cursor: pointer;
        display: inline-flex;
        align-items: center;
        min-height: 40px;
        /* Never let the strip squeeze a tab below its label width: tabs keep
           their natural pill size and the row scrolls horizontally instead
           (fixes the overlapping-circles layout seen on mobile, 2026-11-26). */
        flex: 0 0 auto;
    }
    .nin-tab:hover {
        background: rgba(255,255,255,0.06);
        color: #ffffff;
    }
    .nin-tab.active {
        background: rgba(45,196,175, 0.18);
        border-color: #0E7C66;
        color: #0E7C66;
        box-shadow: 0 2px 10px rgba(45,196,175, 0.25);
    }
    .nin-tab:disabled { opacity: 0.4; cursor: not-allowed; }

    /* ── Consent / Form ── */
    .consent-box { background: rgba(45,196,175, 0.05); border: 1px solid rgba(45,196,175, 0.2); border-radius: 12px; padding: 15px; display: flex; gap: 12px; font-size: 0.85rem; color: var(--clr-text-muted); }
    .consent-box i { color: #0E7C66; font-size: 1.2rem; flex-shrink: 0; }
    .panel-card { background: var(--clr-bg-card); backdrop-filter: blur(25px); border: var(--border-glass); border-radius: 20px; }
    .input-wrap { position: relative; display: flex; align-items: center; }
    .input-wrap i { position: absolute; left: 15px; color: var(--clr-text-muted); z-index: 1; }
    .input-wrap .form-control { padding-left: 45px !important; height: 50px; font-size: 1rem; }

    /* ── Output Type Cards ── */
    .output-type-cards {
        display: grid;
        grid-template-columns: repeat(auto-fill, minmax(140px, 1fr));
        gap: 10px;
    }
    .output-card {
        display: block;
        margin: 0;
        cursor: pointer;
    }
    .output-card-inner {
        background: rgba(255, 255, 255, 0.03);
        border: 1px solid rgba(255, 255, 255, 0.08);
        border-radius: 12px;
        padding: 10px 12px;
        display: flex;
        align-items: center;
        gap: 10px;
        transition: all 0.2s ease;
        min-height: 52px;
    }
    .output-card-inner i {
        font-size: 1.25rem;
        flex-shrink: 0;
    }
    .output-card-text strong {
        display: block;
        font-size: 0.8rem;
        color: #fff;
        line-height: 1.2;
    }
    .output-card-text small {
        display: block;
        font-size: 0.68rem;
        color: var(--clr-text-muted);
        line-height: 1.2;
    }
    .output-card.active .output-card-inner,
    .output-card input:checked + .output-card-inner {
        background: rgba(45,196,175, 0.16);
        border-color: #0E7C66;
        box-shadow: 0 0 0 1px #0E7C66;
    }

    /* ── Result Card ── */
    .result-card-nexus { background: rgba(255,255,255,0.02); border: var(--border-glass); border-radius: 18px; padding: 25px; }
    .result-avatar { width: 100px; height: 100px; border-radius: 12px; object-fit: cover; border: 2px solid var(--clr-primary); }
    .result-grid-nexus { display: grid; grid-template-columns: repeat(auto-fit, minmax(140px, 1fr)); gap: 15px; margin-top: 20px; }
    .rg-cell { background: rgba(255,255,255,0.03); padding: 12px; border-radius: 10px; border: 1px solid rgba(255,255,255,0.05); }
    .rg-cell span { display: block; font-size: 0.7rem; color: var(--clr-text-muted); text-transform: uppercase; letter-spacing: 0.5px; margin-bottom: 4px; }
    .rg-cell strong { font-size: 0.9rem; color: #fff; }
    .nin-slip-success-banner { background: rgba(34, 197, 94, 0.1); border: 1px solid rgba(34, 197, 94, 0.35); border-radius: 14px; padding: 16px 18px; }
    .badge-outline-primary { border: 1px solid rgba(45,196,175, 0.3); color: #0E7C66; background: transparent; font-size: 0.7rem; padding: 3px 8px; border-radius: 6px; }
    .mode-info { padding: 10px 12px; background: rgba(255,255,255,0.02); border: 1px solid rgba(255,255,255,0.05); border-radius: 10px; }

    /* ── Responsive Mobile Optimizations ── */
    @media (max-width: 768px) {
        .service-header-card {
            padding: 16px;
            gap: 14px;
            border-radius: 16px;
        }
        .sh-icon {
            width: 48px;
            height: 48px;
            font-size: 1.25rem;
            border-radius: 12px;
        }
        .sh-text h1 {
            font-size: 1.25rem;
        }
        .sh-text p {
            font-size: 0.85rem;
        }
        .panel-card {
            padding: 16px !important;
            border-radius: 16px;
        }
        .tab-strip {
            background: rgba(255,255,255,0.04);
            border-radius: 12px;
            padding: 4px;
            border: 1px solid rgba(255,255,255,0.08);
            gap: 4px;
        }
        .s-tab {
            flex: 1;
            padding: 10px 8px;
            text-align: center;
            border-radius: 8px;
            border: none !important;
            font-size: 0.82rem;
        }
        .s-tab.active {
            background: var(--clr-primary, #0E7C66);
            color: #ffffff;
            box-shadow: 0 4px 12px rgba(45,196,175, 0.35);
        }
        .output-type-cards {
            grid-template-columns: repeat(2, 1fr);
            gap: 8px;
        }
        .output-card-inner {
            padding: 8px 10px;
            min-height: 48px;
        }
        .output-card-inner i {
            font-size: 1.1rem;
        }
        .output-card-text strong {
            font-size: 0.75rem;
        }
        .output-card-text small {
            font-size: 0.65rem;
        }
        .result-card-nexus {
            padding: 16px !important;
            border-radius: 14px !important;
        }
        .result-header-wrap {
            flex-direction: column !important;
            text-align: center !important;
            gap: 12px !important;
        }
        .result-avatar {
            width: 80px !important;
            height: 80px !important;
            margin: 0 auto;
        }
        .result-grid-nexus {
            grid-template-columns: repeat(2, 1fr) !important;
            gap: 8px !important;
        }
        .rg-cell {
            padding: 8px 10px !important;
        }
        .rg-cell span {
            font-size: 0.65rem !important;
        }
        .rg-cell strong {
            font-size: 0.8rem !important;
            word-break: break-word;
        }
        .result-actions-wrap {
            flex-direction: column !important;
        }
        .result-actions-wrap .btn {
            width: 100% !important;
            min-height: 48px;
            display: flex;
            align-items: center;
            justify-content: center;
        }
        .table-responsive {
            -webkit-overflow-scrolling: touch;
        }
        .admin-table th, .admin-table td {
            padding: 10px 8px !important;
            font-size: 0.8rem !important;
        }
        .admin-table .btn-xs {
            padding: 4px 8px !important;
            font-size: 0.75rem !important;
        }
    }

    /* ── Print Media Optimization ── */
    @media print {
        body, html {
            background: #ffffff !important;
            color: #0D1B34 !important;
        }
        nav, header, footer, .sidebar, .navbar, .topbar,
        .service-header-card, .tab-strip, .nin-tabs,
        #searchPanel, #skeletonLoader, .alert, #noProviderWarning,
        .btn, button, a.btn, .border-top {
            display: none !important;
        }
        .container, .container-fluid, #panel-verify, #resultContainer, #resultContent {
            display: block !important;
            width: 100% !important;
            max-width: 100% !important;
            padding: 0 !important;
            margin: 0 !important;
        }
        .result-card-nexus {
            background: #ffffff !important;
            border: 1px solid #C2C6CC !important;
            border-radius: 12px !important;
            padding: 20px !important;
            color: #0D1B34 !important;
            box-shadow: none !important;
        }
        .result-card-nexus h4, .result-card-nexus strong {
            color: #0D1B34 !important;
        }
        .result-card-nexus p, .result-card-nexus span {
            color: #4A5467 !important;
        }
        .rg-cell {
            background: #F2FBFA !important;
            border: 1px solid #E2E4E7 !important;
        }
        .badge-accent {
            display: none !important;
        }
    }
</style>
@endpush

@push('scripts')
<script>
    const prices = @json($prices);
    const providerModes = @json($providerModes ?? []);
    let currentMode = @json($initialMode ?? 'nin');
    let currentPrice = prices.nin;

    function ninSubmitLabel(mode) {
        if (mode === 'validation') return '<i class="fa-solid fa-upload me-2"></i> Submit Validation';
        if (mode === 'validation_status') return '<i class="fa-solid fa-rotate me-2"></i> Check Status';
        return '<i class="fa fa-search me-2"></i> Verify Now';
    }

    function filterProvidersByMode(mode) {
        const providerSelect = document.getElementById('api_provider_id');
        const providerGroup = document.getElementById('providerSelectionGroup');
        const noProviderWarning = document.getElementById('noProviderWarning');
        const submitBtn = document.getElementById('verify-btn');
        
        if (!providerSelect) return;

        let availableCount = 0;
        
        const previousVal = providerSelect.value;
        
        Array.from(providerSelect.options).forEach(option => {
            if (option.value === '') return; // Skip placeholder
            
            const providerId = option.value;
            const supportedModes = providerModes[providerId] || [];
            
            if (supportedModes.includes(mode)) {
                option.style.display = '';
                availableCount++;
            } else {
                option.style.display = 'none';
            }
        });

        if (availableCount === 0 && submitBtn) {
            providerGroup.style.display = 'none';
            noProviderWarning.style.display = 'block';
            submitBtn.disabled = true;
            submitBtn.innerHTML = '<i class="fa fa-lock me-2"></i> Unavailable';
        } else {
            providerGroup.style.display = 'block';
            noProviderWarning.style.display = 'none';
            if (submitBtn) {
                submitBtn.disabled = false;
                submitBtn.innerHTML = ninSubmitLabel(mode);
            }
            
            // Validation and phone lookup default to the preferred route.
            if (['validation', 'validation_status', 'phone'].includes(mode)) {
                const preferred = Array.from(providerSelect.options).find(opt => {
                    if (opt.value === '' || opt.style.display === 'none') return false;
                    return opt.getAttribute('data-preferred') === '1';
                });
                if (preferred) {
                    providerSelect.value = preferred.value;
                }
            } else {
                const currentOpt = previousVal ? providerSelect.querySelector(`option[value="${previousVal}"]`) : null;
                if (previousVal && currentOpt && currentOpt.style.display !== 'none') {
                    providerSelect.value = previousVal;
                } else if (availableCount === 1) {
                    const availableOption = Array.from(providerSelect.options).find(opt => opt.style.display !== 'none' && opt.value !== '');
                    if (availableOption) {
                        providerSelect.value = availableOption.value;
                    }
                } else {
                    providerSelect.value = '';
                }
            }
        }
        
        // Trigger verification types update based on new selection (or reset)
        updateVerificationTypes();
    }

    function switchModeFromMobile(mode) {
        const btn = document.querySelector('.nin-tab[data-mode="' + mode + '"]');
        if (btn) {
            switchMode(mode, btn);
            try {
                btn.scrollIntoView({ behavior: 'smooth', inline: 'center', block: 'nearest' });
            } catch (e) {}
        }
    }

    function switchMode(mode, btn) {
        currentMode = mode;
        currentPrice = prices[mode] || prices.nin;
        document.getElementById('modeInput').value = mode;
        document.querySelectorAll('.nin-tab').forEach(t => t.classList.remove('active'));
        if (btn) btn.classList.add('active');

        // Sync mobile dropdown
        const mobileSelect = document.getElementById('mobileModeSelect');
        if (mobileSelect && mobileSelect.value !== mode) {
            mobileSelect.value = mode;
        }
        const mobileBadge = document.getElementById('mobilePriceBadge');
        if (mobileBadge) {
            mobileBadge.textContent = '₦' + Number(currentPrice).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
        }
        const label = document.getElementById('number-label');
        const input = document.getElementById('number');
        const icon = document.getElementById('number-icon');
        const identityFields = document.getElementById('identityFields');
        const numberGroup = document.getElementById('numberGroup');
        const selfieGroup = document.getElementById('selfieGroup');
        const selfieInput = document.getElementById('selfie');
        const shareCodeGroup = document.getElementById('shareCodeGroup');
        const shareCodeInput = document.getElementById('share_code');
        const shareReasonGroup = document.getElementById('shareReasonGroup');
        const shareReasonSelect = document.getElementById('share_reason');
        const shareReasonOtherGroup = document.getElementById('shareReasonOtherGroup');
        const shareReasonOtherInput = document.getElementById('share_reason_other');
        const requeryGroup = document.getElementById('requeryGroup');
        const requeryInput = document.getElementById('reference_id');
        const outputTypeGroup = document.getElementById('outputTypeGroup');
        const validationReasonGroup = document.getElementById('validationReasonGroup');
        const validationReason = document.getElementById('validation_reason');
        const fn = document.getElementById('firstname');
        const ln = document.getElementById('lastname');
        const gen = document.getElementById('gender');
        const db = document.getElementById('dob');

        if (fn) fn.required = false;
        if (ln) ln.required = false;
        if (gen) gen.required = false;
        if (db) db.required = false;

        const updateShareReasonOtherVisibility = () => {
            if (!shareReasonSelect || !shareReasonOtherGroup || !shareReasonOtherInput) return;
            const isOther = shareReasonSelect.value === 'other';
            shareReasonOtherGroup.style.display = isOther ? '' : 'none';
            shareReasonOtherInput.required = isOther;
        };
        if (shareReasonSelect) {
            shareReasonSelect.onchange = updateShareReasonOtherVisibility;
        }
        if (mode === 'phone') {
            numberGroup.style.display = '';
            selfieGroup.style.display = 'none';
            selfieInput.required = false;
            shareCodeGroup.style.display = 'none';
            shareCodeInput.required = false;
            if (shareReasonGroup) shareReasonGroup.style.display = 'none';
            if (shareReasonSelect) shareReasonSelect.required = false;
            if (shareReasonOtherGroup) shareReasonOtherGroup.style.display = 'none';
            if (shareReasonOtherInput) shareReasonOtherInput.required = false;
            requeryGroup.style.display = 'none';
            requeryInput.required = false;
            label.textContent = 'Phone Number';
            input.placeholder = 'Enter registered phone number';
            input.maxLength = 11;
            input.pattern = '\\d{11}';
            input.oninput = function() { this.value = this.value.replace(/[^0-9]/g, ''); };
            icon.className = 'fa-solid fa-phone';
            identityFields.style.display = 'none';
            if (outputTypeGroup) outputTypeGroup.style.display = '';
            if (validationReasonGroup) validationReasonGroup.style.display = 'none';
            if (validationReason) validationReason.required = false;
        } else if (mode === 'tracking') {
            numberGroup.style.display = '';
            selfieGroup.style.display = 'none';
            selfieInput.required = false;
            shareCodeGroup.style.display = 'none';
            shareCodeInput.required = false;
            if (shareReasonGroup) shareReasonGroup.style.display = 'none';
            if (shareReasonSelect) shareReasonSelect.required = false;
            if (shareReasonOtherGroup) shareReasonOtherGroup.style.display = 'none';
            if (shareReasonOtherInput) shareReasonOtherInput.required = false;
            requeryGroup.style.display = 'none';
            requeryInput.required = false;
            label.textContent = 'Tracking ID';
            input.placeholder = 'Enter NIMC tracking ID';
            input.maxLength = 25;
            input.pattern = '[A-Za-z0-9]+';
            input.oninput = function() { this.value = this.value.replace(/[^a-zA-Z0-9]/g, ''); };
            icon.className = 'fa-solid fa-fingerprint';
            identityFields.style.display = 'none';
            if (outputTypeGroup) outputTypeGroup.style.display = '';
            if (validationReasonGroup) validationReasonGroup.style.display = 'none';
            if (validationReason) validationReason.required = false;
        } else if (mode === 'validation') {
            numberGroup.style.display = '';
            selfieGroup.style.display = 'none';
            selfieInput.required = false;
            shareCodeGroup.style.display = 'none';
            shareCodeInput.required = false;
            if (shareReasonGroup) shareReasonGroup.style.display = 'none';
            if (shareReasonSelect) shareReasonSelect.required = false;
            if (shareReasonOtherGroup) shareReasonOtherGroup.style.display = 'none';
            if (shareReasonOtherInput) shareReasonOtherInput.required = false;
            requeryGroup.style.display = 'none';
            requeryInput.required = false;
            label.textContent = 'NIN to Validate';
            input.placeholder = 'Enter 11-digit NIN (record not found case)';
            input.maxLength = 11;
            input.pattern = '\\d{11}';
            input.oninput = function() { this.value = this.value.replace(/[^0-9]/g, ''); };
            icon.className = 'fa-solid fa-wrench';
            identityFields.style.display = 'none';
            if (outputTypeGroup) outputTypeGroup.style.display = 'none';
            if (validationReasonGroup) validationReasonGroup.style.display = '';
            if (validationReason) validationReason.required = true;
        } else if (mode === 'validation_status') {
            numberGroup.style.display = '';
            selfieGroup.style.display = 'none';
            selfieInput.required = false;
            shareCodeGroup.style.display = 'none';
            shareCodeInput.required = false;
            if (shareReasonGroup) shareReasonGroup.style.display = 'none';
            if (shareReasonSelect) shareReasonSelect.required = false;
            if (shareReasonOtherGroup) shareReasonOtherGroup.style.display = 'none';
            if (shareReasonOtherInput) shareReasonOtherInput.required = false;
            requeryGroup.style.display = 'none';
            requeryInput.required = false;
            label.textContent = 'NIN to Check Status';
            input.placeholder = 'Enter the NIN used for validation';
            input.maxLength = 11;
            input.pattern = '\\d{11}';
            input.oninput = function() { this.value = this.value.replace(/[^0-9]/g, ''); };
            icon.className = 'fa-solid fa-rotate';
            identityFields.style.display = 'none';
            if (outputTypeGroup) outputTypeGroup.style.display = 'none';
            if (validationReasonGroup) validationReasonGroup.style.display = 'none';
            if (validationReason) validationReason.required = false;
        } else if (mode === 'selfie') {
            numberGroup.style.display = '';
            selfieGroup.style.display = '';
            selfieInput.required = true;
            shareCodeGroup.style.display = 'none';
            shareCodeInput.required = false;
            if (shareReasonGroup) shareReasonGroup.style.display = 'none';
            if (shareReasonSelect) shareReasonSelect.required = false;
            if (shareReasonOtherGroup) shareReasonOtherGroup.style.display = 'none';
            if (shareReasonOtherInput) shareReasonOtherInput.required = false;
            requeryGroup.style.display = 'none';
            requeryInput.required = false;
            label.textContent = 'National Identification Number (NIN)';
            input.placeholder = 'Enter 11-digit NIN';
            input.maxLength = 11;
            input.pattern = '\\d{11}';
            input.oninput = function() { this.value = this.value.replace(/[^0-9]/g, ''); };
            icon.className = 'fa-regular fa-id-card';
            identityFields.style.display = 'none';
            if (outputTypeGroup) outputTypeGroup.style.display = '';
            if (validationReasonGroup) validationReasonGroup.style.display = 'none';
            if (validationReason) validationReason.required = false;
        } else if (mode === 'demographic') {
            numberGroup.style.display = 'none';
            input.required = false;
            selfieGroup.style.display = 'none';
            selfieInput.required = false;
            shareCodeGroup.style.display = 'none';
            shareCodeInput.required = false;
            if (shareReasonGroup) shareReasonGroup.style.display = 'none';
            if (shareReasonSelect) shareReasonSelect.required = false;
            if (shareReasonOtherGroup) shareReasonOtherGroup.style.display = 'none';
            if (shareReasonOtherInput) shareReasonOtherInput.required = false;
            requeryGroup.style.display = 'none';
            requeryInput.required = false;
            identityFields.style.display = '';
            if (fn) fn.required = true;
            if (ln) ln.required = true;
            if (gen) gen.required = true;
            if (db) db.required = true;
            if (outputTypeGroup) outputTypeGroup.style.display = '';
            if (validationReasonGroup) validationReasonGroup.style.display = 'none';
            if (validationReason) validationReason.required = false;
        } else if (mode === 'share_code') {
            numberGroup.style.display = 'none';
            selfieGroup.style.display = 'none';
            selfieInput.required = false;
            shareCodeGroup.style.display = '';
            shareCodeInput.required = true;
            if (shareReasonGroup) shareReasonGroup.style.display = '';
            if (shareReasonSelect) shareReasonSelect.required = true;
            updateShareReasonOtherVisibility();
            requeryGroup.style.display = 'none';
            requeryInput.required = false;
            identityFields.style.display = 'none';
            if (outputTypeGroup) outputTypeGroup.style.display = '';
            if (validationReasonGroup) validationReasonGroup.style.display = 'none';
            if (validationReason) validationReason.required = false;
        } else if (mode === 'requery') {
            numberGroup.style.display = 'none';
            selfieGroup.style.display = 'none';
            selfieInput.required = false;
            shareCodeGroup.style.display = 'none';
            shareCodeInput.required = false;
            if (shareReasonGroup) shareReasonGroup.style.display = 'none';
            if (shareReasonSelect) shareReasonSelect.required = false;
            if (shareReasonOtherGroup) shareReasonOtherGroup.style.display = 'none';
            if (shareReasonOtherInput) shareReasonOtherInput.required = false;
            requeryGroup.style.display = '';
            requeryInput.required = true;
            identityFields.style.display = 'none';
            if (outputTypeGroup) outputTypeGroup.style.display = '';
            if (validationReasonGroup) validationReasonGroup.style.display = 'none';
            if (validationReason) validationReason.required = false;
        } else {
            numberGroup.style.display = '';
            selfieGroup.style.display = 'none';
            selfieInput.required = false;
            shareCodeGroup.style.display = 'none';
            shareCodeInput.required = false;
            if (shareReasonGroup) shareReasonGroup.style.display = 'none';
            if (shareReasonSelect) shareReasonSelect.required = false;
            if (shareReasonOtherGroup) shareReasonOtherGroup.style.display = 'none';
            if (shareReasonOtherInput) shareReasonOtherInput.required = false;
            requeryGroup.style.display = 'none';
            requeryInput.required = false;
            label.textContent = 'National Identification Number (NIN)';
            input.placeholder = 'Enter 11-digit NIN';
            input.maxLength = 11;
            input.pattern = '\\d{11}';
            input.oninput = function() { this.value = this.value.replace(/[^0-9]/g, ''); };
            icon.className = 'fa-regular fa-id-card';
            identityFields.style.display = 'none';
            if (outputTypeGroup) outputTypeGroup.style.display = '';
            if (validationReasonGroup) validationReasonGroup.style.display = 'none';
            if (validationReason) validationReason.required = false;
        }
        input.required = !['demographic', 'share_code', 'requery'].includes(mode);
        document.getElementById('priceDisplay').textContent = '₦' + currentPrice.toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 });
        
        // Filter providers based on newly selected mode
        filterProvidersByMode(mode);
    }

    function switchMainPanel(panel, btn) {
        document.querySelectorAll('.main-panel').forEach(p => { p.style.display = 'none'; p.classList.remove('active'); });
        document.getElementById('panel-' + panel).style.display = 'block';
        document.getElementById('panel-' + panel).classList.add('active');
        document.querySelectorAll('.s-tab').forEach(t => t.classList.remove('active'));
        btn.classList.add('active');
    }

    function updateVerificationTypes() {
        const providerSelect = document.getElementById('api_provider_id');
        const typeGroup = document.getElementById('verificationTypeGroup');
        const typeSelect = document.getElementById('verification_type');
        
        if (!providerSelect || !typeSelect || !typeGroup) return;

        const selectedOption = providerSelect.options[providerSelect.selectedIndex];
        const typesData = selectedOption.getAttribute('data-types');
        
        typeSelect.innerHTML = '';
        
        if (!typesData || typesData === '[]' || typesData === '') {
            typeGroup.style.display = 'none';
            typeSelect.innerHTML = '<option value="">Standard</option>';
            return;
        }

        try {
            const types = JSON.parse(typesData);
            const typesArray = Object.values(types);
            
            if (typesArray.length > 0) {
                typeGroup.style.display = 'block';
                typesArray.forEach(type => {
                    const option = document.createElement('option');
                    option.value = type.type_key;
                    // Format price if available
                    const price = type.price ? ` - ₦${Number(type.price).toLocaleString()}` : '';
                    option.textContent = type.name + price;
                    typeSelect.appendChild(option);
                });
            } else {
                typeGroup.style.display = 'none';
                typeSelect.innerHTML = '<option value="">Standard</option>';
            }
        } catch (e) {
            console.error('Error parsing provider types', e);
            typeGroup.style.display = 'none';
        }
    }

    function viewVaultResult(data, id) {
        switchMainPanel('verify', document.querySelector('.s-tab'));
        displayResultWrapper({ status: true, data: data, result_id: id });
    }

    function ninExtractAjaxErrorMessage(xhr) {
        const j = xhr.responseJSON;
        if (j) {
            if (j.message) {
                return j.message;
            }
            if (j.errors && typeof j.errors === 'object') {
                const parts = [];
                Object.keys(j.errors).forEach(function (k) {
                    const v = j.errors[k];
                    if (Array.isArray(v)) {
                        parts.push(v.join(' '));
                    } else if (v) {
                        parts.push(String(v));
                    }
                });
                if (parts.length) {
                    return parts.join(' ');
                }
            }
        }
        if (xhr.status === 0) {
            return 'Network error. Check your connection and try again.';
        }
        return 'The request could not be completed. Please try again.';
    }

    function ninSetResponseNotice(type, message) {
        const notice = document.getElementById('ninResponseNotice');
        if (!notice) return;
        const kind = (type === 'success') ? 'success' : (type === 'warning' ? 'warning' : 'danger');
        const icon = kind === 'success'
            ? 'fa-circle-check'
            : (kind === 'warning' ? 'fa-triangle-exclamation' : 'fa-circle-xmark');
        notice.className = `alert alert-${kind} mt-3`;
        notice.innerHTML = `<i class="fa-solid ${icon} me-2"></i>${message || ''}`;
        notice.style.display = '';
    }

    function ninClearResponseNotice() {
        const notice = document.getElementById('ninResponseNotice');
        if (!notice) return;
        notice.style.display = 'none';
        notice.innerHTML = '';
        notice.className = 'mt-3';
    }

    function displayResultWrapper(res) {
        const data = res.data || {};
        const photo = data.photo || data.image;
        const photoSrc = photo
            ? (photo.startsWith('http') || photo.startsWith('data:') ? photo : 'data:image/jpeg;base64,' + photo)
            : 'https://ui-avatars.com/api/?name=' + (data.firstname || 'N') + '+' + (data.lastname || data.surname || 'A') + '&background=3b82f6&color=fff';
        const name = [data.firstname || data.firstName, data.middlename || data.middleName, data.lastname || data.surname || data.lastName].filter(Boolean).join(' ') || 'N/A';
        const nin = data.nin || data.number || data.NIN || 'N/A';
        let cells = '';
        const addCell = (label, val) => {
            if (val && val !== 'N/A' && val !== '' && val !== 'null') {
                cells += `<div class="rg-cell"><span>${label}</span><strong>${val}</strong></div>`;
            }
        };
        addCell('Gender', data.gender ? (data.gender === 'm' || data.gender === 'M' ? 'Male' : (data.gender === 'f' || data.gender === 'F' ? 'Female' : data.gender)) : null);
        addCell('Birth Date', data.birthdate || data.dob || data.dateOfBirth);
        addCell('Phone', data.telephoneno || data.phone1 || data.phone);
        addCell('Middle Name', data.middlename || data.middleName);
        addCell('Address', data.residence_address || data.residence_AdressLine1 || data.residenceAddressLine1 || data.address);
        addCell('State of Origin', data.self_origin_state || data.state);
        addCell('LGA of Origin', data.self_origin_lga || data.lga);
        addCell('Residence State', data.residence_state || data.residenceTown);
        addCell('Residence LGA', data.residence_lga);
        addCell('Marital Status', data.maritalstatus);
        addCell('Employment Status', data.emplymentstatus || data.employment_status);
        addCell('Religion', data.religion);
        addCell('Nationality', data.nationality);
        const resultId = res.result_id || (res.data ? (res.data.id || res.data.result_id) : null);
        const slipType = (res.output_type && ['standard_slip', 'regular_slip', 'premium_slip', 'vnin_slip'].includes(res.output_type)) ? res.output_type : 'premium_slip';
        const slipUrl = res.slip_url || (resultId ? `/services/identity/nin/slip/${resultId}/${slipType}` : null);

        let actionButtons = '';
        if (resultId || slipUrl) {
            actionButtons += `
                <button class="btn btn-success flex-grow-1" onclick="ninPrintSlip('${resultId || ''}', '${slipType}')">
                    <i class="fa-solid fa-print me-2"></i> Print Slip
                </button>
                <a class="btn btn-outline-light flex-grow-1" href="${slipUrl || ('/services/identity/nin/slip/' + resultId + '/' + slipType)}?download=1" target="_blank" rel="noopener">
                    <i class="fa-solid fa-file-pdf me-2"></i> Download Slip (PDF)
                </a>`;
        } else {
            actionButtons += `
                <button class="btn btn-outline flex-grow-1" onclick="window.print()">
                    <i class="fa-solid fa-print me-2"></i> Print
                </button>`;
        }
        if (res.report_url) {
            actionButtons += `<a class="btn btn-outline-light flex-grow-1" href="${res.report_url}"><i class="fa fa-file-pdf me-2"></i> Download Report</a>`;
        }
        actionButtons += `
            <button class="btn btn-primary flex-grow-1" onclick="window.location.reload()">
                <i class="fa-solid fa-magnifying-glass me-2"></i> New Search
            </button>`;
        const slipBanner = res.slip_url
            ? `<div class="nin-slip-success-banner mb-4">
                    <div class="d-flex align-items-start gap-3">
                        <i class="fa-solid fa-circle-check text-success mt-1"></i>
                        <div>
                            <strong class="text-white d-block mb-1">Verification successful</strong>
                            <p class="small mb-0 text-muted">Your record was verified. Use <strong class="text-white">Download Slip</strong> below to open the PDF. If nothing opens, allow pop-ups for this site or tap the button again.</p>
                        </div>
                    </div>
                </div>`
            : '';
        const html = `
            ${slipBanner}
            <div class="result-card-nexus animate__animated animate__fadeIn">
                <div class="result-header-wrap d-flex align-items-center gap-4 mb-4">
                    <img alt="" src="${photoSrc}" class="result-avatar" onerror="this.src='https://ui-avatars.com/api/?name=${data.firstname || 'N'}+${data.lastname || 'A'}&background=3b82f6&color=fff'">
                    <div class="result-identity-info">
                        <div class="badge-accent bg-success-light text-success mb-2 border-0"><i class="fa-solid fa-circle-check"></i> Identity Authenticated</div>
                        <h4 class="h5 fw-bold mb-1">${name}</h4>
                        <p class="text-muted small m-0">NIN: ${nin}</p>
                    </div>
                </div>
                <div class="result-grid-nexus">${cells}</div>
                <div class="result-actions-wrap mt-4 pt-3 border-top border-white-5 d-flex gap-2 gap-sm-3">
                    ${actionButtons}
                </div>
            </div>
        `;
        document.getElementById('searchPanel').querySelector('form').style.display = 'none';
        document.getElementById('resultContainer').style.display = 'block';
        document.getElementById('skeletonLoader').style.display = 'none';
        document.getElementById('resultContent').innerHTML = html;
        document.getElementById('resultContent').style.display = 'block';
    }

    function ninPrintSlip(resultId, type) {
        if (!resultId) {
            window.print();
            return;
        }
        type = type || 'premium_slip';
        const printUrl = `/services/identity/nin/slip/${resultId}/${type}?html=1&print=1`;
        const win = window.open(printUrl, '_blank', 'width=850,height=950,menubar=no,toolbar=no,location=no,status=no');
        if (!win || win.closed || typeof win.closed === 'undefined') {
            window.open(`/services/identity/nin/slip/${resultId}/${type}?inline=1`, '_blank');
        }
    }

    function ninShowSlipReadyModal(slipUrl, thenCallback) {
        const finish = function (r) {
            if (typeof thenCallback === 'function') {
                thenCallback(r || {});
            }
        };
        const openSlip = function () {
            if (slipUrl) {
                const win = window.open(slipUrl, '_blank');
                if (!win || win.closed || typeof win.closed === 'undefined') {
                    window.location.href = slipUrl;
                }
            }
        };
        if (typeof Swal !== 'undefined' && typeof Swal.fire === 'function') {
            Swal.fire({
                icon: 'success',
                title: 'Verification successful',
                html: '<p class="text-start small mb-0">Your NIN lookup completed successfully. Download the slip PDF when you are ready, or choose <strong>View details on page</strong> to see the summary first.</p>',
                confirmButtonText: 'Download slip (PDF)',
                showCancelButton: true,
                cancelButtonText: 'View details on page',
                allowOutsideClick: false,
                heightAuto: false,
                scrollbarPadding: true,
                background: '#0D1B34',
                color: '#fff',
                confirmButtonColor: '#0E7C66'
            }).then(function (r) {
                if (r.isConfirmed && slipUrl) {
                    openSlip();
                }
                finish(r);
            });
            return;
        }
        if (window.confirm('Verification successful. Open slip PDF in a new tab?')) {
            openSlip();
        }
        finish({ isConfirmed: false });
    }

    function ninRenderValidationSubmission(res) {
        const nin = (res.data && (res.data.nin || res.data.NIN)) ? (res.data.nin || res.data.NIN) : '';
        const resultId = res.result_id || '';
        const statusUrl = res.status_url || '';
        const html = `
            <div class="result-card-nexus animate__animated animate__fadeIn">
                <div class="result-header-wrap d-flex align-items-start gap-3 mb-3">
                    <i class="fa-solid fa-circle-check text-success mt-1 fa-lg"></i>
                    <div>
                        <div class="badge-accent bg-warning-light text-warning mb-2 border-0"><i class="fa-solid fa-hourglass-half"></i> Submitted</div>
                        <h4 class="h5 fw-bold mb-1">NIN Validation Submitted</h4>
                        <p class="text-muted small m-0">${res.message || 'Your validation request has been submitted. Please check status later.'}</p>
                    </div>
                </div>
                <div class="result-grid-nexus">
                    <div class="result-cell"><span class="cell-label">NIN</span><span class="cell-value">${nin || 'N/A'}</span></div>
                    <div class="result-cell"><span class="cell-label">Reference</span><span class="cell-value">${res.reference_id || 'N/A'}</span></div>
                </div>
                <div class="result-actions-wrap mt-4 pt-3 border-top border-white-5 d-flex gap-2 gap-sm-3">
                    <button class="btn btn-outline-light flex-grow-1" onclick="ninCheckValidationStatus('${statusUrl}', '${nin}', '${resultId}')">
                        <i class="fa-solid fa-rotate me-2"></i> Check Status
                    </button>
                    <button class="btn btn-outline-light flex-grow-1" onclick="switchMainPanel('vault', document.querySelectorAll('.s-tab')[1])">
                        <i class="fa-solid fa-box-archive me-2"></i> Past checks
                    </button>
                </div>
            </div>
        `;
        ninSetResponseNotice('success', res.message || 'Validation submitted successfully.');
        document.getElementById('searchPanel').querySelector('form').style.display = 'none';
        document.getElementById('resultContainer').style.display = 'block';
        document.getElementById('skeletonLoader').style.display = 'none';
        document.getElementById('resultContent').innerHTML = html;
        document.getElementById('resultContent').style.display = 'block';
    }

    function ninCheckValidationStatus(statusUrl, nin, resultId) {
        if (!statusUrl || !nin) return;
        $('#resultContainer').show();
        $('#skeletonLoader').show();
        $('#resultContent').hide().empty();
        $.ajax({
            url: statusUrl,
            method: 'POST',
            dataType: 'json',
            headers: {
                'Accept': 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
                'X-CSRF-TOKEN': document.querySelector('input[name=\"_token\"]').value
            },
            data: {
                nin,
                result_id: resultId || null
            },
            success: function (r) {
                $('#skeletonLoader').hide();
                if (!r.status) {
                    ninSetResponseNotice('error', r.message || 'Unable to fetch validation status.');
                    Swal.fire({
                        title: 'Status check failed',
                        text: r.message || 'Unable to fetch status.',
                        icon: 'error',
                        background: '#0D1B34',
                        color: '#fff'
                    });
                    $('#resultContainer').hide();
                    return;
                }
                ninSetResponseNotice('success', r.message || 'Validation status fetched.');
                const data = r.data || {};
                const statusText = data.status || (data['in-progress'] ? 'in-progress' : 'pending');
                const html = `
                    <div class="result-card-nexus animate__animated animate__fadeIn">
                        <div class="d-flex align-items-start gap-3 mb-3">
                            <i class="fa-solid fa-circle-info text-primary mt-1"></i>
                            <div>
                                <div class="badge-accent bg-warning-light text-warning mb-2 border-0"><i class="fa-solid fa-hourglass-half"></i> ${statusText}</div>
                                <h4 class="h5 fw-bold mb-1">Validation Status</h4>
                                <p class="text-muted small m-0">${r.message || 'Status fetched.'}</p>
                            </div>
                        </div>
                        <div class="result-grid-nexus">
                            <div class="result-cell"><span class="cell-label">NIN</span><span class="cell-value">${nin}</span></div>
                            <div class="result-cell"><span class="cell-label">Status</span><span class="cell-value">${statusText}</span></div>
                        </div>
                        <div class="mt-4 pt-3 border-top border-white-5 d-flex gap-3">
                            <button class="btn btn-outline-light flex-grow-1" onclick="ninCheckValidationStatus('${statusUrl}', '${nin}', '${resultId}')">
                                <i class="fa-solid fa-rotate me-2"></i> Refresh
                            </button>
                            <button class="btn btn-outline-light flex-grow-1" onclick="switchMainPanel('vault', document.querySelectorAll('.s-tab')[1])">
                                <i class="fa-solid fa-box-archive me-2"></i> Past checks
                            </button>
                        </div>
                    </div>
                `;
                document.getElementById('resultContainer').style.display = 'block';
                document.getElementById('resultContent').innerHTML = html;
                document.getElementById('resultContent').style.display = 'block';
            },
            error: function (xhr) {
                $('#skeletonLoader').hide();
                const msg = ninExtractAjaxErrorMessage(xhr);
                ninSetResponseNotice('error', msg);
                Swal.fire({
                    title: 'Status check failed',
                    text: msg,
                    icon: 'error',
                    background: '#0D1B34',
                    color: '#fff'
                });
                $('#resultContainer').hide();
            }
        });
    }

    $(document).ready(function() {
        $(document).on('change', 'input[name="output_type"]', function() {
            $('.output-card').removeClass('active');
            $(this).closest('.output-card').addClass('active');
        });
        @if(session('nin_slip_download_url'))
        window.setTimeout(function () {
            ninShowSlipReadyModal(@json(session('nin_slip_download_url')), function () {});
        }, 200);
        @endif

        const initialBtn = document.querySelector('.nin-tab[data-mode=\"' + currentMode + '\"]') || document.querySelector('.nin-tab[data-mode=\"nin\"]');
        if (initialBtn) {
            switchMode(currentMode, initialBtn);
        } else {
            filterProvidersByMode(currentMode);
        }
        
        $('#selfie').on('change', function() {
            const file = this.files && this.files[0] ? this.files[0] : null;
            if (!file) {
                $('#selfiePreviewWrap').hide();
                $('#selfiePreview').attr('src', '');
                return;
            }
            const url = URL.createObjectURL(file);
            $('#selfiePreview').attr('src', url);
            $('#selfiePreviewWrap').show();
        });

        $('#verifyForm').on('submit', function(e) {
            e.preventDefault();
            ninClearResponseNotice();
            let btn = $('#verify-btn');
            let originalText = btn.html();
            const title = currentMode === 'selfie' ? 'Confirm In-Person Verification' : 'Confirm NIN Lookup';
            Swal.fire({
                title,
                text: `A fee of ₦${currentPrice.toLocaleString()} will be charged from your wallet. Continue?`,
                icon: 'question',
                showCancelButton: true,
                confirmButtonColor: '#0E7C66',
                background: '#0D1B34',
                color: '#fff'
            }).then((result) => {
                if (result.isConfirmed) {
                    $('#resultContainer').show();
                    $('#skeletonLoader').show();
                    $('#resultContent').hide().empty();
                    btn.prop('disabled', true).html('<i class="fa fa-spinner fa-spin me-2"></i> Securing Connection...');
                    const formData = new FormData(this);
                    $.ajax({
                        url: $(this).attr('action'),
                        method: 'POST',
                        data: formData,
                        processData: false,
                        contentType: false,
                        dataType: 'json',
                        headers: {
                            'Accept': 'application/json',
                            'X-Requested-With': 'XMLHttpRequest'
                        },
                        success: function(response) {
                            $('#skeletonLoader').hide();
                            btn.prop('disabled', false).html(originalText);
                            if (response.status) {
                                ninSetResponseNotice('success', response.message || 'Request completed successfully.');
                                if (response.ui_state === 'validation_submitted') {
                                    if (typeof Swal !== 'undefined' && typeof Swal.close === 'function') {
                                        Swal.close();
                                    }
                                    ninRenderValidationSubmission(response);
                                    return;
                                }
                                const slipUrl = response.slip_url;

                                if (slipUrl) {
                                    $('#resultContainer').hide();
                                    if (typeof Swal !== 'undefined' && typeof Swal.close === 'function') {
                                        Swal.close();
                                    }
                                    window.setTimeout(function () {
                                        ninShowSlipReadyModal(slipUrl, function () {
                                            $('#resultContainer').show();
                                            displayResultWrapper(response);
                                        });
                                    }, 150);
                                } else {
                                    displayResultWrapper(response);
                                    if (typeof Swal !== 'undefined' && typeof Swal.fire === 'function') {
                                        Swal.fire({
                                            icon: 'success',
                                            title: 'Verification successful',
                                            text: response.message || 'Identity details are shown below.',
                                            confirmButtonColor: '#0E7C66',
                                            background: '#0D1B34',
                                            color: '#fff'
                                        });
                                    }
                                }
                            } else {
                                ninSetResponseNotice('error', response.message || 'Verification failed.');
                                $('#resultContainer').hide();
                                Swal.fire({
                                    title: 'Verification failed',
                                    text: response.message || 'The verification service could not complete this lookup. If your wallet was charged, a refund is processed automatically for failed verifications.',
                                    icon: 'error',
                                    background: '#0D1B34',
                                    color: '#fff'
                                });
                            }
                        },
                        error: function(xhr) {
                            $('#skeletonLoader').hide();
                            btn.prop('disabled', false).html(originalText);
                            const msg = ninExtractAjaxErrorMessage(xhr);
                            ninSetResponseNotice('error', msg);
                            Swal.fire({
                                title: xhr.status === 422 ? 'Invalid request' : 'Request failed',
                                text: msg,
                                icon: 'error',
                                background: '#0D1B34',
                                color: '#fff'
                            });
                            $('#resultContainer').hide();
                        }
                    });
                }
            });
        });
    });
</script>
@endpush
