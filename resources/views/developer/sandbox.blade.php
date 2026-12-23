@extends('layouts.nexus')
@section('title', 'API Sandbox & Key Tester | Developer')
@section('content')
<style>
.pg{--navy:#0D1B34;--teal:#2DC4AF;--gold:#E8B74C;--bg:#fff;--card:#fff;--ink:#0D1B34;--mut:#5b6b82;--line:#dfe7ee;--soft:#f2fbfa;--code:#0D1B34;color:var(--ink)}
[data-theme="dark"] .pg{--bg:#0D1B34;--card:#12233f;--ink:#fff;--mut:#b9c6d8;--line:#27405f;--soft:#16294a;--code:#081426}
.pg .card2{background:var(--card);border:1px solid var(--line);border-radius:16px;padding:16px}
.pg .stats>div{min-width:0;overflow:hidden}.pg .stats{display:grid;grid-template-columns:1fr 1fr;gap:10px;text-align:center}@media(min-width:768px){.pg .stats{grid-template-columns:repeat(4,1fr)}}
.pg h1{font-size:22px;font-weight:800;margin:0}.pg h2{font-size:15px;font-weight:800;margin:0}
.pg .mut{color:var(--mut);font-size:12px}.pg label{font-size:12px;font-weight:700;color:var(--mut);display:block;margin:12px 0 5px}
.pg select,.pg input,.pg textarea{width:100%;background:var(--bg);color:var(--ink);border:1px solid var(--line);border-radius:10px;padding:9px 10px;font-size:13px}
.pg textarea{font-family:ui-monospace,monospace;min-height:150px}
.pg pre{background:var(--code);color:#e8f6f3;border-radius:12px;padding:12px;font-size:12px;overflow:auto;max-height:420px;min-height:180px;white-space:pre-wrap;word-break:break-word}
.pg .seg{display:flex;background:var(--soft);border:1px solid var(--line);border-radius:12px;padding:4px;gap:4px}
.pg .seg button{flex:1;border:0;background:transparent;color:var(--mut);font-weight:800;font-size:12px;padding:9px 4px;border-radius:9px}
.pg .seg button.on{background:var(--teal);color:#06231e}.pg .seg button.on.live{background:var(--gold);color:#3a2a00}
.pg .btn2{border:0;border-radius:999px;padding:11px 16px;font-weight:800;font-size:13px;background:var(--teal);color:#06231e;width:100%}
.pg .btn2.live{background:var(--gold);color:#3a2a00}.pg .btn2:disabled{opacity:.55}
.pg .chip{display:inline-block;border:1px solid var(--line);border-radius:999px;padding:3px 9px;font-size:11px;font-weight:700}
.pg .chip.test{background:var(--soft);color:#0b7a68}.pg .chip.live{background:#fff4d6;color:#8a6500}
.pg .tabs{display:flex;gap:4px;flex-wrap:wrap;margin:10px 0}.pg .tabs button{border:1px solid var(--line);background:var(--bg);color:var(--mut);border-radius:999px;padding:6px 11px;font-size:12px;font-weight:700}
.pg .tabs button.on{background:var(--navy);color:#fff}[data-theme="dark"] .pg .tabs button.on{background:var(--teal);color:#06231e}
.pg .err{display:none;background:#fdecec;color:#8b1a1a;border:1px solid #f3b8b8;border-radius:10px;padding:10px;font-size:12px;margin-top:10px}
.pg .warn{display:none;background:#fff4d6;color:#6b4e00;border:1px solid var(--gold);border-radius:10px;padding:10px;font-size:12px;margin-top:10px}
.pg .hist button{display:flex;justify-content:space-between;width:100%;text-align:left;background:var(--bg);color:var(--ink);border:1px solid var(--line);border-radius:10px;padding:8px 10px;font-size:12px;margin-bottom:6px}
.pg .row2{display:flex;gap:8px}.pg .row2>*{flex:1}.pg .small{font-size:11px;color:var(--mut)}
.pg .toast{display:none;background:var(--navy);color:#fff;border-radius:999px;padding:7px 13px;font-size:12px;position:fixed;bottom:18px;left:50%;transform:translateX(-50%);z-index:99}
@media(max-width:480px){.pg .card2{padding:13px}.pg h1{font-size:19px}}
</style>
<div class="pg container-fluid py-3">
 <div class="d-flex justify-content-between flex-wrap gap-2 mb-3">
  <div><div class="small"><a href="{{ route('developer.portal') }}">Developer Portal</a> / API Sandbox</div>
  <h1>API Sandbox &amp; Key Tester</h1><p class="mut mb-0">Playground for every developer endpoint. Test mode never charges your wallet.</p></div>
  <div><span class="chip test" id="modeChip">TEST MODE</span> <a class="chip" href="{{ route('developer.docs') }}">Documentation</a></div>
 </div>
 <div class="card2 mb-3"><div class="stats">
  <div ><div class="small">Account</div><strong class="text-truncate d-block">{{ $user->email }}</strong></div>
  <div ><div class="small">Access</div><strong>{{ ucfirst($user->api_access_status ?: 'None') }}</strong></div>
  <div ><div class="small">Wallet</div><strong>₦{{ number_format($userBalance,2) }}</strong></div>
  <div ><div class="small">Base URL</div><strong class="text-truncate d-block" style="font-size:12px">{{ $baseUrl }}</strong></div>
 </div></div>
 <div class="row g-3">
  <div class="col-lg-6"><div class="card2">
   <h2>Request Builder</h2>
   <label>Mode</label>
   <div class="seg" role="tablist">
    <button type="button" id="modeTest" class="on" onclick="setMode(false)">Test · free simulation</button>
    <button type="button" id="modeLive" onclick="setMode(true)">Live · charges wallet</button>
   </div>
   <div class="warn" id="liveWarn"><strong>Live mode.</strong> This sends a real request and may debit your wallet. Failed identity checks are refunded. Paste your full live key; saved keys are masked and test-only here.</div>
   <label>API key <span class="chip" id="keyBadge">unchecked</span></label>
   <div class="seg mb-2">
    <button type="button" id="keySavedBtn" class="on" onclick="setKeyMode('saved')">Saved token</button>
    <button type="button" id="keyCustomBtn" onclick="setKeyMode('custom')">Paste key</button>
   </div>
   <select id="tokenIdSelect" onchange="onKeyChange()">
    @forelse($tokens as $t)
     <option value="{{ $t->id }}" data-env="{{ $t->environment ?? 'live' }}" data-lastfour="{{ $t->last_four }}" {{ $preselectedTokenId == $t->id ? 'selected' : '' }}>
      {{ $t->name }} · {{ strtoupper($t->environment ?? 'live') }} · ••••{{ $t->last_four }}{{ $t->revoked_at ? ' · REVOKED' : '' }}
     </option>
    @empty<option value="">No saved tokens. Create one in the portal.</option>@endforelse
   </select>
   <input id="customApiKeyInput" class="d-none" type="password" autocomplete="off" placeholder="nx_... or nx_test_..." value="{{ $preselectedKey ?: '' }}" oninput="onKeyChange()">
   <div class="small mt-1" id="keyHint">Saved keys stay masked. Snippets never contain your real key.</div>
   <label>Endpoint <span class="small" id="epCount"></span></label>
   <input id="epSearch" type="search" placeholder="Search endpoints, e.g. nin, charges, webhook" oninput="filterEndpoints()" class="mb-2">
   <select id="endpointPreset" size="8" onchange="onPreset()">
    @foreach($endpoints->groupBy('group_name') as $group => $items)
     <optgroup label="{{ $group }}">
      @foreach($items as $e)
       <option value="{{ $e->slug }}" data-method="{{ $e->method }}" data-path="/{{ ltrim($e->path_pattern,'/') }}" data-name="{{ $e->name }}" data-summary="{{ $e->docs_summary }}" data-example="{{ $e->docs_request_example }}">{{ $e->method }} /{{ ltrim($e->path_pattern,'/') }} · {{ $e->name }}</option>
      @endforeach
     </optgroup>
    @endforeach
    <optgroup label="Webhooks">
     <option value="webhooks.list" data-method="GET" data-path="/api/v1/webhooks" data-name="List Webhooks" data-summary="Your registered webhook endpoints." data-example="">GET /api/v1/webhooks · List Webhooks</option>
     <option value="webhooks.create" data-method="POST" data-path="/api/v1/webhooks" data-name="Create Webhook" data-summary="Register a signed webhook endpoint." data-example='{"url":"https://example.com/hooks/fuwa","events":["clearance.completed","wallet.refunded"]}'>POST /api/v1/webhooks · Create Webhook</option>
     <option value="webhooks.test" data-method="POST" data-path="/api/v1/webhooks/test" data-name="Test Webhook" data-summary="Send a signed test event." data-example="{}">POST /api/v1/webhooks/test · Test Webhook</option>
     <option value="webhooks.delete" data-method="DELETE" data-path="/api/v1/webhooks/{id}" data-name="Delete Webhook" data-summary="Remove a webhook endpoint." data-example="">DELETE /api/v1/webhooks/{id} · Delete Webhook</option>
    </optgroup>
   </select>
   <p class="mut mt-2 mb-0" id="epSummary"></p>
   <label>Method and path</label>
   <div class="row2"><select id="httpMethod" style="flex:0 0 105px" onchange="refresh()"><option>GET</option><option>POST</option><option>PUT</option><option>PATCH</option><option>DELETE</option></select>
   <input id="endpointPath" value="/api/v1/verifications/nin" oninput="refresh()"></div>
   <label>Headers</label>
   <pre id="headersPre" style="min-height:0;max-height:none"></pre>
   <div class="row2"><div><label>Idempotency-Key</label><input id="idemKey" placeholder="optional"></div>
   <div style="flex:0 0 110px"><label>&nbsp;</label><button type="button" class="btn2" style="background:var(--soft);color:var(--ink);border:1px solid var(--line)" onclick="genIdem()">Generate</button></div></div>
   <div id="payloadSection">
    <label>Request body (JSON) <button type="button" class="chip" onclick="loadSample()">Sample</button> <button type="button" class="chip" onclick="formatJson()">Format</button></label>
    <textarea id="jsonPayloadEditor" spellcheck="false" oninput="refresh()"></textarea>
   </div>
   <div class="err" id="formError"></div>
   <div class="row2 mt-3">
    <button type="button" id="sendBtn" class="btn2" onclick="send()">Send test request</button>
    <button type="button" class="btn2" style="flex:0 0 130px;background:var(--soft);color:var(--ink);border:1px solid var(--line)" onclick="validateKey()">Verify key</button>
   </div>
  </div></div>
  <div class="col-lg-6"><div class="card2">
   <div class="d-flex justify-content-between flex-wrap gap-2"><h2>Response Inspector</h2>
   <div><span class="chip" id="statusBadge">Ready</span> <span class="chip" id="latencyBadge">-- ms</span></div></div>
   <div class="tabs" id="respTabs">
    <button type="button" class="on" data-pane="body" onclick="tab(this)">Body</button>
    <button type="button" data-pane="headers" onclick="tab(this)">Headers</button>
    <button type="button" data-pane="diag" onclick="tab(this)">Diagnostics</button>
    <button type="button" data-pane="code" onclick="tab(this)">Snippets</button>
    <button type="button" data-pane="history" onclick="tab(this)">History</button>
   </div>
   <div data-pane-body="body"><button type="button" class="chip mb-2" onclick="copyText('responsePre')">Copy response</button>
    <pre id="responsePre">Pick an endpoint and send a test request. Nothing is charged in test mode.</pre></div>
   <div data-pane-body="headers" class="d-none"><pre id="respHeadersPre">No response yet.</pre></div>
   <div data-pane-body="diag" class="d-none"><div id="diagBox" class="mut">Verify your key or send a request to see diagnostics.
    <ul class="mt-2"><li>401 invalid or revoked key</li><li>402 insufficient wallet</li><li>403 access, scope or IP not allowed</li><li>409 duplicate or idempotency conflict</li><li>422 missing consent or fields</li><li>429 rate or spend cap</li></ul></div></div>
   <div data-pane-body="code" class="d-none">
    <div class="tabs"><button type="button" class="on" onclick="snippetLang('curl',this)">cURL</button><button type="button" onclick="snippetLang('js',this)">JavaScript</button><button type="button" onclick="snippetLang('python',this)">Python</button><button type="button" onclick="snippetLang('php',this)">PHP</button>
    <button type="button" onclick="copyText('snippetPre')">Copy snippet</button></div>
    <pre id="snippetPre"></pre></div>
   <div data-pane-body="history" class="d-none">
    <div class="d-flex justify-content-between mb-2"><span class="mut">This browser session only. Keys are never stored.</span><button type="button" class="chip" onclick="clearHistory()">Clear</button></div>
    <div class="hist" id="historyBox"><p class="mut">No requests yet.</p></div></div>
  </div></div>
 </div>
 <div class="toast" id="toast">Copied</div>
</div>
<script>
let live=false,keyMode='saved',lang='curl';
const $=id=>document.getElementById(id);
const consent=()=>({consent:{obtained:true,method:'explicit',timestamp:new Date().toISOString()},reason:'kycVerification'});
const SAMPLES={'verifications.nin':{number:'12345678901',mode:'nin'},'verifications.bvn':{number:'22123456789',type:'basic'},'verifications.phone':{phone:'08012345678'},'verifications.share_code':{share_code:'ABC123'},'verifications.selfie':{nin:'12345678901',selfie:'<base64 image>'},'verifications.cac':{rc_number:'RC1234567'},'verifications.tin':{number:'12345678-0001'},'verifications.drivers_licence':{license_number:'ABC123456789'},'verifications.voters_card':{vin:'1234567890123456789'},'verifications.validation':{number:'12345678901',validation_reason:'Incorrect name spelling',mode:'submit'},'verifications.clearance':{tracking_id:'1234567890123456',mode:'submit'},'verifications.ipe':{tracking_id:'1234567890123456',mode:'submit'}};
function toast(m){const t=$('toast');t.textContent=m;t.style.display='block';setTimeout(()=>t.style.display='none',1600)}
function showError(m){const e=$('formError');e.textContent=m||'';e.style.display=m?'block':'none'}
function setMode(v){live=v;$('modeTest').className=v?'':'on';$('modeLive').className=v?'on live':'';$('liveWarn').style.display=v?'block':'none';
 $('modeChip').textContent=v?'LIVE MODE':'TEST MODE';$('modeChip').className='chip '+(v?'live':'test');
 const b=$('sendBtn');b.textContent=v?'Send LIVE request':'Send test request';b.className='btn2'+(v?' live':'');refresh()}
function setKeyMode(m){keyMode=m;$('keySavedBtn').className=m==='saved'?'on':'';$('keyCustomBtn').className=m==='custom'?'on':'';
 $('tokenIdSelect').classList.toggle('d-none',m!=='saved');$('customApiKeyInput').classList.toggle('d-none',m!=='custom');onKeyChange()}
function keyEnv(){if(keyMode==='custom'){const v=$('customApiKeyInput').value.trim();return v.startsWith('nx_test_')?'test':(v?'live':'unknown')}
 const o=$('tokenIdSelect').selectedOptions[0];return o?o.dataset.env:'unknown'}
function onKeyChange(){const env=keyEnv();$('keyBadge').textContent=env==='test'?'TEST key':env==='live'?'LIVE key':'no key';
 $('keyBadge').className='chip '+(env==='test'?'test':env==='live'?'live':'');
 $('keyHint').textContent=env==='test'?'Test key: deterministic sandbox results, no wallet debit.':env==='live'?'Live key: real results. Use test mode here to simulate free.':'Saved keys stay masked. Snippets never contain your real key.';refresh()}
function filterEndpoints(){const q=$('epSearch').value.toLowerCase();let n=0;
 document.querySelectorAll('#endpointPreset option').forEach(o=>{const hit=o.textContent.toLowerCase().includes(q);o.hidden=!hit;if(hit)n++});
 $('epCount').textContent='· '+n+' endpoints'}
function onPreset(){const o=$('endpointPreset').selectedOptions[0];if(!o)return;
 $('httpMethod').value=o.dataset.method;$('endpointPath').value=o.dataset.path.replace('*','{id}');
 $('epSummary').textContent=o.dataset.summary||'';loadSample()}
function loadSample(){const o=$('endpointPreset').selectedOptions[0];const slug=o?o.value:'';
 let p=SAMPLES[slug];if(!p&&o&&o.dataset.example){try{p=JSON.parse(o.dataset.example)}catch(e){}}
 if(p&&slug.startsWith('verifications.')&&$('httpMethod').value==='POST')p=Object.assign({},p,consent());
 $('jsonPayloadEditor').value=p?JSON.stringify(p,null,2):'';
 $('payloadSection').style.display=$('httpMethod').value==='GET'?'none':'block';refresh()}
function formatJson(){try{$('jsonPayloadEditor').value=JSON.stringify(JSON.parse($('jsonPayloadEditor').value||'{}'),null,2);showError('')}catch(e){showError('Invalid JSON: '+e.message)}refresh()}
function genIdem(){$('idemKey').value='pg-'+Date.now().toString(36)+'-'+Math.random().toString(36).slice(2,10);refresh()}
function refresh(){$('payloadSection').style.display=$('httpMethod').value==='GET'?'none':'block';
 const env=keyEnv();const mask=env==='test'?'nx_test_••••••••':'nx_••••••••';
 $('headersPre').textContent='Authorization: Bearer '+mask+'\nContent-Type: application/json\nAccept: application/json'+($('idemKey').value?'\nIdempotency-Key: '+$('idemKey').value:'');
 snippet()}
function snippetLang(l,btn){lang=l;btn.parentElement.querySelectorAll('button').forEach(b=>b.classList.remove('on'));btn.classList.add('on');snippet()}
function snippet(){const m=$('httpMethod').value,url=location.origin+$('endpointPath').value.trim(),body=$('jsonPayloadEditor').value.trim();
 const key=keyEnv()==='test'?'nx_test_YOUR_KEY':'nx_YOUR_SECRET_KEY';let s='';
 if(lang==='curl'){s='curl -X '+m+' "'+url+'" \\\n  -H "Authorization: Bearer '+key+'" \\\n  -H "Content-Type: application/json"';if($('idemKey').value)s+=' \\\n  -H "Idempotency-Key: '+$('idemKey').value+'"';if(m!=='GET'&&body)s+=" \\\n  -d '"+body.replace(/'/g,"'\\''")+"'"}
 else if(lang==='js'){s='const res = await fetch("'+url+'", {\n  method: "'+m+'",\n  headers: { Authorization: "Bearer '+key+'", "Content-Type": "application/json"'+($('idemKey').value?', "Idempotency-Key": "'+$('idemKey').value+'"':'')+' }'+(m!=='GET'&&body?',\n  body: JSON.stringify('+body+')':'')+'\n});\nconsole.log(res.status, await res.json());'}
 else if(lang==='python'){s='import requests\n\nres = requests.'+m.toLowerCase()+'("'+url+'",\n  headers={"Authorization": "Bearer '+key+'"}'+(m!=='GET'&&body?',\n  json='+body:'')+')\nprint(res.status_code, res.json())'}
 else{s='<'+'?php\n$'+'ch = curl_init("'+url+'");\ncurl_setopt_array($'+'ch, [\n  CURLOPT_CUSTOMREQUEST => "'+m+'",\n  CURLOPT_RETURNTRANSFER => true,\n  CURLOPT_HTTPHEADER => ["Authorization: Bearer '+key+'", "Content-Type: application/json"]'+(m!=='GET'&&body?',\n  CURLOPT_POSTFIELDS => json_encode('+body+')':'')+'\n]);\necho curl_exec($'+'ch);'}
 $('snippetPre').textContent=s}
function tab(btn){document.querySelectorAll('#respTabs button').forEach(b=>b.classList.remove('on'));btn.classList.add('on');
 document.querySelectorAll('[data-pane-body]').forEach(p=>p.classList.toggle('d-none',p.dataset.paneBody!==btn.dataset.pane))}
async function copyText(id){try{await navigator.clipboard.writeText($(id).textContent);toast('Copied')}catch(e){toast('Copy failed, select and copy manually')}}
function payload(){const v=$('jsonPayloadEditor').value.trim();if(!v||$('httpMethod').value==='GET')return null;return JSON.parse(v)}
function keyFields(){return keyMode==='custom'?{api_key:$('customApiKeyInput').value.trim()}:{token_id:$('tokenIdSelect').value}}
async function post(url,data){const r=await fetch(url,{method:'POST',headers:{'Content-Type':'application/json','Accept':'application/json','X-CSRF-TOKEN':'{{ csrf_token() }}'},body:JSON.stringify(data)});return[r,await r.json().catch(()=>({message:'Non-JSON response'}))]}
async function validateKey(){showError('');const[r,d]=await post('{{ route("developer.sandbox.validate_key") }}',keyFields());
 $('keyBadge').textContent=d.valid?'valid':'issue found';
 $('diagBox').innerHTML='<strong>'+(d.valid?'Key authenticated':'Key issue')+'</strong><pre>'+JSON.stringify(d,null,2).replace(/</g,'&lt;')+'</pre>';
 document.querySelector('[data-pane="diag"]').click()}
async function send(){showError('');let p;try{p=payload()}catch(e){showError('Invalid JSON: '+e.message);return}
 if(keyMode==='custom'&&!$('customApiKeyInput').value.trim()){showError('Paste a key or choose a saved token.');return}
 if(live&&keyEnv()==='test'){showError('A test key cannot run live. Switch to test mode or pick a live key.');return}
 const btn=$('sendBtn');btn.disabled=true;btn.textContent='Sending…';
 try{const[r,d]=await post('{{ route("developer.sandbox.execute") }}',Object.assign(keyFields(),{method:$('httpMethod').value,endpoint:$('endpointPath').value.trim(),payload:p,simulation_mode:!live,idempotency_key:$('idemKey').value||null}));
  const code=d.http_status||r.status;$('statusBadge').textContent=code+' '+(live?'LIVE':'TEST');
  $('statusBadge').style.background=code<300?'#d9f7ef':code<500?'#fff4d6':'#fdecec';
  $('latencyBadge').textContent=(d.latency_ms||0)+' ms';
  $('responsePre').textContent=JSON.stringify(d.response_body!==undefined?d.response_body:d,null,2);
  $('respHeadersPre').textContent=JSON.stringify(d.headers||{},null,2);
  $('diagBox').innerHTML='<pre>'+JSON.stringify(d.diagnostics||{message:d.message||''},null,2).replace(/</g,'&lt;')+'</pre>';
  if(code>=400)showError((d.diagnostics&&d.diagnostics.suggestion)||d.message||'Request failed with '+code);
  saveHistory(code);document.querySelector('[data-pane="body"]').click();
 }catch(e){showError('Network error: '+e.message);$('responsePre').textContent=JSON.stringify({error:e.message},null,2)}
 finally{btn.disabled=false;setMode(live)}}
function history(){try{return JSON.parse(sessionStorage.getItem('fuwa-pg-history')||'[]')}catch(e){return[]}}
function saveHistory(code){const h=history();h.unshift({t:new Date().toLocaleTimeString(),m:$('httpMethod').value,p:$('endpointPath').value,code:code,live:live,slug:$('endpointPreset').value,body:$('jsonPayloadEditor').value});
 sessionStorage.setItem('fuwa-pg-history',JSON.stringify(h.slice(0,20)));renderHistory()}
function renderHistory(){const h=history();$('historyBox').innerHTML=h.length?h.map((x,i)=>'<button type="button" onclick="restore('+i+')"><span>'+x.m+' '+x.p.replace(/</g,'&lt;')+'</span><span>'+x.code+' · '+(x.live?'LIVE':'TEST')+' · '+x.t+'</span></button>').join(''):'<p class="mut">No requests yet.</p>'}
function restore(i){const x=history()[i];if(!x)return;$('endpointPreset').value=x.slug;$('httpMethod').value=x.m;$('endpointPath').value=x.p;$('jsonPayloadEditor').value=x.body||'';setMode(x.live);toast('Restored from history')}
function clearHistory(){sessionStorage.removeItem('fuwa-pg-history');renderHistory()}
document.addEventListener('DOMContentLoaded',()=>{const sel=$('endpointPreset');
 const nin=[...sel.options].find(o=>o.value==='verifications.nin');if(nin)sel.value='verifications.nin';
 if($('customApiKeyInput').value)setKeyMode('custom');
 filterEndpoints();onPreset();onKeyChange();renderHistory()});
</script>
@endsection
