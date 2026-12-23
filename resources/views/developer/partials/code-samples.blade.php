{{-- Language samples for one endpoint; the docs language bar toggles visibility. --}}
@foreach($samples as $lang => $code)
    <div class="dd-sample" data-sample-lang="{{ $lang }}">
        <pre class="dd-code" id="sample-{{ $id }}-{{ $lang }}">{{ $code }}</pre>
    </div>
@endforeach
