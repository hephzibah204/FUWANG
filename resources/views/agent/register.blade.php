@extends('layouts.nexus')

@section('title', 'NIN Enrollment Agent Registration | ' . config('app.name'))
@section('public_wrapper_class', 'none')
@section('is_public_page', 'true')

@section('content')
<div class="agent-register-wrapper">
    <!-- Ambient Background Blobs -->
    <div class="bg-glow blob-1"></div>
    <div class="bg-glow blob-2"></div>

    <div class="container-fluid" style="max-width: 980px;">
        <!-- Header Section -->
        <div class="text-center mb-4">
            <div class="status-pill mb-3">
                <span class="status-dot"></span> Fuwa.NG Agent Network
            </div>
            <h1 class="brand-headline mb-2">NIN Enrollment Agent Registration</h1>
            <p class="text-muted lead mb-4" style="max-width: 680px; margin: 0 auto; font-size: 0.95rem;">
                National Identification Number (NIN) agent registration.
            </p>
            
            <div class="d-inline-flex gap-2 mb-4">
                <a href="{{ route('agent.landing') }}" class="btn btn-glass btn-sm rounded-pill px-3">
                    <i class="fa-solid fa-circle-info me-1 text-primary"></i> Program Overview
                </a>
                @auth
                    <a href="{{ route('dashboard') }}" class="btn btn-glass btn-sm rounded-pill px-3">
                        <i class="fa-solid fa-house me-1"></i> User Dashboard
                    </a>
                @else
                    <a href="{{ route('login') }}" class="btn btn-glass btn-sm rounded-pill px-3">
                        <i class="fa-solid fa-right-to-bracket me-1"></i> Log In
                    </a>
                @endauth
            </div>
        </div>

        <!-- Progress Stepper -->
        <x-nexus.stepper 
            :steps="[
                ['title' => 'Agent Identification', 'subtitle' => 'Basic info & roster link'],
                ['title' => 'Agency KYC', 'subtitle' => 'Upload CAC & Terminal info'],
                ['title' => 'Certification', 'subtitle' => 'NIMC compliance & launch']
            ]" 
            :currentStep="1" 
        />

        <!-- Alerts -->
        @if (session('success'))
            <div class="alert-banner alert-banner-success mb-4">
                <i class="fa-solid fa-circle-check me-2"></i> {{ session('success') }}
            </div>
        @endif

        @if (session('info'))
            <div class="alert-banner alert-banner-info mb-4">
                <i class="fa-solid fa-circle-info me-2"></i> {{ session('info') }}
            </div>
        @endif

        @if (session('error'))
            <div class="alert-banner alert-banner-danger mb-4">
                <i class="fa-solid fa-circle-exclamation me-2"></i> {{ session('error') }}
            </div>
        @endif

        @if ($errors->any())
            <div class="alert-banner alert-banner-danger mb-4">
                <div class="d-flex align-items-center justify-content-between flex-wrap gap-2">
                    <div>
                        <i class="fa-solid fa-circle-exclamation me-2"></i> {{ $errors->first() }}
                    </div>
                    @if(session('existing_account_login_url'))
                        <a href="{{ session('existing_account_login_url') }}" class="btn btn-sm btn-warning rounded-pill px-3 py-1 fw-bold text-dark text-decoration-none">
                            <i class="fa-solid fa-arrow-right-to-bracket me-1"></i> Log In Now
                        </a>
                    @endif
                </div>
            </div>
        @endif

        <!-- Main Form Card -->
        <div class="auth-card p-4 p-md-5 rounded-4 position-relative mx-auto" style="max-width: 850px; width: 100%;">
            <form action="{{ route('agent.register.submit') }}" method="POST" id="agentRegisterForm">
                @csrf

                <!-- Agent Category Selector -->
                @php $currentType = old('agent_type', $initialType ?? 'new'); @endphp
                <div class="mb-4">
                    <label class="form-label text-white fw-bold mb-3 d-flex align-items-center justify-content-between">
                        <span><i class="fa-solid fa-layer-group text-primary me-2"></i>Select Agent Category</span>
                        <span class="badge-accent">Step 1 of 2</span>
                    </label>

                    <div class="row g-3">
                        <div class="col-md-6">
                            <label id="cardTypeNew" class="category-card cursor-pointer w-100 {{ $currentType === 'new' ? 'active-new' : '' }}">
                                <input type="radio" name="agent_type" value="new" class="d-none" {{ $currentType === 'new' ? 'checked' : '' }} onchange="toggleAgentType('new')">
                                <div class="category-icon icon-new">
                                    <i class="fa-solid fa-user-plus"></i>
                                </div>
                                <div class="category-content">
                                    <div class="d-flex align-items-center justify-content-between mb-1">
                                        <strong class="category-title text-white">New Agent Registration</strong>
                                    </div>
                                    <p class="category-desc text-muted mb-0">Applying to join Fuwa.NG company enrollment ecosystem as a fresh agent.</p>
                                </div>
                            </label>
                        </div>

                        <div class="col-md-6">
                            <label id="cardTypeExisting" class="category-card cursor-pointer w-100 {{ $currentType === 'existing' ? 'active-existing' : '' }}">
                                <input type="radio" name="agent_type" value="existing" class="d-none" {{ $currentType === 'existing' ? 'checked' : '' }} onchange="toggleAgentType('existing')">
                                <div class="category-icon icon-existing">
                                    <i class="fa-solid fa-building-user"></i>
                                </div>
                                <div class="category-content">
                                    <div class="d-flex align-items-center justify-content-between mb-1">
                                        <strong class="category-title text-white">Existing Agent Profile</strong>
                                        <span class="badge-gold">Fast-Track</span>
                                    </div>
                                    <p class="category-desc text-muted mb-0">Already enrolled in company roster. Link your NIN license.</p>
                                </div>
                            </label>
                        </div>
                    </div>
                </div>

                <!-- Instant Autocomplete & Search for Existing Agents -->
                <div id="existingAgentSearchCard" class="mb-4 {{ $currentType === 'existing' ? '' : 'd-none' }}">
                    <div class="agent-lookup-box claim-card p-4 rounded-3">
                        <div class="d-flex align-items-center justify-content-between mb-2">
                            <label class="form-label text-white fw-bold mb-0">
                                <i class="fa-solid fa-magnifying-glass text-gold me-2"></i>Find & Link Your Pre-Approved Profile
                            </label>
                            <span class="badge-gold">Email, Phone or NIN</span>
                        </div>
                        <p class="text-muted small mb-3">
                            Enter your <strong>registered email, phone number or NIN</strong>. We will show your profile so you can confirm it is you, then send a verification code to the email or phone on file:
                        </p>

                        <div class="position-relative" id="autocompleteWrapper">
                            <div class="input-wrap">
                                <i class="fa-solid fa-search input-icon text-gold"></i>
                                <input type="text" id="preApprovedSearch" class="form-input text-white pe-5" placeholder="Email, phone number or NIN" autocomplete="off">
                                <button type="button" id="clearSearchBtn" class="btn-clear-search d-none" aria-label="Clear Search">
                                    <i class="fa-solid fa-xmark"></i>
                                </button>
                                <span id="searchSpinner" class="search-spinner d-none">
                                    <i class="fa-solid fa-spinner fa-spin text-gold"></i>
                                </span>
                            </div>

                            <!-- Autocomplete Dropdown -->
                            <div id="searchResults" class="autocomplete-dropdown d-none" role="listbox" aria-live="polite" aria-atomic="true"></div>
                        </div>

                        <!-- Instant Real-Time Validation Box: Verified -->
                        <div id="verifiedAgentBanner" class="verified-agent-banner mt-3 d-none">
                            <div class="d-flex align-items-center justify-content-between flex-wrap gap-3">
                                <div class="d-flex align-items-center gap-3">
                                    <div class="verified-check-icon">
                                        <i class="fa-solid fa-circle-check"></i>
                                    </div>
                                    <div>
                                        <div class="d-flex align-items-center gap-2">
                                            <strong id="verifiedAgentName" class="text-white"></strong>
                                            <span id="verifiedAgentCode" class="badge-gold font-monospace"></span>
                                            <span class="badge-emerald">✓ Pre-Approved</span>
                                        </div>
                                        <div id="verifiedAgentMeta" class="text-muted small mt-1"></div>
                                    </div>
                                </div>
                                <button type="button" id="changeAgentBtn" class="btn btn-outline-light btn-sm rounded-pill px-3">
                                    <i class="fa-solid fa-pen-to-square me-1"></i> Change
                                </button>
                            </div>
                            <div id="verifiedAgentOtpBox" class="mt-3 pt-2 border-top border-success border-opacity-25 d-none">
                                <div class="d-flex align-items-center justify-content-between flex-wrap gap-2">
                                    <div class="text-emerald small d-flex align-items-center gap-2">
                                        <i class="fa-solid fa-envelope-circle-check text-warning"></i>
                                        <span id="verifiedAgentOtpText">A 6-digit claim verification code has been dispatched to your email.</span>
                                    </div>
                                    <span class="badge bg-warning/20 text-warning border border-warning/30 rounded-pill px-2 py-0.5" style="font-size: 0.72rem;">Check Inbox &amp; Spam</span>
                                </div>
                            </div>
                        </div>

                        <!-- Instant Real-Time Validation Box: Unmatched Notice -->
                        <div id="unmatchedAgentNotice" class="unmatched-agent-notice mt-3 d-none">
                            <div class="d-flex align-items-start gap-2">
                                <i class="fa-solid fa-circle-info text-gold mt-1"></i>
                                <div>
                                    <strong class="text-white d-block">Name not found in pre-approved master roster</strong>
                                    <span class="text-muted small">
                                        You can still submit your registration! Your application will undergo standard administrative verification instead of instant fast-track approval.
                                    </span>
                                </div>
                            </div>
                        </div>

                        <!-- Company Agent Code & Email OTP Claim Section -->
                        <div class="mt-3 pt-3 border-top border-secondary border-opacity-25">
                            <div class="row g-3">
                                <div class="col-md-6">
                                    <div class="d-flex align-items-center justify-content-between mb-1">
                                        <label for="companyAgentCodeInput" class="text-white-50 small fw-bold mb-0">Agent Code</label>
                                        <span class="text-muted small" style="font-size: 0.75rem;">(Filled for you)</span>
                                    </div>
                                    <div class="input-wrap">
                                        <i class="fa-solid fa-id-badge input-icon text-muted"></i>
                                        <input type="text" id="companyAgentCodeInput" name="company_agent_code" class="form-input text-white" value="{{ old('company_agent_code') }}" placeholder="Filled when you select your name">
                                    </div>
                                </div>
                                <div class="col-md-6">
                                    <div class="d-flex align-items-center justify-content-between mb-1">
                                        <label for="claimOtpInput" class="text-white-50 small fw-bold mb-0">Profile Claim Verification OTP <span class="text-danger">*</span></label>
                                        <span class="badge bg-warning/20 text-warning" style="font-size: 0.72rem;">Email OTP</span>
                                    </div>
                                    <div class="otp-row">
                                        <div class="input-wrap flex-grow-1" style="position: relative;">
                                            <i class="fa-solid fa-key input-icon text-gold"></i>
                                            <input type="text" id="claimOtpInput" name="claim_otp" maxlength="6" inputmode="numeric" class="form-input text-white @error('claim_otp') is-invalid @enderror" value="{{ old('claim_otp') }}" placeholder="6-digit OTP" style="letter-spacing: 2px; font-weight: 700;">
                                        </div>
                                        <button type="button" id="sendOtpBtn" class="btn btn-warning fw-bold px-3 d-inline-flex align-items-center justify-content-center text-dark" style="font-size: 0.85rem; white-space: nowrap; border-radius: 12px; min-width: 120px;" disabled>
                                            <i class="fa-solid fa-paper-plane me-1"></i> <span id="sendOtpBtnText">Send OTP</span>
                                        </button>
                                    </div>
                                    <span id="otpStatusMsg" class="d-block small mt-1 text-muted" style="font-size: 0.75rem;">Find your profile above, confirm it is you, then tap Send OTP.</span>
                                    @error('claim_otp') <div class="text-danger small mt-1">{{ $message }}</div> @enderror
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Basic Identification Details -->
                <div class="form-section-header mb-3 pb-2 border-bottom border-secondary border-opacity-25 d-flex align-items-center justify-content-between">
                    <h5 class="text-white fw-bold mb-0"><i class="fa-solid fa-id-card text-primary me-2"></i>Identification & Contact Information</h5>
                    <span class="text-muted small">All fields required</span>
                </div>

                <div class="row g-3 mb-4">
                    <div class="col-md-6">
                        <label for="fullNameInput" class="form-label text-white small fw-bold">Full Name (Primary Name)</label>
                        <div class="input-wrap">
                            <i class="fa-solid fa-user input-icon"></i>
                            <input type="text" id="fullNameInput" name="full_name" class="form-input @error('full_name') is-invalid @enderror" value="{{ old('full_name', Auth::user()?->fullname) }}" required placeholder="Enter full name">
                        </div>
                        <small class="text-muted" style="font-size: 0.75rem;">Validated against NIMC database upon verification.</small>
                        @error('full_name') <div class="text-danger small mt-1">{{ $message }}</div> @enderror
                    </div>

                    <div class="col-md-6">
                        <label for="emailInput" class="form-label text-white small fw-bold">Email Address</label>
                        <div class="input-wrap">
                            <i class="fa-regular fa-envelope input-icon"></i>
                            <input type="text" id="emailInput" name="email" class="form-input @error('email') is-invalid @enderror" value="{{ old('email', Auth::user()?->email) }}" required placeholder="your.email@example.com">
                        </div>
                        <div id="emailMaskedNotice" class="d-none mt-1">
                            <span class="badge bg-warning/20 text-warning border border-warning/30 rounded-pill px-2 py-0.5" style="font-size: 0.72rem;">
                                <i class="fa-solid fa-shield-halved me-1"></i>Partially hidden for privacy (Claimed Profile)
                            </span>
                        </div>
                        @error('email')
                            <div class="text-danger small mt-1">
                                <i class="fa-solid fa-circle-exclamation me-1"></i> {{ $message }}
                            </div>
                            @if(session('existing_account_login_url'))
                                <div class="mt-2">
                                    <a href="{{ session('existing_account_login_url') }}" class="btn btn-sm btn-outline-warning rounded-pill px-3 py-1 fw-bold text-decoration-none">
                                        <i class="fa-solid fa-arrow-right-to-bracket me-1"></i> Log In to Existing Account
                                    </a>
                                </div>
                            @endif
                        @enderror
                    </div>

                    <div class="col-md-6">
                        <label for="phoneInput" class="form-label text-white small fw-bold">Phone Number</label>
                        <div class="input-wrap">
                            <i class="fa-solid fa-phone input-icon"></i>
                            <input type="text" id="phoneInput" name="phone_number" class="form-input @error('phone_number') is-invalid @enderror" value="{{ old('phone_number', Auth::user()?->number) }}" required placeholder="e.g. 08012345678">
                        </div>
                        <div id="phoneMaskedNotice" class="d-none mt-1">
                            <span class="badge bg-warning/20 text-warning border border-warning/30 rounded-pill px-2 py-0.5" style="font-size: 0.72rem;">
                                <i class="fa-solid fa-shield-halved me-1"></i>Partially hidden for privacy (Claimed Profile)
                            </span>
                        </div>
                        @error('phone_number') <div class="text-danger small mt-1">{{ $message }}</div> @enderror
                    </div>

                    @guest
                    <div class="col-md-6">
                        <label for="passwordInput" class="form-label text-white small fw-bold">Account Password <span class="text-danger">*</span></label>
                        <div class="input-wrap">
                            <i class="fa-solid fa-lock input-icon text-gold"></i>
                            <input type="password" id="passwordInput" name="password" class="form-input @error('password') is-invalid @enderror" required placeholder="Minimum 8 characters">
                        </div>
                        @error('password') <div class="text-danger small mt-1">{{ $message }}</div> @enderror
                    </div>

                    <div class="col-md-6">
                        <label for="passwordConfirmInput" class="form-label text-white small fw-bold">Confirm Password <span class="text-danger">*</span></label>
                        <div class="input-wrap">
                            <i class="fa-solid fa-lock input-icon text-gold"></i>
                            <input type="password" id="passwordConfirmInput" name="password_confirmation" class="form-input" required placeholder="Re-enter password">
                        </div>
                    </div>
                    @endguest

                    <div class="col-md-6">
                        <label for="ninInput" class="form-label text-white small fw-bold">NIN (National Identification Number - 11 Digits)</label>
                        <div class="input-wrap">
                            <i class="fa-solid fa-shield-halved input-icon text-primary"></i>
                            <input type="text" id="ninInput" name="nin" maxlength="11" class="form-input @error('nin') is-invalid @enderror" value="{{ old('nin') }}" required placeholder="11-digit NIN">
                        </div>
                        <small class="text-info" style="font-size: 0.75rem;"><i class="fa-solid fa-shield-check me-1"></i>Non-blocking: registration proceeds even if NIMC server is temporarily offline.</small>
                        @error('nin') <div class="text-danger small mt-1">{{ $message }}</div> @enderror
                    </div>

                    <div class="col-md-6">
                        <label for="bvnInput" class="form-label text-white small fw-bold">BVN (Bank Verification Number - 11 Digits)</label>
                        <div class="input-wrap">
                            <i class="fa-solid fa-building-columns input-icon"></i>
                            <input type="text" id="bvnInput" name="bvn" maxlength="11" class="form-input @error('bvn') is-invalid @enderror" value="{{ old('bvn') }}" required placeholder="11-digit BVN">
                        </div>
                        @error('bvn') <div class="text-danger small mt-1">{{ $message }}</div> @enderror
                    </div>

                    <div class="col-md-6">
                        <label for="stateInput" class="form-label text-white small fw-bold">State of Residence / Station</label>
                        <div class="input-wrap">
                            <i class="fa-solid fa-location-dot input-icon"></i>
                            <input type="text" id="stateInput" name="state" class="form-input @error('state') is-invalid @enderror" value="{{ old('state') }}" required placeholder="e.g. Lagos">
                        </div>
                        @error('state') <div class="text-danger small mt-1">{{ $message }}</div> @enderror
                    </div>

                    <div class="col-md-6">
                        <label for="residentialAddressInput" class="form-label text-white small fw-bold">Residential Address</label>
                        <div class="input-wrap align-items-start">
                            <i class="fa-solid fa-house input-icon mt-1"></i>
                            <textarea id="residentialAddressInput" name="residential_address" rows="2" class="form-input @error('residential_address') is-invalid @enderror" required placeholder="Full residential home address" style="resize: none;">{{ old('residential_address') }}</textarea>
                        </div>
                        @error('residential_address') <div class="text-danger small mt-1">{{ $message }}</div> @enderror
                    </div>

                    <div class="col-md-6">
                        <label for="officeAddressInput" class="form-label text-white small fw-bold">Office / Station Center Address</label>
                        <div class="input-wrap align-items-start">
                            <i class="fa-solid fa-building input-icon mt-1"></i>
                            <textarea id="officeAddressInput" name="office_address" rows="2" class="form-input @error('office_address') is-invalid @enderror" required placeholder="Full station / office location address" style="resize: none;">{{ old('office_address') }}</textarea>
                        </div>
                        @error('office_address') <div class="text-danger small mt-1">{{ $message }}</div> @enderror
                    </div>
                </div>

                <!-- Hardware & Terminal Equipment -->
                <div class="form-section-header mb-3 pb-2 border-bottom border-secondary border-opacity-25">
                    <h5 class="text-white fw-bold mb-0"><i class="fa-solid fa-microchip text-primary me-2"></i>Hardware & Machine Terminal</h5>
                </div>

                <div class="row g-3 mb-4">
                    <div class="col-md-6" id="hasMachineSelectBox">
                        <label class="form-label text-white small fw-bold">Do you have physical machine(s) to carry out enrollments? <span class="text-danger">*</span></label>
                        <div class="input-wrap">
                            <i class="fa-solid fa-laptop input-icon"></i>
                            <select name="has_machine" id="hasMachineSelect" class="form-input text-white" onchange="toggleMachineIMEI(this.value)" style="background: transparent;">
                                <option value="1" {{ old('has_machine', '1') === '1' ? 'selected' : '' }} class="text-dark">Yes, I have physical enrollment hardware/terminal</option>
                                <option value="0" {{ old('has_machine') === '0' ? 'selected' : '' }} class="text-dark">No, I do not have an enrollment device</option>
                            </select>
                        </div>
                    </div>

                    <div class="col-md-6" id="imeiBox">
                        <label for="machineImeiInput" class="form-label text-white small fw-bold">Machine IMEI / Device Terminal ID <span class="text-danger">*</span></label>
                        <div class="input-wrap">
                            <i class="fa-solid fa-barcode input-icon"></i>
                            <input type="text" id="machineImeiInput" name="machine_imei" class="form-input @error('machine_imei') is-invalid @enderror" value="{{ old('machine_imei') }}" required placeholder="Enter machine IMEI (e.g. 864201041234567)">
                        </div>
                        <small class="text-muted" style="font-size: 0.75rem;">Enter your enrollment terminal IMEI / Serial. <span class="text-white">Dial <strong>*#06#</strong> on the device to see its IMEI</span>, it will show on the screen.</small>
                        @error('machine_imei') <div class="text-danger small mt-1">{{ $message }}</div> @enderror
                    </div>

                    <!-- No-Device Info Notice (registration is allowed without a machine) -->
                    <div class="col-12 mt-2 {{ old('has_machine') === '0' ? '' : 'd-none' }}" id="noDeviceErrorNotice">
                        <div class="alert border-0 rounded-3 p-3 text-white mb-0" style="background: rgba(59, 130, 246, 0.12); border: 1px solid rgba(59, 130, 246, 0.35) !important;">
                            <div class="d-flex align-items-start gap-3">
                                <div class="rounded-circle p-2 d-flex align-items-center justify-content-center bg-primary text-white flex-shrink-0" style="width: 38px; height: 38px;">
                                    <i class="fa-solid fa-circle-info fs-6"></i>
                                </div>
                                <div>
                                    <strong class="d-block text-primary mb-1" style="font-size: 0.95rem;">No Device Yet? You Can Still Register</strong>
                                    <p class="text-white-50 small mb-2">
                                        You do not need an enrollment device to register as an agent. Complete your registration now and add your machine IMEI later, once you get an approved terminal.
                                    </p>
                                    <div class="d-flex flex-wrap gap-2 align-items-center">
                                        <span class="badge bg-dark text-info border border-info border-opacity-25 rounded-pill px-3 py-1 text-2xs">
                                            <i class="fa-solid fa-circle-info me-1"></i>Good to know
                                        </span>
                                        <span class="small text-white-50">
                                            If you already have a device, select "Yes" above and dial <strong class="text-white">*#06#</strong> on it to see the IMEI. Questions? Contact <a href="mailto:support@fuwa.ng" class="text-warning text-decoration-underline fw-bold">support@fuwa.ng</a>.
                                        </span>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Info Box -->
                <div class="info-callout p-3 rounded-3 mb-4">
                    <div class="d-flex align-items-start gap-2">
                        <i class="fa-solid fa-circle-info text-primary mt-1"></i>
                        <div>
                            <strong class="text-white">Next Step: Agency KYC Documents</strong>
                            <p class="text-muted small mb-0">After submitting your identification details, you will be guided to upload your Utility Bill, Passport Photo and pictures of your shop or office, provide your bank account details, and accept NIMC Code of Conduct compliance. A CAC document is optional.</p>
                        </div>
                    </div>
                </div>

                <!-- Submit Button -->
                <div class="mt-4 pt-2">
                    <button type="submit" id="submitBtn" class="btn btn-primary btn-full py-3">
                        <span>Continue to Agency KYC Portal</span>
                        <i class="fa-solid fa-arrow-right ms-2"></i>
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>
@endsection

