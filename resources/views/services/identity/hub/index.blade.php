@extends('layouts.nexus')

@section('title', 'Identity Verification Hub | ' . config('app.name'))

@section('content')
<div class="container py-4 py-lg-5">
    <div class="text-center max-w-2xl mx-auto mb-5">
        <h2 class="fw-bold text-white mb-2">Identity Verification <span class="text-primary">Hub</span></h2>
        <p class="text-white-50">Instant, verified identity lookups and official document validation.</p>
    </div>

    <div class="row g-4 justify-content-center">
        <!-- NIN Verification -->
        <div class="col-12 col-md-6 col-lg-4">
            <div class="card glass-card h-100 p-4 rounded-4 border border-white-10">
                <div class="d-flex align-items-center mb-3">
                    <div class="rounded-circle p-3 bg-primary-subtle text-primary me-3">
                        <i class="fa-solid fa-id-card fa-2x"></i>
                    </div>
                    <div>
                        <h5 class="text-white mb-0">NIN Verification</h5>
                        <small class="text-white-50">National Identity Number</small>
                    </div>
                </div>
                <p class="text-white-50 small mb-4">Verify NIN numbers and download official NIMC slips.</p>
                <a href="{{ route('services.nin') }}" class="btn btn-primary w-100 mt-auto fw-bold">
                    Verify NIN <i class="fa-solid fa-arrow-right ms-1"></i>
                </a>
            </div>
        </div>

        <!-- BVN Verification -->
        <div class="col-12 col-md-6 col-lg-4">
            <div class="card glass-card h-100 p-4 rounded-4 border border-white-10">
                <div class="d-flex align-items-center mb-3">
                    <div class="rounded-circle p-3 bg-success-subtle text-success me-3">
                        <i class="fa-solid fa-building-columns fa-2x"></i>
                    </div>
                    <div>
                        <h5 class="text-white mb-0">BVN Verification</h5>
                        <small class="text-white-50">Bank Verification Number</small>
                    </div>
                </div>
                <p class="text-white-50 small mb-4">Validate BVN details and account ownership in real-time.</p>
                <a href="{{ route('services.bvn') }}" class="btn btn-outline-light w-100 mt-auto fw-bold">
                    Verify BVN <i class="fa-solid fa-arrow-right ms-1"></i>
                </a>
            </div>
        </div>

        <!-- Driver's License -->
        <div class="col-12 col-md-6 col-lg-4">
            <div class="card glass-card h-100 p-4 rounded-4 border border-white-10">
                <div class="d-flex align-items-center mb-3">
                    <div class="rounded-circle p-3 bg-warning-subtle text-warning me-3">
                        <i class="fa-solid fa-id-badge fa-2x"></i>
                    </div>
                    <div>
                        <h5 class="text-white mb-0">Driver's License</h5>
                        <small class="text-white-50">FRSC Drivers License</small>
                    </div>
                </div>
                <p class="text-white-50 small mb-4">Verify Nigerian driver's license status and records.</p>
                <a href="{{ route('services.drivers_license') }}" class="btn btn-outline-light w-100 mt-auto fw-bold">
                    Verify License <i class="fa-solid fa-arrow-right ms-1"></i>
                </a>
            </div>
        </div>
    </div>
    <div class="row g-4 justify-content-center mt-2">
        @foreach(\App\Services\Speedmap\SpeedmapCatalog::all() as $slug => $svc)
        <div class="col-12 col-md-6 col-lg-4">
            <div class="card glass-card h-100 p-4 rounded-4 border border-white-10">
                <h5 class="text-white mb-2">{{ $svc['title'] }}</h5>
                <p class="text-white-50 small mb-3">{{ $svc['desc'] }}</p>
                <p class="fw-bold text-white mb-3">₦{{ number_format(\App\Services\Speedmap\SpeedmapCatalog::price($slug, auth()->user())) }}</p>
                <a href="{{ route('services.identity.show', $slug) }}" class="btn btn-outline-light w-100 mt-auto fw-bold">Verify</a>
            </div>
        </div>
        @endforeach
        @foreach([['TIN Verification','Verify a Tax Identification Number.','services.tin_verify',\App\Services\StackApi\StackApiClient::price('tin')],['Plate Number Verification','Verify a vehicle plate number.','services.plate_number',\App\Services\StackApi\StackApiClient::price('plate')],['Physical Address Verification','Field-agent address verification, 24-48 hours.','services.address_verify',\App\Services\StackApi\StackApiClient::price('address')]] as $extra)
        <div class="col-12 col-md-6 col-lg-4"><div class="card glass-card h-100 p-4 rounded-4 border border-white-10">
            <h5 class="text-white mb-2">{{ $extra[0] }}</h5><p class="text-white-50 small mb-3">{{ $extra[1] }}</p>
            <p class="fw-bold text-white mb-3">₦{{ number_format($extra[3]) }}</p>
            <a href="{{ route($extra[2]) }}" class="btn btn-outline-light w-100 mt-auto fw-bold">Verify</a>
        </div></div>
        @endforeach
    </div>
</div>
@endsection
