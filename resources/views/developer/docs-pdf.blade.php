<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<title>Fuwa Developer API Documentation</title>
<style>
    @page { margin: 42px 38px 48px 38px; }
    body { font-family: DejaVu Sans, sans-serif; font-size: 10.5pt; line-height: 1.55; color: #16233c; }
    .cover { background: #0D1B34; color: #ffffff; padding: 34px 30px; border-radius: 10px; margin-bottom: 22px; }
    .cover img { height: 34px; margin-bottom: 16px; }
    .cover .badge { display: inline-block; background: #E8B74C; color: #0D1B34; font-size: 8.5pt; font-weight: bold; padding: 3px 10px; border-radius: 20px; }
    .cover h1 { font-size: 22pt; line-height: 1.2; margin: 12px 0 8px 0; color: #ffffff; }
    .cover p { color: #c9d6ea; margin: 0; font-size: 10.5pt; }
    .cover .base { margin-top: 14px; font-family: DejaVu Sans Mono, monospace; font-size: 10pt; color: #2DC4AF; }
    h1 { font-size: 17pt; color: #0D1B34; border-bottom: 3px solid #2DC4AF; padding-bottom: 6px; }
    h2 { font-size: 14pt; color: #0D1B34; border-bottom: 2px solid #E8B74C; padding-bottom: 4px; margin-top: 26px; page-break-after: avoid; }
    h3 { font-size: 12pt; color: #0a7a68; margin-top: 20px; page-break-after: avoid; }
    h4 { font-size: 10.5pt; color: #0D1B34; margin-top: 16px; page-break-after: avoid; }
    p, li { font-size: 10.5pt; }
    code { font-family: DejaVu Sans Mono, monospace; font-size: 8.8pt; background: #eef6f5; color: #0a5c4f; padding: 1px 4px; border-radius: 3px; word-wrap: break-word; }
    pre { background: #0D1B34; color: #e6eefc; padding: 12px 14px; border-radius: 8px; font-size: 8.2pt; line-height: 1.45; white-space: pre-wrap; word-wrap: break-word; page-break-inside: avoid; }
    pre code { background: transparent; color: #e6eefc; padding: 0; font-size: 8.2pt; }
    table { border-collapse: collapse; width: 100%; margin: 12px 0; font-size: 9.5pt; }
    th { background: #0D1B34; color: #ffffff; text-align: left; padding: 6px 8px; }
    td { border: 1px solid #d7e0ee; padding: 6px 8px; vertical-align: top; }
    tr:nth-child(even) td { background: #f4f8fb; }
    a { color: #0a7a68; text-decoration: none; }
    .footer { margin-top: 30px; border-top: 2px solid #2DC4AF; padding-top: 10px; font-size: 9pt; color: #4A5467; }
</style>
</head>
<body>
    <div class="cover">
        <img src="{{ $logoPath }}" alt="Fuwa">
        <div><span class="badge">Developer API v{{ $version }}</span></div>
        <h1>Developer API Documentation &amp; Integration Guide</h1>
        <p>Identity verification, wallet-backed billing, webhooks and reconciliation for Nigerian businesses. Every endpoint with cURL, PHP, Node and Python samples.</p>
        <div class="base">Base URL: https://fuwa.ng/api/v1</div>
    </div>
    {!! $bodyHtml !!}
    <div class="footer">Fuwa.NG Developer API v{{ $version }}. Generated {{ $generatedAt }}. Live documentation: https://fuwa.ng/developer/docs</div>
</body>
</html>
