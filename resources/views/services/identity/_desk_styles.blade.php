<style>
/* Service desk: flat paper form inside the navy shell. Scoped to .desk.
   Logo palette only: navy #0D1B34, teal #2DC4AF, gold #E8B74C, white #FFFFFF;
   tints below are navy/teal toward white, teal/gold darkened for AA text.
   Text on teal/gold is navy (white fails AA there: 2.2 / 1.9). */
.desk{
  --navy:#0D1B34; --teal-brand:#2DC4AF; --gold-brand:#E8B74C; --white:#FFFFFF;
  --paper:var(--white); --paper-2:#F2FBFA; --ink:var(--navy); --ink-2:#4A5467;
  --line:#E2E4E7; --line-2:#C2C6CC; --teal:#0E7C66; --teal-bright:var(--teal-brand);
  --gold:#8A5A00; --gold-soft:var(--gold-brand); --bad:#B42318; --warn:#8A5A00;
  --hover:#E6F8F5; --row-hover:#F2FBFA; --placeholder:#6E7685; --navy-2:#202D44;
  background:var(--paper); color:var(--ink);
  border:1px solid var(--line-2); border-top:4px solid var(--gold-soft);
  border-radius:6px; padding:28px 28px 32px; max-width:980px; margin:0 auto 40px;
  font-size:16px; line-height:1.55;
}
.desk h1,.desk h2,.desk h3,.desk h4,.desk h5{color:var(--ink); letter-spacing:-.01em;}
.desk .text-white,.desk .text-muted,.desk .text-white-50{color:var(--ink-2)!important;}
.desk .desk-kicker{font-size:12px; font-weight:700; letter-spacing:.14em; text-transform:uppercase; color:var(--teal); margin:0 0 8px;}
.desk .desk-head{border-bottom:1px solid var(--line); padding-bottom:20px; margin-bottom:24px;}
.desk .desk-head h1{font-size:30px; font-weight:750; margin:0 0 8px; line-height:1.15;}
.desk .desk-lede{color:var(--ink-2); max-width:62ch; margin:0;}
.desk .desk-facts{display:grid; grid-template-columns:repeat(4,1fr); gap:0; margin:20px 0 0; border:1px solid var(--line); background:var(--paper-2);}
.desk .desk-fact{ padding:12px 16px; border-right:1px solid var(--line);}
.desk .desk-fact:last-child{border-right:0;}
.desk .desk-fact dt{font-size:11px; font-weight:700; letter-spacing:.1em; text-transform:uppercase; color:var(--ink-2); margin:0 0 2px;}
.desk .desk-fact dd{margin:0; font-weight:650; color:var(--ink);}
.desk .panel-card,.desk .card{background:transparent!important; border:0!important; border-radius:0!important; backdrop-filter:none!important; box-shadow:none!important; padding:0!important;}
.desk .desk-section{margin-top:32px;}
.desk .desk-section>h2,.desk .desk-section>h3{font-size:19px; font-weight:720; margin:0 0 4px;}
.desk .desk-note{color:var(--ink-2); font-size:14px; margin:0 0 16px; max-width:65ch;}
.desk label{font-size:14px; font-weight:650; color:var(--ink)!important; margin-bottom:6px;}
.desk .form-control,.desk select.form-control,.desk textarea.form-control{
  background:var(--white)!important; border:1px solid var(--line-2)!important; border-radius:4px!important;
  color:var(--ink)!important; min-height:48px; font-size:16px; padding:10px 12px; box-shadow:none!important;
}
.desk .input-wrap i{display:none;}
.desk .input-wrap .form-control{padding-left:12px!important;}
.desk .form-control:focus{border-color:var(--teal)!important; outline:2px solid rgba(45,196,175,.45) /* logo teal 45% */; outline-offset:1px;}
.desk .form-control::placeholder{color:var(--placeholder);}
.desk select option{background:var(--white); color:var(--ink);}
.desk .btn{border-radius:4px!important; min-height:44px; font-weight:650; box-shadow:none!important;}
.desk .btn-primary,.desk .btn-info{background:var(--ink)!important; border:1px solid var(--ink)!important; color:var(--white)!important;}
.desk .btn-primary:hover,.desk .btn-info:hover{background:var(--navy-2)!important;}
.desk .btn-success{background:var(--teal)!important; border:1px solid var(--teal)!important; color:var(--white)!important;}
.desk .btn-warning{background:var(--white)!important; border:1px solid var(--line-2)!important; color:var(--ink)!important;}
.desk .btn-outline-primary,.desk .btn-outline-info,.desk .btn-outline-warning,.desk .btn-outline-success,.desk .btn-outline-light,.desk .btn-outline-danger,.desk .btn-secondary{
  background:transparent!important; border:1px solid var(--line-2)!important; color:var(--ink)!important;}
