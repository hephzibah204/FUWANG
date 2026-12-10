@push('styles')
<style>
    /* Global Dashboard Tokens */
    /* Uniform light mode (owner ruling 2026-12-10): dashboard is light
       regardless of saved theme. Logo palette only. This block loads via
       @stack('styles') AFTER fuwa-desk.css, so it must be light at source;
       a dark default here defeats the desk sheet. */
    :root {
        --dash-card-bg: #ffffff;
        --dash-card-border: #E2E4E7;
        --clr-text-main: #0D1B34;
        --clr-text-muted: #4A5467;
    }

    /* Welcome Hero Container */
    .welcome-hero {
        position: relative;
        padding: 1.75rem 2rem;
        background: var(--dash-card-bg);
        border-radius: 6px;
        border: 1px solid var(--dash-card-border);
        overflow: hidden;
        box-shadow: 0 1px 3px rgba(0, 0, 0, 0.05);
    }


    .welcome-heading {
        color: #0D1B34;
        font-weight: 700;
        letter-spacing: -0.3px;
        font-size: 1.55rem;
        line-height: 1.25;
        margin-bottom: 0.25rem;
    }

    .welcome-subtext {
        color: #4A5467;
        font-size: 0.875rem;
        margin-bottom: 1.25rem;
        line-height: 1.4;
    }

    .hero-stats-row {
        display: flex;
        flex-wrap: wrap;
        gap: 1rem;
    }

    .h-stat {
        background: #F2FBFA;
        border: 1px solid var(--dash-card-border);
        border-radius: 6px;
        padding: 8px 14px;
        min-width: 120px;
    }

    .h-stat-label {
        font-size: 0.7rem;
        color: #4A5467;
        text-transform: uppercase;
        letter-spacing: 0.5px;
        margin-bottom: 2px;
        font-weight: 500;
    }

    .h-stat > i, .h-stat .h-stat-icon {
        font-size: 19px;
        line-height: 1;
        display: block;
        margin: 0 0 6px;
        color: #0E7C66;
    }

    .hero-badges { flex-wrap: wrap; row-gap: 8px; }

    .h-stat-val {
        font-size: 1.05rem;
        font-weight: 700;
        color: #0D1B34;
        font-variant-numeric: tabular-nums;
    }

    /* Professional Financial Wallet Card */
    .hero-wallet-card {
        background: #0D1B34;
        border-radius: 6px;
        padding: 1.5rem 1.75rem;
        position: relative;
        overflow: hidden;
        box-shadow: 0 4px 14px rgba(0, 0, 0, 0.15);
        border: 1px solid rgba(255, 255, 255, 0.12);
    }


    .hw-content {
        position: relative;
        z-index: 1;
    }

    .hw-amount {
        font-size: clamp(28px, 7vw, 36px);
        font-weight: 700;
        color: #ffffff;
        letter-spacing: -0.5px;
        line-height: 1.2;
        font-variant-numeric: tabular-nums;
    }

    .balance-toggle-btn {
        background: rgba(255, 255, 255, 0.15);
        border: none;
        color: #ffffff;
        width: 32px;
        height: 32px;
        min-height: 32px;
        min-width: 32px;
        padding: 0;
        flex: none;
        border-radius: 50%;
        display: inline-flex;
        align-items: center;
        justify-content: center;
        cursor: pointer;
        transition: background 0.15s ease;
        margin-left: 8px;
        font-size: 13px;
    }

    .hw-actions { flex-wrap: nowrap; }
    .hw-actions .btn { min-height: 44px; padding: 8px 12px; white-space: nowrap; font-size: 0.85rem; }

    .balance-toggle-btn:hover {
        background: rgba(255, 255, 255, 0.25);
    }

    .btn-glass {
        background: rgba(255, 255, 255, 0.1);
        color: #ffffff;
        border: 1px solid rgba(255, 255, 255, 0.15);
        border-radius: 6px;
        font-weight: 600;
        transition: background 0.15s ease;
    }

    .btn-glass:hover {
        background: rgba(255, 255, 255, 0.2);
        color: #ffffff;
    }

    /* Virtual Account Showcase Card */
    .va-highlight-card {
        background: var(--dash-card-bg);
        border: 1px solid var(--dash-card-border);
        border-radius: 6px;
        padding: 1.25rem 1.5rem;
        position: relative;
        overflow: hidden;
    }

    .va-bank-badge {
        font-size: 0.72rem;
        font-weight: 600;
        letter-spacing: 0.4px;
        text-transform: uppercase;
        padding: 3px 8px;
        border-radius: 6px;
        background: #E6F8F5;
        color: #0E7C66;
        border: 1px solid #C2C6CC;
    }

    .va-num-display {
        font-size: 1.35rem;
        font-weight: 700;
        letter-spacing: 1.2px;
        color: #0D1B34;
        font-variant-numeric: tabular-nums;
        font-family: inherit;
    }

    .va-copy-btn {
        background: #E6F8F5;
        color: #0E7C66;
        border: 1px solid #C2C6CC;
        border-radius: 8px;
        padding: 5px 12px;
        font-size: 0.78rem;
        font-weight: 600;
        transition: background-color 0.15s ease;
    }

    .va-copy-btn:hover {
        background: #0E7C66;
        color: #ffffff;
        border-color: #0E7C66;
    }

    /* Search & Category Filter Hub */
    .service-filter-bar {
        display: flex;
        flex-wrap: wrap;
        align-items: center;
        justify-content: space-between;
        gap: 0.75rem;
        margin-bottom: 1.25rem;
    }

    .service-search-box {
        position: relative;
        min-width: 240px;
        max-width: 360px;
        flex: 1;
    }

    .service-search-box i {
        position: absolute;
        left: 12px;
        top: 50%;
        transform: translateY(-50%);
        color: #4A5467;
        font-size: 0.85rem;
    }

    .service-search-box input {
        width: 100%;
        background: #ffffff;
        border: 1px solid var(--dash-card-border);
        border-radius: 6px;
        padding: 8px 12px 8px 34px;
        color: #0D1B34;
        font-size: 0.85rem;
        transition: border-color 0.15s ease;
    }

    .service-search-box input:focus {
        background: #E6F8F5;
        border-color: var(--clr-primary, #0E7C66);
        outline: none;
    }

    .service-search-box input::placeholder { color: #6E7685; }
    .category-pills {
        display: flex;
        gap: 6px;
        overflow-x: auto;
        padding-bottom: 2px;
    }

    .cat-pill {
        background: transparent;
        border: 1px solid var(--dash-card-border);
        color: #4A5467;
        padding: 6px 13px;
        border-radius: 8px;
        font-size: 0.78rem;
        font-weight: 500;
        cursor: pointer;
        transition: background-color 0.15s ease;
        white-space: nowrap;
        user-select: none;
    }

    .cat-pill:hover {
        background: #E6F8F5;
        color: #0D1B34;
    }

    .cat-pill.active {
        background: #0D1B34;
        color: #ffffff;
        border-color: #0D1B34;
    }

    /* Quick Grid & Service Cards */
    .quick-grid {
        display: grid;
        grid-template-columns: repeat(auto-fill, minmax(130px, 1fr));
        gap: 10px;
    }

    .qa-card {
        background: #ffffff;
        border: 1px solid var(--dash-card-border);
        border-radius: 6px;
        padding: 14px 10px;
        text-align: center;
        transition: border-color 0.15s ease, background 0.15s ease;
        text-decoration: none !important;
        position: relative;
        display: flex;
        flex-direction: column;
        align-items: center;
        justify-content: center;
    }

    .qa-card:hover {
        background: #E6F8F5;
        border-color: #2DC4AF;
        transform: none;
        box-shadow: none;
    }

    .qa-icon {
        width: 38px;
        height: 38px;
        border-radius: 8px;
        display: flex;
        align-items: center;
        justify-content: center;
        margin: 0 auto 8px;
        font-size: 1.15rem;
        background: #E6F8F5;
        color: #0E7C66;
    }

    .qa-card:hover .qa-icon {
        background: #E6F8F5;
        transform: none;
    }

    .qa-label {
        font-size: 0.8rem;
        font-weight: 500;
        color: #0D1B34;
        line-height: 1.25;
    }

    .qa-badge {
        position: absolute;
        top: 6px;
        right: 6px;
        font-size: 0.58rem;
        padding: 1px 5px;
        border-radius: 4px;
        color: #fff;
        font-weight: 600;
        text-transform: uppercase;
        letter-spacing: 0.3px;
    }

    /* Panels & Cards */
    .panel-card {
        background: var(--dash-card-bg);
        border: 1px solid var(--dash-card-border);
        border-radius: 6px;
        padding: 1.25rem 1.5rem;
        box-shadow: 0 1px 3px rgba(0, 0, 0, 0.04);
    }

    .panel-hdr {
        display: flex;
        align-items: center;
        justify-content: space-between;
        margin-bottom: 1rem;
    }

    /* Recent Transactions Styling */
    .txn-row-item {
        background: #F2FBFA;
        border: 1px solid var(--dash-card-border);
        border-radius: 6px;
        padding: 10px 14px;
        margin-bottom: 6px;
        display: flex;
        align-items: center;
        gap: 12px;
        transition: background 0.15s ease;
        text-decoration: none !important;
    }

    .txn-row-item:hover {
        background: #E6F8F5;
        border-color: #C2C6CC;
        transform: none;
    }

    .txn-icon {
        width: 34px;
        height: 34px;
        border-radius: 8px;
        display: flex;
        align-items: center;
        justify-content: center;
        font-size: 0.9rem;
        flex-shrink: 0;
    }

    .txn-icon.success {
        background: #E6F8F5;
        color: #0E7C66;
        border: 1px solid #2DC4AF;
    }

    .txn-icon.failed {
        background: #F2FBFA;
        color: #B42318;
        border: 1px solid #B42318;
    }

    .txn-icon.pending {
        background: #F2FBFA;
        color: #8A5A00;
        border: 1px solid #E8B74C;
    }

    /* Mini Stat Items */
    .mini-stat-item {
        display: flex;
        align-items: center;
        gap: 12px;
        padding: 10px 12px;
        background: #F2FBFA;
        border: 1px solid var(--dash-card-border);
        border-radius: 6px;
        transition: background 0.15s ease;
    }

    .mini-stat-item:hover {
        background: #E6F8F5;
        transform: none;
    }

    .mini-stat-item i {
        width: 32px;
        height: 32px;
        display: flex;
        align-items: center;
        justify-content: center;
        background: #E6F8F5;
        border-radius: 8px;
        font-size: 0.9rem;
    }

    /* KYC Badge Pill */
    .kyc-status-badge {
        display: inline-flex;
        align-items: center;
        gap: 5px;
        padding: 3px 10px;
        border-radius: 6px;
        font-size: 0.72rem;
        font-weight: 600;
        letter-spacing: 0.2px;
    }

    .kyc-verified {
        background: #E6F8F5;
        color: #0E7C66;
        border: 1px solid #2DC4AF;
    }

    .kyc-unverified {
        background: #F2FBFA;
        color: #8A5A00;
        border: 1px solid #E8B74C;
    }

    /* Responsive Queries */
    @media (max-width: 991px) {
        .welcome-hero {
            padding: 1.5rem;
        }
        .welcome-heading {
            font-size: 1.35rem;
        }
    }

    @media (max-width: 767px) {
        .service-filter-bar {
            flex-direction: column;
            align-items: stretch;
        }
        .service-search-box {
            max-width: 100%;
        }
        .quick-grid {
            grid-template-columns: repeat(auto-fill, minmax(100px, 1fr));
            gap: 8px;
        }
        .qa-card {
            padding: 12px 6px;
        }
        .qa-icon {
            width: 34px;
            height: 34px;
            font-size: 1rem;
        }
        .qa-label {
            font-size: 0.72rem;
        }
    }

    /* Dark mode (owner test 2026-12-10): navy surfaces, white/teal text.
       Light is the default; this only applies when the user toggles dark.
       Loads after fuwa-desk.css, so dashboard colours are set here. */
    html[data-theme="dark"] {
        --dash-card-bg: #202D44;
        --dash-card-border: rgba(255,255,255,0.14);
        --clr-text-main: #FFFFFF;
        --clr-text-muted: #A3A8B2;
    }
    html[data-theme="dark"] .welcome-hero { background: #202D44; border-color: rgba(255,255,255,0.14); }
    html[data-theme="dark"] .welcome-heading { color: #FFFFFF; }
    html[data-theme="dark"] .welcome-subtext { color: #A3A8B2; }
    html[data-theme="dark"] .h-stat { background: #0D1B34; border-color: rgba(255,255,255,0.14); }
    html[data-theme="dark"] .h-stat-label { color: #A3A8B2; }
    html[data-theme="dark"] .h-stat-val { color: #FFFFFF; }
    html[data-theme="dark"] .h-stat > i, html[data-theme="dark"] .h-stat .h-stat-icon { color: #2DC4AF !important; }
    html[data-theme="dark"] .hero-badges .badge { background: #0D1B34 !important; color: #2DC4AF !important; border: 1px solid #2DC4AF; }
    html[data-theme="dark"] .kyc-verified { background: #0D1B34; color: #2DC4AF; border-color: #2DC4AF; }
    html[data-theme="dark"] .kyc-unverified { background: #0D1B34; color: #E8B74C; border-color: #E8B74C; }
    html[data-theme="dark"] .hero-wallet-card { background: #0D1B34; border-color: rgba(255,255,255,0.2); }
    html[data-theme="dark"] .va-highlight-card, html[data-theme="dark"] .panel-card { background: #202D44; border-color: rgba(255,255,255,0.14); color: #FFFFFF; }
    html[data-theme="dark"] .va-num-display { color: #FFFFFF; }
    html[data-theme="dark"] .va-bank-badge, html[data-theme="dark"] .va-copy-btn { background: #0D1B34; color: #2DC4AF; border-color: rgba(255,255,255,0.28); }
    html[data-theme="dark"] .service-search-box input { background: #0D1B34; border-color: rgba(255,255,255,0.28); color: #FFFFFF; }
    html[data-theme="dark"] .service-search-box input::placeholder { color: #A3A8B2; }
    html[data-theme="dark"] .service-search-box i { color: #A3A8B2; }
    html[data-theme="dark"] .cat-pill { border-color: rgba(255,255,255,0.28); color: #A3A8B2; }
    html[data-theme="dark"] .cat-pill:hover { background: #0D1B34; color: #FFFFFF; }
    html[data-theme="dark"] .cat-pill.active { background: #2DC4AF; border-color: #2DC4AF; color: #0D1B34; }
    html[data-theme="dark"] .qa-card { background: #202D44; border-color: rgba(255,255,255,0.14); }
    html[data-theme="dark"] .qa-card:hover { background: #0D1B34; border-color: #2DC4AF; }
    html[data-theme="dark"] .qa-icon { background: #0D1B34; color: #2DC4AF; }
    html[data-theme="dark"] .qa-label { color: #FFFFFF; }
    html[data-theme="dark"] .txn-row-item, html[data-theme="dark"] .mini-stat-item { background: #0D1B34; border-color: rgba(255,255,255,0.14); color: #FFFFFF; }
    html[data-theme="dark"] .txn-row-item:hover, html[data-theme="dark"] .mini-stat-item:hover { background: #202D44; }
    html[data-theme="dark"] .mini-stat-item i { background: #202D44; color: #2DC4AF; }
    html[data-theme="dark"] .txn-icon.success { background: #0D1B34; color: #2DC4AF; }
    html[data-theme="dark"] .txn-icon.failed { background: #0D1B34; color: #F97066; }
    html[data-theme="dark"] .txn-icon.pending { background: #0D1B34; color: #E8B74C; }
</style>
@endpush
