@extends('layouts.nexus')
@section('title', ($service['title'] ?? 'Identity Verification') . ' | ' . config('app.name'))
@section('content')
<style>
.idv{--navy:#0D1B34;--teal:#2DC4AF;--gold:#E8B74C;max-width:980px;margin:0 auto;padding:12px;color:var(--navy)}
.idv-hero{background:var(--navy);color:#fff;border-radius:18px;padding:20px 18px;margin-bottom:14px}
.idv-hero img{height:30px;width:auto;display:block;margin-bottom:12px}
.idv-hero h1{font-size:22px;margin:0 0 6px}.idv-hero p{margin:0;opacity:.85;font-size:14px}
.idv-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(240px,1fr));gap:12px}
.idv-card{background:#fff;border:1px solid #e5e9f0;border-top:4px solid var(--teal);border-radius:14px;padding:16px;text-decoration:none;color:var(--navy);display:block}
.idv-card h2{font-size:16px;margin:0 0 6px}.idv-card p{font-size:13px;color:#5a6a82;margin:0 0 12px}
.idv-price{font-weight:800;color:var(--navy)}.idv-price span{background:var(--gold);border-radius:999px;padding:3px 10px;font-size:13px}
.idv-form{background:#fff;border:1px solid #e5e9f0;border-radius:16px;padding:18px}
.idv-form label{font-size:13px;font-weight:700;display:block;margin:12px 0 5px}
.idv-form input,.idv-form select{width:100%;box-sizing:border-box;padding:11px 12px;border:1px solid #ccd5e2;border-radius:10px;font-size:15px}
.idv-btn{background:var(--teal);color:var(--navy);border:0;border-radius:12px;padding:13px 18px;font-weight:800;width:100%;margin-top:16px;font-size:15px}
.idv-alert{border-radius:12px;padding:12px 14px;margin-bottom:12px;font-size:14px}
.idv-ok{background:#e6faf6;border:1px solid var(--teal)}.idv-err{background:#fff1f1;border:1px solid #e8a0a0}
.idv-result{background:#fff;border:1px solid #e5e9f0;border-radius:16px;padding:18px;margin-top:14px}
.idv-result table{width:100%;border-collapse:collapse;font-size:14px}
.idv-result td{padding:8px 6px;border-bottom:1px solid #edf1f6;vertical-align:top}
.idv-result td:first-child{font-weight:700;width:42%;color:#5a6a82}
.idv-photo{width:110px;height:130px;object-fit:cover;border-radius:12px;border:3px solid var(--gold)}
@media(max-width:480px){.idv{padding:8px}.idv-hero h1{font-size:19px}.idv-grid{grid-template-columns:1fr}}
</style>
<div class="idv">
  <div class="idv-hero">
    <img src="{{ asset('images/logo-horizontal.png') }}" alt="">
    <h1>{{ $service['title'] ?? 'Identity Verification' }}</h1>
    <p>{{ $service['desc'] ?? 'NIN, BVN, documents, business and fraud checks in one place.' }}</p>
  </div>
  @if(session('success'))<div class="idv-alert idv-ok">{{ session('success') }}</div>@endif
  @if(session('error'))<div class="idv-alert idv-err">{{ session('error') }}</div>@endif
  @if($errors->any())<div class="idv-alert idv-err">{{ $errors->first() }}</div>@endif

  @if(!$service)
    <div class="idv-grid">
    @foreach($services as $s)
      <a class="idv-card" href="{{ route('services.identity.show', $s['slug']) }}">
        <h2>{{ $s['title'] }}</h2><p>{{ $s['desc'] }}</p>
        <div class="idv-price"><span>₦{{ number_format($s['price']) }}</span></div>
      </a>
    @endforeach
      <a class="idv-card" href="{{ route('services.tin_verify') }}"><h2>TIN Verification</h2><p>Verify a Tax Identification Number.</p><div class="idv-price"><span>₦250</span></div></a>
      <a class="idv-card" href="{{ route('services.plate_number') }}"><h2>Plate Number Verification</h2><p>Verify a vehicle plate number.</p><div class="idv-price"><span>₦200</span></div></a>
      <a class="idv-card" href="{{ route('services.address_verify') }}"><h2>Address Verification</h2><p>Physical address confirmation by field agent.</p><div class="idv-price"><span>₦20,000</span></div></a>
    </div>
  @else
    <div class="idv-form">
      <div class="idv-price">Price <span>₦{{ number_format($service['price']) }}</span></div>
      <form method="POST" action="{{ route('services.identity.submit', $service['slug']) }}" enctype="multipart/form-data">
        @csrf
        <input type="hidden" name="idempotency_key" value="{{ old('idempotency_key', \Illuminate\Support\Str::uuid()) }}">
        @foreach($service['fields'] as $f)
          <label for="{{ $f['name'] }}">{{ $f['label'] }}{{ $f['required'] ? ' *' : '' }}</label>
          @if($f['type']==='select')
            <select id="{{ $f['name'] }}" name="{{ $f['name'] }}" required>
              <option value="nin_slip">NIN Slip</option><option value="nin_card">NIN Card</option>
              <option value="passport">International Passport</option><option value="drivers_license">Driver's Licence</option>
              <option value="voters_card">Voter's Card</option>
            </select>
          @elseif($f['type']==='file')
            <input id="{{ $f['name'] }}" type="file" name="{{ $f['name'] }}" accept="image/*" {{ $f['required']?'required':'' }}>
          @else
            <input id="{{ $f['name'] }}" type="{{ $f['type'] }}" name="{{ $f['name'] }}" value="{{ old($f['name']) }}" placeholder="{{ $f['placeholder'] }}" {{ $f['required']?'required':'' }}>
          @endif
        @endforeach
        <button class="idv-btn" type="submit">Verify Now · ₦{{ number_format($service['price']) }}</button>
      </form>
      @if($service['slug']==='otp' && session('otp_id'))
        <form method="POST" action="{{ route('services.identity.otp.verify') }}">
          @csrf
          <label for="code">Enter the code sent to the phone *</label>
          <input id="code" name="code" inputmode="numeric" required>
          <button class="idv-btn" type="submit">Confirm Code</button>
        </form>
      @endif
    </div>
    @if(!empty($result))
      <div class="idv-result">
        <h2 style="font-size:17px;margin-top:0">Result</h2>
        @php $d = $result['data'] ?? []; @endphp
        @if(!empty($d['photo']))<img class="idv-photo" src="data:image/jpeg;base64,{{ $d['photo'] }}" alt="Photo">@endif
        <table>
        @foreach(array_merge($result['summary'] ?? [], $d) as $k=>$v)
          @if(is_scalar($v) && $v!=='' && !in_array($k,['photo','selfie','reference_id'],true))
            <tr><td>{{ ucwords(str_replace('_',' ',$k)) }}</td><td>{{ is_bool($v) ? ($v?'Yes':'No') : $v }}</td></tr>
          @endif
        @endforeach
        </table>
        @if(!empty($result['premium']) && !empty($result['record_id']))
          <a class="idv-btn" style="display:block;text-align:center;text-decoration:none" href="{{ route('services.nin.slip', [$result['record_id'],'premium_slip']) }}">Download Premium ID Card</a>
        @endif
      </div>
    @endif
    <p style="margin-top:14px"><a href="{{ route('services.identity.hub') }}">← All verification services</a></p>
  @endif
</div>
@endsection