.desk .btn-outline-primary:hover,.desk .btn-outline-info:hover,.desk .btn-outline-warning:hover,.desk .btn-outline-success:hover,.desk .btn-outline-light:hover{background:var(--hover)!important; color:var(--ink)!important;}
.desk .btn:focus-visible,.desk a:focus-visible,.desk button:focus-visible{outline:2px solid var(--teal); outline-offset:2px;}
.desk .btn-sm,.desk .btn-xs{min-height:36px;}
.desk .desk-fee{display:flex; flex-wrap:wrap; align-items:center; gap:12px; border-top:1px solid var(--line); padding-top:18px; margin-top:8px;}
.desk .desk-fee .amount{font-size:20px; font-weight:750;}
.desk .desk-fee .hint{color:var(--ink-2); font-size:14px;}
.desk .nav-pills,.desk .tab-strip{border-bottom:1px solid var(--line-2)!important; gap:24px!important; padding:0!important; background:transparent!important;}
.desk .nav-pills .nav-link,.desk .s-tab{
  background:transparent!important; border:0!important; border-bottom:3px solid transparent!important; border-radius:0!important;
  color:var(--ink-2)!important; font-weight:650; padding:10px 2px!important; min-height:44px; box-shadow:none!important;}
.desk .nav-pills .nav-link.active,.desk .s-tab.active{color:var(--ink)!important; border-bottom-color:var(--teal-bright)!important; background:transparent!important;}
.desk .alert{border-radius:4px!important; border:1px solid var(--line-2)!important; background:var(--paper-2)!important; color:var(--ink)!important; padding:14px 16px;}
.desk .alert-success{border-left:4px solid var(--teal)!important;}
.desk .alert-danger{border-left:4px solid var(--bad)!important;}
.desk .alert-info{border-left:4px solid var(--gold-soft)!important; color:var(--ink)!important;}
.desk .badge{background:transparent!important; border:0!important; color:var(--ink-2)!important; font-weight:650; padding:0!important; font-size:13px;}
.desk .badge-success,.desk .bg-success{color:var(--teal)!important;}
.desk .badge-danger{color:var(--bad)!important;}
.desk .badge-warning{color:var(--warn)!important;}
.desk .table{color:var(--ink)!important; font-size:14px;}
.desk .table thead th{background:transparent!important; border-bottom:2px solid var(--ink)!important; color:var(--ink)!important;
  font-size:11px; letter-spacing:.09em; text-transform:uppercase; padding:10px 12px 8px 0;}
