@php
    $identityLinks = collect(\App\Services\Speedmap\SpeedmapCatalog::all())
        ->map(fn($s, $slug) => ['title' => $s['title'], 'href' => route('services.identity.show', $slug), 'price' => \App\Services\Speedmap\SpeedmapCatalog::price($slug, auth()->user() instanceof \App\Models\User ? auth()->user() : null)])
        ->values()
        ->push(['title' => 'TIN Verification', 'href' => route('services.tin_verify'), 'price' => 250])
        ->push(['title' => 'Plate Number Verification', 'href' => route('services.plate_number'), 'price' => 200])
        ->push(['title' => 'Address Verification', 'href' => route('services.address_verify'), 'price' => 20000]);
@endphp
<div class="identity-service-links" style="display:grid;grid-template-columns:repeat(auto-fill,minmax(200px,1fr));gap:8px">
    @foreach($identityLinks as $link)
        <a href="{{ $link['href'] }}" style="color:inherit;text-decoration:none;font-size:13px;padding:8px 10px;border:1px solid rgba(45,196,175,.35);border-radius:10px">
            {{ $link['title'] }}@if(!empty($showPrices)) <strong>₦{{ number_format($link['price']) }}</strong>@endif
        </a>
    @endforeach
</div>