@push('styles')
<style>
    .agent-register-wrapper {
        position: relative;
        min-height: calc(100vh - 120px);
        padding: 1.5rem 1.5rem;
    }

    /* Reduce outer padding when inside authenticated dashboard */
    @media (min-width: 992px) {
        .dashboard-content {
            padding: 0 !important;
        }
        .agent-register-wrapper {
            padding: 2rem 2.5rem;
        }
    }

    @media (max-width: 767.98px) {
        .agent-register-wrapper {
            padding: 1rem 0.75rem;
        }
        .agent-lookup-box {
            padding: 1.25rem 1rem !important;
        }
        .category-card {
            padding: 14px 14px !important;
            gap: 12px !important;
        }
        .category-icon {
            width: 38px !important;
            height: 38px !important;
            font-size: 1.1rem !important;
        }
        .category-title {
            font-size: 0.92rem !important;
        }
        .category-desc {
            font-size: 0.78rem !important;
        }
        .form-input {
            font-size: 0.9rem !important;
            padding: 0.75rem 1rem 0.75rem 2.6rem !important;
        }
        .input-icon {
            left: 0.9rem !important;
        }
        .btn-full {
            font-size: 0.95rem !important;
            padding: 0.85rem 1rem !important;
        }
    }

    /* Category Cards - Clean Glassmorphic, No Solid Yellow */
    .category-card {
        background: rgba(255, 255, 255, 0.02);
        border: 1px solid rgba(255, 255, 255, 0.08);
        border-radius: 16px;
        padding: 18px 20px;
        display: flex;
        align-items: flex-start;
        gap: 16px;
        transition: all 0.3s ease;
        position: relative;
    }

    .category-card:hover {
        background: rgba(255, 255, 255, 0.04);
        border-color: rgba(255, 255, 255, 0.15);
        transform: translateY(-2px);
    }

    .category-card.active-new {
        background: rgba(59, 130, 246, 0.08) !important;
        border-color: var(--clr-primary, #3b82f6) !important;
        box-shadow: 0 0 20px rgba(59, 130, 246, 0.15);
    }

    .category-card.active-existing {
        background: rgba(245, 158, 11, 0.06) !important;
        border-color: rgba(245, 158, 11, 0.5) !important;
        box-shadow: 0 0 20px rgba(245, 158, 11, 0.12);
    }

    .category-icon {
        width: 44px;
        height: 44px;
        border-radius: 12px;
        display: flex;
        align-items: center;
        justify-content: center;
        font-size: 1.25rem;
        flex-shrink: 0;
    }

    .icon-new {
        background: rgba(59, 130, 246, 0.12);
        color: var(--clr-primary, #3b82f6);
    }

    .icon-existing {
        background: rgba(245, 158, 11, 0.12);
        color: #fbbf24;
    }

    .category-title {
        font-size: 0.98rem;
        font-weight: 700;
    }

    .category-desc {
        font-size: 0.82rem;
        line-height: 1.4;
    }

    /* Badges - Subtle translucent pills, NO solid neon yellow */
    .badge-gold {
        background: rgba(245, 158, 11, 0.15);
        color: #fbbf24;
        border: 1px solid rgba(245, 158, 11, 0.3);
        padding: 3px 10px;
        border-radius: 20px;
        font-size: 0.75rem;
        font-weight: 600;
        letter-spacing: 0.3px;
        display: inline-flex;
        align-items: center;
    }

    .badge-emerald {
        background: rgba(16, 185, 129, 0.15);
        color: #34d399;
        border: 1px solid rgba(16, 185, 129, 0.3);
        padding: 3px 10px;
        border-radius: 20px;
        font-size: 0.75rem;
        font-weight: 600;
    }

    .text-gold {
        color: #fbbf24 !important;
    }

    /* Agent Lookup Box - Elegant dark card with subtle gold accent border */
    .agent-lookup-box {
        background: rgba(15, 23, 42, 0.75);
        border: 1px solid rgba(245, 158, 11, 0.3);
        box-shadow: 0 10px 30px rgba(0, 0, 0, 0.4);
    }

    .btn-clear-search {
        position: absolute;
        right: 14px;
        top: 50%;
        transform: translateY(-50%);
        background: none;
        border: none;
        color: #94a3b8;
        cursor: pointer;
        padding: 4px 8px;
        font-size: 1rem;
        z-index: 5;
    }

    .btn-clear-search:hover {
        color: #fff;
    }

    .search-spinner {
        position: absolute;
        right: 40px;
        top: 50%;
        transform: translateY(-50%);
        z-index: 5;
    }

    /* Autocomplete Dropdown */
    .autocomplete-dropdown {
        position: absolute;
        top: 100%;
        left: 0;
        right: 0;
        margin-top: 6px;
        background: #0b1120;
        border: 1px solid rgba(245, 158, 11, 0.3);
        border-radius: 14px;
        box-shadow: 0 15px 35px rgba(0, 0, 0, 0.7);
        max-height: 280px;
        overflow-y: auto;
        z-index: 1060;
    }

    .autocomplete-item {
        padding: 12px 16px;
        border-bottom: 1px solid rgba(255, 255, 255, 0.05);
        cursor: pointer;
        display: flex;
        align-items: center;
        justify-content: space-between;
        transition: all 0.2s ease;
    }

    .autocomplete-item:last-child {
        border-bottom: none;
    }

    .autocomplete-item:hover,
    .autocomplete-item.selected {
        background: rgba(255, 255, 255, 0.06);
    }

    .agent-avatar-chip {
        width: 36px;
        height: 36px;
        border-radius: 50%;
        background: rgba(245, 158, 11, 0.15);
        color: #fbbf24;
        font-weight: 700;
        font-size: 0.85rem;
        display: flex;
        align-items: center;
        justify-content: center;
        flex-shrink: 0;
    }

    .badge-gold {
        background: rgba(245, 158, 11, 0.15);
        color: #fbbf24;
        border: 1px solid rgba(245, 158, 11, 0.3);
        border-radius: 9999px;
        padding: 2px 10px;
        font-size: 0.75rem;
        font-weight: 600;
        display: inline-flex;
        align-items: center;
    }

    .badge-select-pill {
        background: rgba(59, 130, 246, 0.15);
        color: #60a5fa;
        border: 1px solid rgba(59, 130, 246, 0.3);
        border-radius: 9999px;
        padding: 3px 10px;
        font-size: 0.75rem;
        font-weight: 600;
        transition: all 0.2s ease;
    }

    .autocomplete-item:hover .badge-select-pill {
        background: #3b82f6;
        color: #ffffff;
    }

    /* Verified Banner - Soft dark emerald card */
    .verified-agent-banner {
        background: rgba(16, 185, 129, 0.08);
        border: 1px solid rgba(16, 185, 129, 0.25);
        border-radius: 12px;
        padding: 14px 18px;
    }

    .verified-check-icon {
        width: 38px;
        height: 38px;
        border-radius: 50%;
        background: rgba(16, 185, 129, 0.15);
        color: #10b981;
        display: flex;
        align-items: center;
        justify-content: center;
        font-size: 1.25rem;
        flex-shrink: 0;
    }

    /* Unmatched Notice */
    .unmatched-agent-notice {
        background: rgba(245, 158, 11, 0.06);
        border: 1px solid rgba(245, 158, 11, 0.2);
        border-radius: 12px;
        padding: 12px 16px;
    }

    /* Info Callout */
    .info-callout {
        background: rgba(255, 255, 255, 0.03);
        border: 1px solid rgba(255, 255, 255, 0.08);
    }

    .btn-glass {
        background: rgba(255, 255, 255, 0.04);
        border: 1px solid rgba(255, 255, 255, 0.1);
        color: #cbd5e1;
        transition: all 0.2s ease;
    }

    .btn-glass:hover {
        background: rgba(255, 255, 255, 0.08);
        color: #fff;
        border-color: rgba(255, 255, 255, 0.2);
    }
</style>
@endpush

@push('scripts')
<script nonce="{{ $cspNonce ?? '' }}">
function toggleAgentType(type) {
    const searchCard = document.getElementById('existingAgentSearchCard');
    const cardNew = document.getElementById('cardTypeNew');
    const cardExisting = document.getElementById('cardTypeExisting');

    if (type === 'existing') {
        searchCard.classList.remove('d-none');
        if (cardExisting) cardExisting.className = 'category-card cursor-pointer w-100 active-existing';
        if (cardNew) cardNew.className = 'category-card cursor-pointer w-100';
    } else {
        searchCard.classList.add('d-none');
        if (cardNew) cardNew.className = 'category-card cursor-pointer w-100 active-new';
        if (cardExisting) cardExisting.className = 'category-card cursor-pointer w-100';
    }
}

function toggleMachineIMEI(val) {
    const box = document.getElementById('imeiBox');
    const input = document.getElementById('machineImeiInput');
    const notice = document.getElementById('noDeviceErrorNotice');
    const submitBtn = document.getElementById('submitBtn');

    if (val === '1') {
        if (box) box.classList.remove('d-none');
        if (input) {
            input.required = true;
        }
        if (notice) notice.classList.add('d-none');
        if (submitBtn) {
            submitBtn.classList.remove('btn-secondary');
            submitBtn.classList.add('btn-primary');
            submitBtn.innerHTML = '<span>Continue to Agency KYC Portal</span><i class="fa-solid fa-arrow-right ms-2"></i>';
        }
    } else {
        if (box) box.classList.add('d-none');
        if (input) {
            input.required = false;
            input.value = '';
        }
        if (notice) notice.classList.remove('d-none');
        if (submitBtn) {
            // No machine is fine: registration stays open (owner's ruling, 2026-11-27).
            submitBtn.classList.remove('btn-secondary');
            submitBtn.classList.add('btn-primary');
            submitBtn.innerHTML = '<span>Continue to Agency KYC Portal</span><i class="fa-solid fa-arrow-right ms-2"></i>';
        }
    }
}

document.addEventListener('DOMContentLoaded', function () {
    const searchInput = document.getElementById('preApprovedSearch');
    const resultsContainer = document.getElementById('searchResults');
    const clearBtn = document.getElementById('clearSearchBtn');
    const spinner = document.getElementById('searchSpinner');
    const codeInput = document.getElementById('companyAgentCodeInput');
    const nameInput = document.getElementById('fullNameInput');
    const emailInput = document.getElementById('emailInput');
    const phoneInput = document.getElementById('phoneInput');
    const verifiedBanner = document.getElementById('verifiedAgentBanner');
    const verifiedName = document.getElementById('verifiedAgentName');
    const verifiedCode = document.getElementById('verifiedAgentCode');
    const verifiedMeta = document.getElementById('verifiedAgentMeta');
    const changeBtn = document.getElementById('changeAgentBtn');
    const unmatchedNotice = document.getElementById('unmatchedAgentNotice');
    const form = document.getElementById('agentRegisterForm');
    const submitBtn = document.getElementById('submitBtn');

    if (!searchInput || !resultsContainer) return;

    let debounceTimer = null;
    let selectedIndex = -1;
    let currentResults = [];

    const sendOtpBtn = document.getElementById('sendOtpBtn');
    const sendOtpBtnText = document.getElementById('sendOtpBtnText');
    const otpStatusMsg = document.getElementById('otpStatusMsg');
    const verifiedOtpBox = document.getElementById('verifiedAgentOtpBox');
    const verifiedOtpText = document.getElementById('verifiedAgentOtpText');
    const initialEmail = emailInput ? emailInput.value : '';
    const initialPhone = phoneInput ? phoneInput.value : '';
    let cooldownTimer = null;
    let cooldownRemaining = 0;

    function startCooldown(seconds) {
        cooldownRemaining = seconds;
        if (cooldownTimer) clearInterval(cooldownTimer);
        if (sendOtpBtn) sendOtpBtn.disabled = true;
        
        function updateBtn() {
            if (cooldownRemaining > 0) {
                if (sendOtpBtnText) sendOtpBtnText.textContent = `Resend (${cooldownRemaining}s)`;
                if (sendOtpBtn) {
                    sendOtpBtn.disabled = true;
                    sendOtpBtn.innerHTML = `<i class="fa-solid fa-clock me-1"></i> <span id="sendOtpBtnText">Resend (${cooldownRemaining}s)</span>`;
                }
                cooldownRemaining--;
            } else {
                clearInterval(cooldownTimer);
                if (sendOtpBtn) {
                    sendOtpBtn.disabled = false;
                    sendOtpBtn.innerHTML = `<i class="fa-solid fa-arrows-rotate me-1"></i> <span id="sendOtpBtnText">Resend OTP</span>`;
                }
            }
        }
        updateBtn();
        cooldownTimer = setInterval(updateBtn, 1000);
    }

    function dispatchOtp(code, autoTrigger = false) {
        if (!code) {
            if (otpStatusMsg) {
                otpStatusMsg.className = 'd-block small mt-1 text-danger';
                otpStatusMsg.textContent = 'Please enter or select an agent code first.';
            }
            return;
        }

        if (sendOtpBtn) {
            sendOtpBtn.disabled = true;
            sendOtpBtn.innerHTML = '<i class="fa-solid fa-spinner fa-spin me-1"></i> <span>Sending...</span>';
        }

        if (otpStatusMsg) {
            otpStatusMsg.className = 'd-block small mt-1 text-info';
            otpStatusMsg.innerHTML = '<i class="fa-solid fa-paper-plane me-1"></i> Dispatching verification code to your registered email...';
        }

        if (verifiedOtpBox) {
            verifiedOtpBox.classList.remove('d-none');
            if (verifiedOtpText) {
                verifiedOtpText.innerHTML = '<i class="fa-solid fa-spinner fa-spin me-1"></i> Dispatching 6-digit verification code to your registered email...';
            }
        }

        const tokenMeta = document.querySelector('meta[name="csrf-token"]');
        const csrfTokenVal = tokenMeta ? tokenMeta.getAttribute('content') : '{{ csrf_token() }}';

        fetch(`{{ route('agent.send_claim_otp') }}`, {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'X-CSRF-TOKEN': csrfTokenVal,
                'Accept': 'application/json'
            },
            body: JSON.stringify({ company_agent_code: code })
        })
        .then(async res => {
            let data = {};
            try {
                data = await res.json();
            } catch (e) {
                // not json response
            }

            if (res.status === 419) {
                data.message = "Your session has expired. Please refresh the page and try again.";
            } else if (res.status === 429) {
                data.message = "Too many OTP requests. Please wait a minute before requesting another code.";
            } else if (!res.ok && !data.message) {
                data.message = (data.error && data.error.message)
                    || (data.error && data.error.debug_message)
                    || (data.errors ? Object.values(data.errors).flat().join(' ') : null)
                    || `Server returned error (${res.status}). Please try again.`;
            }

            if (!res.ok && data.ok === undefined) data.ok = false;
            return data;
        })
        .then(data => {
            if (data.ok) {
                const masked = data.masked_email || 'your email';
                if (otpStatusMsg) {
                    otpStatusMsg.className = 'd-block small mt-1 text-emerald';
                    otpStatusMsg.innerHTML = `<i class="fa-solid fa-circle-check text-emerald me-1"></i> ${data.message} Check your inbox or spam folder.`;
                }
                if (verifiedOtpBox) {
                    verifiedOtpBox.classList.remove('d-none');
                    if (verifiedOtpText) {
                        verifiedOtpText.innerHTML = `<i class="fa-solid fa-circle-check text-emerald me-1"></i> 6-digit claim verification code sent to <strong>${masked}</strong>! Check your inbox or spam folder.`;
                    }
                }
                startCooldown(data.cooldown_seconds || 60);

                const otpInput = document.getElementById('claimOtpInput');
                if (otpInput) {
                    otpInput.focus();
                }
            } else {
                const errorMsg = data.message 
                    || (data.error && data.error.message)
                    || (data.error && data.error.debug_message)
                    || 'Failed to dispatch verification OTP. Please try again.';

                if (otpStatusMsg) {
                    otpStatusMsg.className = 'd-block small mt-1 text-danger';
                    otpStatusMsg.textContent = errorMsg;
                }
                if (verifiedOtpBox && verifiedOtpText) {
                    verifiedOtpText.innerHTML = `<span class="text-danger"><i class="fa-solid fa-triangle-exclamation me-1"></i> ${errorMsg}</span>`;
                }
                if (sendOtpBtn) {
                    sendOtpBtn.disabled = false;
                    sendOtpBtn.innerHTML = '<i class="fa-solid fa-paper-plane me-1"></i> <span id="sendOtpBtnText">Retry OTP</span>';
                }
            }
        })
        .catch(err => {
            console.error('OTP send error:', err);
            if (otpStatusMsg) {
                otpStatusMsg.className = 'd-block small mt-1 text-danger';
                otpStatusMsg.textContent = 'Network error while dispatching OTP. Please try again.';
            }
            if (sendOtpBtn) {
                sendOtpBtn.disabled = false;
                sendOtpBtn.innerHTML = '<i class="fa-solid fa-paper-plane me-1"></i> <span id="sendOtpBtnText">Retry OTP</span>';
            }
        });
    }

    function selectAgent(agent) {
        if (codeInput) {
            codeInput.value = agent.agent_code;
            codeInput.readOnly = true;
        }
        if (nameInput) {
            nameInput.value = agent.full_name;
            nameInput.readOnly = true;
        }
        if (emailInput) {
            emailInput.value = agent.masked_email || agent.email || '';
            emailInput.readOnly = true;
        }
        if (phoneInput) {
            phoneInput.value = agent.masked_phone || agent.phone_number || '';
            phoneInput.readOnly = true;
        }

        const emailNotice = document.getElementById('emailMaskedNotice');
        if (emailNotice) emailNotice.classList.remove('d-none');
        const phoneNotice = document.getElementById('phoneMaskedNotice');
        if (phoneNotice) phoneNotice.classList.remove('d-none');

        // Display Verified Banner
        if (verifiedName) verifiedName.textContent = agent.full_name;
        if (verifiedCode) verifiedCode.textContent = agent.agent_code;
        if (verifiedMeta) verifiedMeta.textContent = `Phone: ${agent.masked_phone} | Email: ${agent.masked_email}`;
        if (verifiedBanner) verifiedBanner.classList.remove('d-none');
        if (unmatchedNotice) unmatchedNotice.classList.add('d-none');

        searchInput.value = agent.full_name;
        clearBtn.classList.remove('d-none');
        resultsContainer.innerHTML = '';
        resultsContainer.classList.add('d-none');

        // Show the matched name first. The agent confirms it is them
        // before any code is sent (owner ruling 2026-12-11).
        if (sendOtpBtn) {
            sendOtpBtn.disabled = false;
            sendOtpBtn.innerHTML = '<i class="fa-solid fa-paper-plane me-1"></i> <span id="sendOtpBtnText">Send OTP</span>';
        }
        if (otpStatusMsg) {
            otpStatusMsg.className = 'd-block small mt-1 text-muted';
            otpStatusMsg.textContent = 'Is this you, ' + agent.full_name + '? Tap Send OTP and we will send your verification code to the email or phone on file.';
        }
    }

    function clearSelection() {
        if (cooldownTimer) clearInterval(cooldownTimer);
        searchInput.value = '';
        clearBtn.classList.add('d-none');
        if (codeInput) { codeInput.value = ''; codeInput.readOnly = false; }
        if (nameInput) { nameInput.value = ''; nameInput.readOnly = false; }
        if (emailInput) { emailInput.value = initialEmail; emailInput.readOnly = false; }
        if (phoneInput) { phoneInput.value = initialPhone; phoneInput.readOnly = false; }
        const emailNotice = document.getElementById('emailMaskedNotice');
        if (emailNotice) emailNotice.classList.add('d-none');
        const phoneNotice = document.getElementById('phoneMaskedNotice');
        if (phoneNotice) phoneNotice.classList.add('d-none');
        const otpInput = document.getElementById('claimOtpInput');
        if (otpInput) otpInput.value = '';
        if (sendOtpBtn) {
            sendOtpBtn.disabled = true;
            sendOtpBtn.innerHTML = '<i class="fa-solid fa-paper-plane me-1"></i> <span id="sendOtpBtnText">Send OTP</span>';
        }
        if (otpStatusMsg) {
            otpStatusMsg.className = 'd-block small mt-1 text-muted';
            otpStatusMsg.textContent = 'Find your profile above, confirm it is you, then tap Send OTP.';
        }
        if (verifiedOtpBox) verifiedOtpBox.classList.add('d-none');
        if (verifiedBanner) verifiedBanner.classList.add('d-none');
        if (unmatchedNotice) unmatchedNotice.classList.add('d-none');
        resultsContainer.innerHTML = '';
        resultsContainer.classList.add('d-none');
    }

    if (sendOtpBtn) {
        sendOtpBtn.addEventListener('click', function() {
            const code = codeInput ? codeInput.value.trim() : '';
            dispatchOtp(code, false);
        });
    }

    if (codeInput) {
        codeInput.addEventListener('input', function() {
            if (codeInput.value.trim().length >= 4) {
                if (cooldownRemaining <= 0 && sendOtpBtn) {
                    sendOtpBtn.disabled = false;
                }
                if (otpStatusMsg && (!otpStatusMsg.textContent || otpStatusMsg.textContent.includes('Selecting your profile'))) {
                    otpStatusMsg.className = 'd-block small mt-1 text-gold';
                    otpStatusMsg.textContent = 'Click "Send OTP" to receive a verification code for this agent code.';
                }
            }
        });

        if (codeInput.value.trim().length >= 4 && sendOtpBtn) {
            sendOtpBtn.disabled = false;
        }
    }

    const otpInput = document.getElementById('claimOtpInput');
    if (otpInput) {
        otpInput.addEventListener('input', function() {
            this.value = this.value.replace(/\D/g, '').slice(0, 6);
        });
    }

    if (changeBtn) {
        changeBtn.addEventListener('click', function() {
            clearSelection();
            searchInput.focus();
        });
    }

    if (clearBtn) {
        clearBtn.addEventListener('click', function() {
            clearSelection();
            searchInput.focus();
        });
    }

    searchInput.addEventListener('input', function () {
        const query = searchInput.value.trim();
        clearTimeout(debounceTimer);

        if (query.length > 0) {
            clearBtn.classList.remove('d-none');
        } else {
            clearBtn.classList.add('d-none');
            resultsContainer.innerHTML = '';
            resultsContainer.classList.add('d-none');
            return;
        }

        if (spinner) spinner.classList.remove('d-none');

        // Full-name lookup on the server (agent code also works).
        // The roster itself is never shipped to the browser.
        clearTimeout(debounceTimer);
        debounceTimer = setTimeout(function () {
            fetch(`{{ route('agent.search_preapproved') }}?q=` + encodeURIComponent(query.trim()), {
                headers: { 'Accept': 'application/json' }
            })
            .then(function (res) { return res.json(); })
            .then(function (data) {
                if (spinner) spinner.classList.add('d-none');
                resultsContainer.innerHTML = '';
                currentResults = data.agents || [];
                selectedIndex = -1;

                if (currentResults.length > 0) {
                    if (unmatchedNotice) unmatchedNotice.classList.add('d-none');
                    currentResults.forEach(function(agent) {
                        var item = document.createElement('div');
                        item.className = 'autocomplete-item';
                        item.setAttribute('role', 'option');
                        item.setAttribute('tabindex', '0');
                        var parts = (agent.full_name || 'AG').split(' ');
                        var initials = parts.slice(0, 2).map(function(n){ return n[0] || ''; }).join('').toUpperCase();
                        item.innerHTML =
                            '<div class="d-flex align-items-center gap-3">' +
                                '<div class="agent-avatar-chip">' + initials + '</div>' +
                                '<div>' +
                                    '<div class="d-flex align-items-center gap-2">' +
                                        '<strong class="text-white">' + agent.full_name + '</strong>' +
                                        '<span class="badge-gold font-monospace">' + agent.agent_code + '</span>' +
                                    '</div>' +
                                    '<div class="text-muted small">' + (agent.masked_email || '') + '</div>' +
                                '</div>' +
                            '</div>' +
                            '<span class="badge-select-pill">Select</span>';
                        item.addEventListener('click', function () { selectAgent(agent); });
                        resultsContainer.appendChild(item);
                    });
                    resultsContainer.classList.remove('d-none');
                } else {
                    if (unmatchedNotice) unmatchedNotice.classList.remove('d-none');
                    resultsContainer.innerHTML = '<div class="p-3 text-center text-muted small"><i class="fa-solid fa-circle-question me-1"></i> No unclaimed profile found. Check your email, phone number or NIN and try again.</div>';
                    resultsContainer.classList.remove('d-none');
                }
            })
            .catch(function () {
                if (spinner) spinner.classList.add('d-none');
            });
        }, 400);
    });

    // Keyboard Navigation for Autocomplete
    searchInput.addEventListener('keydown', function (e) {
        const items = resultsContainer.querySelectorAll('.autocomplete-item');
        if (items.length === 0) return;

        if (e.key === 'ArrowDown') {
            e.preventDefault();
            selectedIndex = (selectedIndex + 1) % items.length;
            updateSelection(items);
        } else if (e.key === 'ArrowUp') {
            e.preventDefault();
            selectedIndex = (selectedIndex - 1 + items.length) % items.length;
            updateSelection(items);
        } else if (e.key === 'Enter') {
            if (selectedIndex >= 0 && selectedIndex < currentResults.length) {
                e.preventDefault();
                selectAgent(currentResults[selectedIndex]);
            }
        } else if (e.key === 'Escape') {
            resultsContainer.classList.add('d-none');
        }
    });

    function updateSelection(items) {
        items.forEach((item, idx) => {
            if (idx === selectedIndex) {
                item.classList.add('selected');
                item.scrollIntoView({ block: 'nearest' });
            } else {
                item.classList.remove('selected');
            }
        });
    }

    document.addEventListener('click', function (e) {
        if (!searchInput.contains(e.target) && !resultsContainer.contains(e.target)) {
            resultsContainer.classList.add('d-none');
        }
    });

    // Initialize machine IMEI state on page load
    const hasMachineSelect = document.getElementById('hasMachineSelect');
    if (hasMachineSelect) {
        toggleMachineIMEI(hasMachineSelect.value);
    }

    // Form submission spinner (agents without a machine may submit too)
    if (form && submitBtn) {
        form.addEventListener('submit', function(e) {
            submitBtn.innerHTML = '<i class="fa-solid fa-spinner fa-spin me-2"></i> Submitting Application...';
            submitBtn.disabled = true;
        });
    }
});
</script>
@endpush