.desk .table td{border-bottom:1px solid var(--line)!important; padding:12px 12px 12px 0; vertical-align:top; background:transparent!important;}
.desk .table-hover tbody tr:hover td{background:var(--row-hover)!important;}
.desk code{color:var(--ink)!important; font-size:13px;}
.desk .font-monospace{letter-spacing:.02em;}
.desk .text-warning,.desk .text-info,.desk .text-primary,.desk .text-success{color:var(--ink)!important;}
.desk .status-filter-btn.active{background:var(--ink)!important; color:var(--white)!important; border-color:var(--ink)!important;}
.desk .desk-result{border:1px solid var(--line-2); background:var(--paper-2); padding:20px; margin-top:28px;}
.desk .desk-result h3{font-size:17px; margin:0;}
.desk .desk-kv dt{font-size:11px; font-weight:700; letter-spacing:.09em; text-transform:uppercase; color:var(--ink-2);}
.desk .desk-kv dd{margin:2px 0 14px; font-weight:600; word-break:break-all;}
.desk .desk-newid{border-top:1px solid var(--line); margin-top:6px; padding-top:16px;}
.desk .desk-newid .value{font-family:ui-monospace,Menlo,Consolas,monospace; font-size:26px; font-weight:700; letter-spacing:.04em; word-break:break-all;}
.desk-modal .modal-content{background:var(--paper)!important; color:var(--ink)!important; border:1px solid var(--line-2)!important; border-radius:6px!important; backdrop-filter:none!important;}
.desk-modal .modal-title{color:var(--ink); font-size:18px;}
.desk-modal .btn-close{filter:none!important;}
.desk-modal .table{color:var(--ink)!important; font-size:14px;}
.desk-modal .table td{border-bottom:1px solid var(--line)!important; background:transparent!important;}
.desk-modal .text-muted,.desk-modal .text-white-50{color:var(--ink-2)!important;}
.desk-modal .text-white{color:var(--ink)!important;}
.desk-modal .btn{border-radius:4px!important; min-height:44px; font-weight:650;}
.desk-modal .btn-info{background:var(--ink)!important; border-color:var(--ink)!important; color:var(--white)!important;}
.desk-modal .btn-success{background:var(--teal)!important; border-color:var(--teal)!important; color:var(--white)!important;}
.desk-modal .btn-outline-warning,.desk-modal .btn-secondary{background:transparent!important; border:1px solid var(--line-2)!important; color:var(--ink)!important;}
@media (max-width:640px){
  .desk{padding:20px 16px 24px; border-radius:0; border-left:0; border-right:0;}
  .desk .desk-head h1{font-size:24px;}
  .desk .desk-facts{grid-template-columns:1fr 1fr;} .desk .desk-fact{border-bottom:1px solid var(--line);} .desk .desk-fact:nth-child(even){border-right:0;} .desk .desk-fact:nth-last-child(-n+2){border-bottom:0;}
  .desk .desk-fee .btn{flex:1 1 100%; width:100%; margin-left:0!important;}
  .desk .nav-pills,.desk .tab-strip{gap:16px!important; flex-direction:row!important;}
  .desk .nav-pills .nav-item{width:auto!important;}
  .desk .nav-pills .nav-link{width:auto!important; text-align:left!important;}
  .desk .table{min-width:640px;}
}

/* Dark mode: same desk, navy surfaces, white/teal text (logo palette).
   Token swap only; --white becomes the navy input surface so primary
   buttons read white-on-navy inverted correctly. */
html[data-theme="dark"] .desk{
  --paper:#202D44; --paper-2:#0D1B34; --ink:#FFFFFF; --ink-2:#A3A8B2;
  --line:rgba(255,255,255,.14); --line-2:rgba(255,255,255,.28);
  --teal:#2DC4AF; --gold:#E8B74C; --hover:#0D1B34; --row-hover:#0D1B34;
  --placeholder:#A3A8B2; --white:#0D1B34; --bad:#F97066; --warn:#E8B74C;
  border-color:rgba(255,255,255,.28); border-top-color:var(--gold-soft);
}
html[data-theme="dark"] .desk .btn-primary,html[data-theme="dark"] .desk .btn-info{background:#2DC4AF!important; border-color:#2DC4AF!important; color:#0D1B34!important;}
html[data-theme="dark"] .desk .btn-success{background:#2DC4AF!important; border-color:#2DC4AF!important; color:#0D1B34!important;}
html[data-theme="dark"] .desk-modal .modal-content{background:#202D44!important; color:#FFFFFF!important; border-color:rgba(255,255,255,.28)!important;}
html[data-theme="dark"] .desk-modal .modal-title{color:#FFFFFF;}
html[data-theme="dark"] .desk-modal .btn-close{filter:invert(1)!important;}
html[data-theme="dark"] .desk-modal .table{color:#FFFFFF!important;}
html[data-theme="dark"] .desk-modal .table td{border-bottom-color:rgba(255,255,255,.14)!important;}
html[data-theme="dark"] .desk-modal .text-muted,html[data-theme="dark"] .desk-modal .text-white-50{color:#A3A8B2!important;}
html[data-theme="dark"] .desk-modal .text-white{color:#FFFFFF!important;}
html[data-theme="dark"] .desk-modal .btn-info{background:#2DC4AF!important; border-color:#2DC4AF!important; color:#0D1B34!important;}
html[data-theme="dark"] .desk-modal .btn-success{background:#2DC4AF!important; border-color:#2DC4AF!important; color:#0D1B34!important;}
html[data-theme="dark"] .desk-modal .btn-outline-warning,html[data-theme="dark"] .desk-modal .btn-secondary{background:transparent!important; border-color:rgba(255,255,255,.28)!important; color:#FFFFFF!important;}
</style>
