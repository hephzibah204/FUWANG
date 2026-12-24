
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="UTF-8">
    <meta name="description" content="@yield('meta_description', \App\Models\SystemSetting::get('seo_description', 'Your comprehensive Nigerian identity verification and legal services platform.'))">
    <meta name="keywords" content="@yield('meta_keywords', \App\Models\SystemSetting::get('seo_keywords', 'verification, identity, legal hub, NIN, BVN'))">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>@yield('title', \App\Models\SystemSetting::get('seo_title', \App\Models\SystemSetting::get('site_name', config('app.name'))))</title>
    <link rel="canonical" href="@yield('canonical', url()->current())">
    <meta property="og:title" content="@yield('og_title', trim($__env->yieldContent('title')) ?: \App\Models\SystemSetting::get('seo_title', \App\Models\SystemSetting::get('site_name', config('app.name'))))">
    <meta property="og:description" content="@yield('og_description', trim($__env->yieldContent('meta_description')) ?: \App\Models\SystemSetting::get('seo_description', ''))">
    <meta property="og:type" content="@yield('og_type', 'website')">
    <meta property="og:url" content="{{ request()->fullUrl() }}">
    @php
        $siteLogo = \App\Models\SystemSetting::get('site_logo_url');
        if (!$siteLogo && file_exists(public_path('images/logo.png'))) {
            $siteLogo = '/images/logo.png';
        }
        $ogImg = \App\Models\SystemSetting::get('seo_default_image_url') ?: $siteLogo;
    @endphp
    @if($ogImg)
        <meta property="og:image" content="{{ $ogImg }}">
    @endif
    <meta name="twitter:card" content="summary_large_image">
    <meta name="twitter:title" content="@yield('og_title', trim($__env->yieldContent('title')) ?: \App\Models\SystemSetting::get('seo_title', \App\Models\SystemSetting::get('site_name', config('app.name'))))">
    <meta name="twitter:description" content="@yield('og_description', trim($__env->yieldContent('meta_description')) ?: \App\Models\SystemSetting::get('seo_description', ''))">
    @if($ogImg)
        <meta name="twitter:image" content="{{ $ogImg }}">
    @endif
    
    @php
        $favUrl = \App\Models\SystemSetting::get('site_favicon_url');
        if (!$favUrl && file_exists(public_path('images/favicon.png'))) {
            $favUrl = '/images/favicon.png';
        } elseif (!$favUrl && file_exists(public_path('favicon.ico'))) {
            $favUrl = '/favicon.ico';
        }
    @endphp
    @if($favUrl)
        <link rel="icon" type="image/png" href="{{ $favUrl }}">
    @endif

    @php
        $siteName = \App\Models\SystemSetting::get('site_name', config('app.name'));
        $siteUrl = url('/');
        $schema = [
            '@context' => 'https://schema.org',
            '@type' => 'WebSite',
            'name' => $siteName,
            'url' => $siteUrl,
        ];
        if ($ogImg) {
            $schema['image'] = $ogImg;
        }
    @endphp
    <script type="application/ld+json" nonce="{{ $cspNonce ?? '' }}">{{ json_encode($schema, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) }}</script>

    <!-- Fonts -->
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link rel="dns-prefetch" href="https://fonts.googleapis.com">
    <link href="https://fonts.googleapis.com/css2?family=Outfit:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">

    @php
        $assetPrefix = rtrim(preg_replace('#/index\.php$#', '', request()->getBaseUrl()), '/');
    @endphp

    <!-- Fuwa.NG Styles -->
    <link rel="stylesheet" href="{{ $assetPrefix . '/assets/nexus/css/nexus.css?v=' . @filemtime(public_path('assets/nexus/css/nexus.css')) }}">
    <link rel="stylesheet" href="{{ $assetPrefix . '/assets/nexus/css/payment-modal.css?v=' . @filemtime(public_path('assets/nexus/css/payment-modal.css')) }}">
    <link rel="stylesheet" href="{{ $assetPrefix . '/assets/nexus/css/fuwa-desk.css?v=' . @filemtime(public_path('assets/nexus/css/fuwa-desk.css')) }}">
    <!-- Payment Gateway Scripts -->
    <script src="https://js.paystack.co/v1/inline.js" defer></script>
    <script src="https://checkout.flutterwave.com/v3.js" defer></script>
    <script src="https://sdk.monnify.com/plugin/monnify.js" defer></script>
    <meta name="auth-user-email" content="{{ Auth::check() ? Auth::user()->email : '' }}">
    <meta name="auth-user-name" content="{{ Auth::check() ? (Auth::user()->fullname ?? Auth::user()->username) : '' }}">
    <script nonce="{{ $cspNonce ?? '' }}">
        const authEmailMeta = document.querySelector('meta[name="auth-user-email"]');
        const authNameMeta = document.querySelector('meta[name="auth-user-name"]');
        window.authUserEmail = authEmailMeta ? authEmailMeta.getAttribute('content') : null;
        window.authUserName = authNameMeta ? authNameMeta.getAttribute('content') : null;
    </script>
    
    @vite(['resources/js/vendor.js', 'resources/js/app.js', 'resources/js/layout.js'])
    
    <!-- Theme Detection (Eliminates Flash of Unstyled Theme) -->
    <script nonce="{{ $cspNonce ?? '' }}">
        (function() {
            try {
                var savedTheme = localStorage.getItem('theme');
                if (!savedTheme && localStorage.getItem('high-contrast') === 'true') {
                    savedTheme = 'light';
                }
                var theme = (savedTheme === 'light' || savedTheme === 'dark') ? savedTheme : 'light';
                document.documentElement.setAttribute('data-theme', theme);
                if (theme === 'light') {
                    document.documentElement.classList.add('theme-light');
                } else {
                    document.documentElement.classList.add('theme-dark');
                }
            } catch (e) {}
        })();
    </script>

    <style>
        :root {
            --sidebar-w: 260px;
            --clr-primary: {{ \App\Models\SystemSetting::get('theme_primary', '#0E7C66') }};
            --clr-primary-hover: {{ \App\Models\SystemSetting::get('theme_primary_hover', '#0E7C66') }};
            --clr-accent-1: {{ \App\Models\SystemSetting::get('theme_accent_1', '#2DC4AF') }};
            --clr-accent-2: {{ \App\Models\SystemSetting::get('theme_accent_2', '#0E7C66') }};
            --clr-accent-3: {{ \App\Models\SystemSetting::get('theme_accent_3', '#E8B74C') }};
            --select-surface: #0D1B34;
            --select-surface-hover: #0D1B34;
            --select-surface-disabled: #0D1B34;
            --select-border: rgba(148, 163, 184, 0.38);
            --select-text: #F2FBFA;
            --select-muted: #4A5467;
            --option-surface: #ffffff;
            --option-surface-hover: #F2FBFA;
            --option-selected: #E6F8F5;
            --option-text: #0D1B34;
        }

        [data-theme="light"],
        html.theme-light,
        body.theme-light {
            --clr-bg: #F2FBFA;
            --clr-bg-card: #ffffff;
            --clr-bg-nav: rgba(255, 255, 255, 0.95);
            --clr-text-main: #0D1B34;
            --clr-text-muted: #4A5467;
            --border-glass: 1px solid #E2E4E7;
            --shadow-glow: 0 4px 20px rgba(0, 0, 0, 0.05);

            --select-surface: #ffffff;
            --select-surface-hover: #F2FBFA;
            --select-surface-disabled: #F2FBFA;
            --select-border: #C2C6CC;
            --select-text: #0D1B34;
            --select-muted: #4A5467;
            --option-surface: #ffffff;
            --option-surface-hover: #F2FBFA;
            --option-selected: #E6F8F5;
            --option-text: #0D1B34;
        }
        
        body {
            background-color: var(--clr-bg);
            color: var(--clr-text-main);
            font-family: 'Outfit', sans-serif;
            transition: background-color 0.25s ease, color 0.25s ease;
        }

        .topbar-greeting { white-space: nowrap; }

        .search-hub-wrapper { position: relative; max-width: 400px; }
        .search-hub-wrapper i { position: absolute; left: 15px; top: 50%; transform: translateY(-50%); color: var(--clr-text-muted); pointer-events: none; }
        .search-hub-wrapper input { width: 100%; background: rgba(255,255,255,0.05); border: var(--border-glass); border-radius: 12px; padding: 10px 15px 10px 45px; color: var(--clr-text-main); font-size: 0.9rem; transition: all 0.3s ease; }
        .search-hub-wrapper input:focus { background: rgba(255,255,255,0.08); border-color: var(--clr-primary); box-shadow: 0 0 15px rgba(45,196,175, 0.2); outline: none; }
        .search-results-dropdown { position: absolute; top: 100%; left: 0; right: 0; background: var(--clr-bg-nav); border: var(--border-glass); border-radius: 12px; margin-top: 10px; z-index: 1000; max-height: 300px; overflow-y: auto; box-shadow: 0 15px 30px rgba(0,0,0,0.5); }
        .search-result-item { display: flex; align-items: center; gap: 12px; padding: 12px 15px; color: var(--clr-text-muted); text-decoration: none; transition: all 0.2s ease; border-bottom: 1px solid rgba(255,255,255,0.05); }
        .search-result-item:last-child { border-bottom: none; }
        .search-result-item:hover { background: rgba(255,255,255,0.05); color: var(--clr-text-main); text-decoration: none; }
        .search-result-item i { font-size: 1.1rem; width: 20px; text-align: center; }
        .search-result-info { flex: 1; }
        .search-result-title { display: block; font-weight: 600; font-size: 0.9rem; color: var(--clr-text-main); }
        .search-result-category { display: block; font-size: 0.75rem; color: var(--clr-text-muted); }

        .fade-in { animation: fadeIn 0.3s ease; }
        @keyframes fadeIn { from { opacity: 0; transform: translateY(10px); } to { opacity: 1; transform: translateY(0); } }

        /* Bootstrap Overrides for Fuwa.NG */
        .modal-content { background: var(--clr-bg-card); backdrop-filter: blur(20px); border: var(--border-glass); border-radius: 20px; color: var(--clr-text-main); }
        .form-control { background: rgba(255,255,255,0.05); border: var(--border-glass); color: var(--clr-text-main); border-radius: 12px; padding: 12px; }
        .form-control:focus { background: rgba(255,255,255,0.08); border-color: var(--clr-primary); color: var(--clr-text-main); box-shadow: none; }
        select.form-control {
            background-color: var(--select-surface) !important;
            color: var(--select-text) !important;
            border-color: var(--select-border) !important;
        }
        select.form-control:hover { background-color: var(--select-surface-hover) !important; }
        select.form-control:focus {
            background-color: var(--select-surface-hover) !important;
            border-color: var(--clr-primary) !important;
            color: var(--select-text) !important;
            box-shadow: 0 0 0 0.2rem rgba(45,196,175, 0.18) !important;
        }
        select.form-control:disabled {
            background-color: var(--select-surface-disabled) !important;
            color: var(--select-muted) !important;
            border-color: rgba(148, 163, 184, 0.22) !important;
            opacity: 1;
            cursor: not-allowed;
        }
        select.form-control option {
            color: var(--option-text);
            background: var(--option-surface);
        }
        select.form-control option:hover,
        select.form-control option:focus {
            color: var(--option-text);
            background: var(--option-surface-hover);
        }
        select.form-control option:checked,
        select.form-control option[selected] {
            color: var(--option-text);
            background: var(--option-selected);
        }
        .btn-primary { background: linear-gradient(135deg, var(--clr-primary), var(--clr-primary-hover)); border: none; border-radius: 12px; padding: 12px 24px; font-weight: 600; }
        .btn-primary:hover { transform: translateY(-2px); box-shadow: var(--shadow-glow); }
        .dropdown-menu { background: var(--clr-bg-nav); backdrop-filter: blur(15px); border: var(--border-glass); border-radius: 15px; }
        .dropdown-item { color: var(--clr-text-muted); padding: 10px 20px; }
        .dropdown-item:hover { background: rgba(255,255,255,0.05); color: var(--clr-text-main); }

        /* High Contrast Support Global */
        body.high-contrast {
            --clr-bg: #0D1B34;
            --clr-bg-card: #0D1B34;
            --clr-bg-nav: #0D1B34;
            --border-glass: 1px solid #202D44;
            --clr-text-main: #fff;
            --clr-text-muted: #C2C6CC;
            --clr-primary: #fff;
            --clr-primary-hover: #F2FBFA;
            background-color: #0D1B34 !important;
            color: #fff !important;
        }
        body.high-contrast .glass-card, 
        body.high-contrast .card,
        body.high-contrast .sidebar,
        body.high-contrast .dropdown-menu,
        body.high-contrast .modal-content,
        body.high-contrast .panel-card {
            background: #0D1B34 !important;
            border: 1px solid #4A5467 !important;
            backdrop-filter: none !important;
            box-shadow: none !important;
        }
        body.high-contrast .bg-glow {
            display: none !important;
        }
        body.high-contrast .text-primary,
        body.high-contrast .text-muted,
        body.high-contrast .text-white-50 {
            color: #fff !important;
        }
        body.high-contrast .btn-primary {
            background: #fff !important;
            color: #0D1B34 !important;
            border: 2px solid #fff !important;
        }

        /* Micro-Animations */
        .fade-up { animation: fadeUp 0.5s ease forwards; opacity: 0; }
        @keyframes fadeUp { from { opacity: 0; transform: translateY(20px); } to { opacity: 1; transform: translateY(0); } }
        
        .stagger-1 { animation-delay: 0.1s; }
        .stagger-2 { animation-delay: 0.2s; }
        .stagger-3 { animation-delay: 0.3s; }
        .stagger-4 { animation-delay: 0.4s; }

        /* Toast UI */
        .nexus-toast-container { position: fixed; top: 20px; right: 20px; z-index: 9999; display: flex; flex-direction: column; gap: 10px; }
        .nexus-toast { background: var(--clr-bg-card); backdrop-filter: blur(15px); border: var(--border-glass); border-radius: 12px; padding: 12px 20px; min-width: 280px; display: flex; align-items: center; gap: 15px; box-shadow: 0 10px 30px rgba(0,0,0,0.5); border-left: 4px solid var(--clr-primary); transform: translateX(120%); transition: all 0.4s cubic-bezier(0.175, 0.885, 0.32, 1.275); }
        .nexus-toast.show { transform: translateX(0); }
        .nexus-toast.success { border-left-color: var(--clr-accent-1); }
        .nexus-toast.error { border-left-color: #B42318; }
        .nexus-toast-icon { font-size: 1.2rem; }
        .nexus-toast-msg { flex: 1; font-size: 0.9rem; }

        /* Logout Button Modern Styling */
        .logout-btn {
            width: 40px;
            height: 40px;
            border-radius: 12px;
            background: rgba(239, 68, 68, 0.1);
            border: 1px solid rgba(239, 68, 68, 0.2);
            color: #B42318;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            cursor: pointer;
            transition: all 0.25s cubic-bezier(0.4, 0, 0.2, 1);
            font-size: 1rem;
            flex-shrink: 0;
            outline: none;
        }
        .logout-btn:hover {
            background: #B42318;
            color: #ffffff;
            border-color: #B42318;
            transform: scale(1.08);
            box-shadow: 0 4px 15px rgba(239, 68, 68, 0.35);
        }
        .logout-btn:active {
            transform: scale(0.96);
        }
        .logout-btn-pill {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 8px;
            padding: 10px 20px;
            border-radius: 12px;
            background: rgba(239, 68, 68, 0.1);
            border: 1px solid rgba(239, 68, 68, 0.25);
            color: #B42318;
            font-weight: 700;
            font-size: 0.9rem;
            cursor: pointer;
            transition: all 0.25s ease;
            width: 100%;
        }
        .logout-btn-pill:hover {
            background: linear-gradient(135deg, #B42318, #B42318);
            color: #ffffff;
            border-color: #B42318;
            transform: translateY(-2px);
            box-shadow: 0 6px 20px rgba(239, 68, 68, 0.35);
        }

        /* Footer identity service list: desktop only, never on mobile */
        .footer-identity-desktop { display: none; }
        @media (min-width: 992px) {
            .footer-identity-desktop { display: block; }
        }

        /* Mobile Navbar Fixes */
        @media (max-width: 991.98px) {
            .public-nav .navbar-collapse {
                background: #0D1B34 !important; /* Solid dark navy so .text-white links stay readable in light mode */
                padding: 1.5rem;
                border-radius: 1rem;
                margin-top: 1rem;
                border: var(--border-glass);
                box-shadow: 0 10px 30px rgba(0, 0, 0, 0.8);
                max-height: calc(100vh - 100px);
                overflow-y: auto;
                position: relative;
                z-index: 1050;
            }
            .public-nav .navbar-nav .nav-item {
                padding: 0.5rem 0;
                border-bottom: 1px solid rgba(255,255,255,0.05);
            }
            .public-nav .navbar-nav .nav-item:last-child {
                border-bottom: none;
            }
            .public-nav .nav-actions {
                margin-top: 1.5rem;
                flex-direction: column !important;
                align-items: stretch !important;
                gap: 1rem !important;
            }
            .public-nav .nav-actions .btn {
                width: 100%;
                text-align: center;
                margin: 0;
            }
        }
        
        /* Desktop Navbar Fixes */
        @media (min-width: 992px) {
            .public-nav {
                z-index: 1050 !important;
                background: rgba(13,27,52, 0.95) !important; /* Slightly more opaque for better contrast */
            }
            .public-nav .navbar-collapse {
                background: transparent;
            }
            .main, .home-sales {
                position: relative;
                z-index: 1; /* Ensure content stays below the fixed navbar */
            }
        }
        .sidebar-nav::-webkit-scrollbar {
            height: 4px;
        }
        .sidebar-nav::-webkit-scrollbar-thumb {
            background-color: rgba(255,255,255,0.2);
            border-radius: 4px;
        }
        @media (max-width: 992px) {
            .sidebar-nav::-webkit-scrollbar {
                width: 4px;
                height: auto;
            }
            .public-nav .navbar-nav {
                flex-direction: column !important;
            }
        }
        .public-nav .dropdown-menu {
            background: rgba(11, 17, 33, 0.98);
            backdrop-filter: blur(20px);
            border: 1px solid rgba(255, 255, 255, 0.12) !important;
            border-radius: 12px;
            box-shadow: 0 12px 32px rgba(0,0,0,0.5);
            padding: 8px;
            min-width: 210px;
        }
        .public-nav .dropdown-item {
            color: #C2C6CC;
            border-radius: 8px;
            padding: 9px 14px;
            font-size: 0.85rem;
            display: flex;
            align-items: center;
            transition: all 0.2s ease;
        }
        .public-nav .dropdown-item:hover,
        .public-nav .dropdown-item:focus {
            background: rgba(255, 255, 255, 0.08);
            color: #fff;
            transform: translateX(3px);
        }
        .public-nav .dropdown-toggle::after {
            vertical-align: middle;
            margin-left: 6px;
            border-top-color: rgba(255,255,255,0.7);
        }
        @media (min-width: 992px) {
            .public-nav .nav-item.dropdown:hover .dropdown-menu {
                display: block;
                margin-top: 0;
            }
        }
    </style>
    
    @stack('styles')
</head>
@php
    $rawUser = Auth::user();
    $webUser = Auth::guard('web')->user() ?? ($rawUser instanceof \App\Models\User ? $rawUser : null);
    $adminUser = Auth::guard('admin')->user();
    $logisticsStaffUser = Auth::guard('logistics_staff')->user() ?? ($rawUser instanceof \App\Models\LogisticsStaff ? $rawUser : null);
    $auctionAdminUser = Auth::guard('auction_admin')->user() ?? ($rawUser instanceof \App\Models\AuctionAdmin ? $rawUser : null);
    $authUser = $webUser ?: ($adminUser ?: ($logisticsStaffUser ?: $auctionAdminUser));
    $isAuthed = (bool) $authUser;
    $adminPath = trim((string) config('app.admin_path', 'admin'), '/');
    $onAdminArea = $adminPath !== '' && (request()->is($adminPath) || request()->is($adminPath . '/*'));
    $routeName = request()->route()?->getName();
    if (! $onAdminArea && is_string($routeName) && str_starts_with($routeName, 'admin.')) {
        $onAdminArea = true;
    }
    // Full admin chrome only on admin URLs, both guards can be logged in at once (same session).
    $showFullAdminSidebar = (bool) $adminUser && $onAdminArea;
    $displayUser = ($onAdminArea && $adminUser) ? $adminUser : ($authUser ?? null);
    $webUnreadCount = ($webUser && method_exists($webUser, 'unreadNotifications')) ? (int) $webUser->unreadNotifications()->count() : 0;
    $isAuthPage = request()->routeIs(
        'login', 'register', 'password.*', 'admin.login', 'admin.2fa.*',
        'logistics.ops.login', 'auction.login', 'auction.register',
        '2fa.*', 'auth.google.*', 'verification.*'
    );

    $isPublicRoute = request()->routeIs(
        'home',
        'blog.*',
        'pages.*',
        'public.*',
        'webinars.*',
        'agent.landing',
        'agent.register',
        'agent.search_preapproved',
        'agent.send_claim_otp',
        'agent.register.submit',
        'agent.id_card.verify',
        'logistics.home',
        'logistics.track',
        'logistics.states',
        'logistics.centers',
        'logistics.pricing.*',
        'email.unsubscribe',
        'developer.docs',
        'developer.docs.*',
        'developer.openapi.*',
        'developer.postman.*'
    ) || request()->is('/')
      || request()->is('explore*')
      || request()->is('webinars*')
      || request()->is('blog*')
      || request()->is('pages*')
      || request()->is('agents*')
      || request()->is('logistics*');

    $isExplicitPublicPage = trim($__env->yieldContent('is_public_page')) === 'true';
    $isPublicPage = ($isPublicRoute || $isExplicitPublicPage) && ! $onAdminArea;

    $showDashboardChrome = $isAuthed && ! $isAuthPage && ! $isPublicPage;
@endphp
<body class="{{ $showDashboardChrome ? 'dashboard-body' : '' }}">
    @if(!$showDashboardChrome)
        <!-- Background Elements (Public Only) -->
        <div class="bg-glow blob-1"></div>
        <div class="bg-glow blob-2"></div>
    @endif

    @php 
        $hideNav = trim($__env->yieldContent('hide_nav')) === 'true';
    @endphp

    @if($showDashboardChrome)
    <!-- Top Horizontal Navigation -->
    <aside class="sidebar" id="sidebar" aria-label="Main Navigation" role="navigation">
        <div class="sidebar-header">
            <a href="{{ url('/') }}" class="sidebar-logo text-decoration-none" aria-label="Fuwa.NG home">
                <img src="{{ asset('images/logo-horizontal.png') }}" alt="Fuwa.NG" loading="lazy" decoding="async" style="height: 30px; width: auto;">
            </a>
        </div>

        <nav class="sidebar-nav">
            <div class="nav-item">
                <a href="{{ url('/') }}"><i class="fa-solid fa-house"></i> <span class="nav-text">Home</span></a>
            </div>
            @if($showFullAdminSidebar)
            <div class="nav-section">Admin</div>
            <div class="nav-item {{ Request::routeIs('admin.dashboard') ? 'active' : '' }}">
                <a href="{{ route('admin.dashboard') }}"><i class="fa-solid fa-gauge-high"></i> <span class="nav-text">Dashboard</span></a>
            </div>
            
            <div class="nav-item has-submenu">
                <button type="button" class="submenu-toggle" aria-expanded="false"><i class="fa-solid fa-layer-group"></i> <span class="nav-text">Catalog</span> <i class="fa-solid fa-chevron-down ms-auto small submenu-arrow"></i></button>
                <div class="submenu" role="region">
                    <a href="{{ route('admin.services.index') }}" class="{{ Request::routeIs('admin.services.*') ? 'active' : '' }}">Services</a>
                    <a href="{{ route('admin.vtu.pricing') }}" class="{{ Request::routeIs('admin.vtu.pricing*') ? 'active' : '' }}">VTU Pricing</a>
                    <a href="{{ route('admin.custom_apis.index') }}" class="{{ Request::routeIs('admin.custom_apis.*') ? 'active' : '' }}">Custom APIs</a>
                </div>
            </div>

            <div class="nav-item has-submenu">
                <button type="button" class="submenu-toggle" aria-expanded="false"><i class="fa-solid fa-users"></i> <span class="nav-text">Users & Access</span> <i class="fa-solid fa-chevron-down ms-auto small submenu-arrow"></i></button>
                <div class="submenu" role="region">
                    <a href="{{ route('admin.users.index') }}" class="{{ Request::routeIs('admin.users.*') ? 'active' : '' }}">Users</a>
                    @if(Auth::guard('admin')->user()?->hasPermission('manage_admins'))
                    <a href="{{ route('admin.admins.index') }}" class="{{ Request::routeIs('admin.admins.*') ? 'active' : '' }}">System Admins</a>
                    @endif
                    @if(Auth::guard('admin')->user()?->hasPermission('manage_roles'))
                    <a href="{{ route('admin.roles.index') }}" class="{{ Request::routeIs('admin.roles.*') ? 'active' : '' }}">Roles & Permissions</a>
                    @endif
                </div>
            </div>

            @php
                $sidebarPendingAgents = \App\Models\EnrollmentAgent::where('status', 'pending')->count();
                $sidebarOpenAgentIssues = \App\Models\Ticket::whereNotNull('agent_id')->where('status', 'open')->count();
                $sidebarPendingLicenses = \App\Models\EnrollmentAgent::where('license_status', 'pending_review')->count();
                $sidebarAgentAttentionCount = $sidebarPendingAgents + $sidebarOpenAgentIssues + $sidebarPendingLicenses;
            @endphp
            <div class="nav-item has-submenu {{ Request::routeIs('admin.agents.*') ? 'open' : '' }}">
                <button type="button" class="submenu-toggle {{ Request::routeIs('admin.agents.*') ? 'active' : '' }}" aria-expanded="{{ Request::routeIs('admin.agents.*') ? 'true' : 'false' }}">
                    <i class="fa-solid fa-id-card-clip text-emerald-400"></i>
                    <span class="nav-text font-medium">Agency Network</span>
                    @if($sidebarAgentAttentionCount > 0)
                        <span class="badge bg-danger rounded-pill px-1.5 py-0.5 text-2xs ms-1" title="{{ $sidebarPendingAgents }} pending approvals, {{ $sidebarPendingLicenses }} license reviews, {{ $sidebarOpenAgentIssues }} open tickets">{{ $sidebarAgentAttentionCount }}</span>
                    @endif
                    <i class="fa-solid fa-chevron-down ms-auto small submenu-arrow"></i>
                </button>
                <div class="submenu" role="region">
                    <a href="{{ route('admin.agents.overview') }}" class="{{ Request::routeIs('admin.agents.overview') ? 'active' : '' }}">
                        <i class="fa-solid fa-chart-pie me-2 text-xs opacity-75"></i> Command Center
                    </a>
                    <a href="{{ route('admin.agents.index') }}" class="{{ Request::routeIs('admin.agents.index') || Request::routeIs('admin.agents.show') || Request::routeIs('admin.agents.edit') ? 'active' : '' }}">
                        <i class="fa-solid fa-users-gear me-2 text-xs opacity-75"></i> Agent Directory
                        @if($sidebarPendingAgents > 0)
                            <span class="badge bg-warning text-dark rounded-pill text-2xs ms-auto">{{ $sidebarPendingAgents }}</span>
                        @endif
                    </a>
                    <a href="{{ route('admin.agents.licenses.index') }}" class="{{ Request::routeIs('admin.agents.licenses.*') ? 'active' : '' }}">
                        <i class="fa-solid fa-certificate me-2 text-xs text-warning opacity-75"></i> NIN Licenses
                        @if($sidebarPendingLicenses > 0)
                            <span class="badge bg-warning text-dark rounded-pill text-2xs ms-auto">{{ $sidebarPendingLicenses }}</span>
                        @endif
                    </a>
                    <a href="{{ route('admin.agents.notifications.index') }}" class="{{ Request::routeIs('admin.agents.notifications.*') ? 'active' : '' }}">
                        <i class="fa-solid fa-bullhorn me-2 text-xs opacity-75"></i> Broadcast & Alerts
                    </a>
                    <a href="{{ route('admin.agents.roster.index') }}" class="{{ Request::routeIs('admin.agents.roster.*') ? 'active' : '' }}">
                        <i class="fa-solid fa-clipboard-user me-2 text-xs opacity-75"></i> Master Roster
                    </a>
                    <a href="{{ route('admin.agents.pricing') }}" class="{{ Request::routeIs('admin.agents.pricing*') ? 'active' : '' }}">
                        <i class="fa-solid fa-tags me-2 text-xs text-emerald-400 opacity-75"></i> NIN Agent Pricing
                    </a>
                    <a href="{{ route('admin.agents.leaderboard') }}" class="{{ Request::routeIs('admin.agents.leaderboard*') ? 'active' : '' }}">
                        <i class="fa-solid fa-trophy me-2 text-xs opacity-75"></i> Leaderboard & MVA
                    </a>
                    <a href="{{ route('admin.agents.issues.index') }}" class="{{ Request::routeIs('admin.agents.issues.*') ? 'active' : '' }}">
                        <i class="fa-solid fa-headset me-2 text-xs opacity-75"></i> Hardware & Issues
                        @if($sidebarOpenAgentIssues > 0)
                            <span class="badge bg-danger rounded-pill text-2xs ms-auto">{{ $sidebarOpenAgentIssues }}</span>
                        @endif
                    </a>
                    <a href="{{ route('admin.agents.upload_preapproved') }}" class="{{ Request::routeIs('admin.agents.upload_preapproved*') ? 'active' : '' }}">
                        <i class="fa-solid fa-file-import me-2 text-xs opacity-75"></i> Import Roster (CSV)
                    </a>
                </div>
            </div>

            <div class="nav-item has-submenu">
                <button type="button" class="submenu-toggle" aria-expanded="false"><i class="fa-solid fa-chart-line"></i> <span class="nav-text">Monitoring</span> <i class="fa-solid fa-chevron-down ms-auto small submenu-arrow"></i></button>
                <div class="submenu" role="region">
                    <a href="{{ route('admin.transactions.index') }}" class="{{ Request::routeIs('admin.transactions.*') ? 'active' : '' }}">Transactions</a>
                    <a href="{{ route('admin.verifications.index') }}" class="{{ Request::routeIs('admin.verifications.index') ? 'active' : '' }}">Verification Vault</a>
                    <a href="{{ route('admin.verifications.nin_modifications.index') }}" class="{{ Request::routeIs('admin.verifications.nin_modifications.*') ? 'active' : '' }}">NIN Modifications</a>
                    <a href="{{ route('admin.verifications.ipe_clearance.index') }}" class="{{ Request::routeIs('admin.verifications.ipe_clearance.*') ? 'active' : '' }}">IPE Clearance</a>
                    <a href="{{ route('admin.verifications.nin_validation.index') }}" class="{{ Request::routeIs('admin.verifications.nin_validation.*') ? 'active' : '' }}">NIN Validation</a>
                </div>
            </div>

            <div class="nav-item has-submenu">
                <button type="button" class="submenu-toggle" aria-expanded="false"><i class="fa-solid fa-bullhorn"></i> <span class="nav-text">Engagement</span> <i class="fa-solid fa-chevron-down ms-auto small submenu-arrow"></i></button>
                <div class="submenu" role="region">
                    <a href="{{ route('admin.broadcasts.index') }}" class="{{ Request::routeIs('admin.broadcasts.*') ? 'active' : '' }}">Broadcasts</a>
                    <a href="{{ route('admin.webinars.index') }}" class="{{ Request::routeIs('admin.webinars.*') ? 'active' : '' }}">Webinars</a>
                    @if(Auth::guard('admin')->user()?->is_super_admin)
                    <a href="{{ route('admin.direct_messages.index') }}" class="{{ Request::routeIs('admin.direct_messages.*') ? 'active' : '' }}">Direct Messages</a>
                    <a href="{{ route('admin.email_campaigns.index') }}" class="{{ Request::routeIs('admin.email_campaigns.*') ? 'active' : '' }}">Email Campaigns</a>
                    <a href="{{ route('admin.sms_campaigns.index') }}" class="{{ Request::routeIs('admin.sms_campaigns.*') ? 'active' : '' }}">SMS Campaigns</a>
                    @endif
                    <a href="{{ route('admin.tickets') }}" class="{{ Request::routeIs('admin.tickets*') ? 'active' : '' }}">Support Tickets</a>
                </div>
            </div>

            @php
                $contentAdmin = Auth::guard('admin')->user();
                $canManageBlog = $contentAdmin && $contentAdmin->hasPermission('manage_blog');
                $canManagePages = $contentAdmin && $contentAdmin->hasPermission('manage_pages');
            @endphp
            @if($canManageBlog || $canManagePages)
            <div class="nav-item has-submenu">
                <button type="button" class="submenu-toggle" aria-expanded="false"><i class="fa-solid fa-globe"></i> <span class="nav-text">Content</span> <i class="fa-solid fa-chevron-down ms-auto small submenu-arrow"></i></button>
                <div class="submenu" role="region">
                    @if($canManageBlog)
                    <a href="{{ route('admin.posts.index') }}" class="{{ Request::routeIs('admin.posts.*') ? 'active' : '' }}">Blog Posts</a>
                    @endif
                    @if($canManagePages)
                    <a href="{{ route('admin.pages.index') }}" class="{{ Request::routeIs('admin.pages.*') ? 'active' : '' }}">Pages</a>
                    @endif
                </div>
            </div>
            @endif

            <div class="nav-item has-submenu">
                <button type="button" class="submenu-toggle" aria-expanded="false"><i class="fa-solid fa-sitemap"></i> <span class="nav-text">Operations</span> <i class="fa-solid fa-chevron-down ms-auto small submenu-arrow"></i></button>
                <div class="submenu" role="region">
                    <a href="{{ route('admin.operations.invoices') }}" class="{{ Request::routeIs('admin.operations.invoices') ? 'active' : '' }}">Invoices</a>
                    <a href="{{ route('admin.operations.logistics') }}" class="{{ Request::routeIs('admin.operations.logistics') ? 'active' : '' }}">Logistics</a>
                    <a href="{{ route('admin.operations.notary') }}" class="{{ Request::routeIs('admin.operations.notary') ? 'active' : '' }}">Notary</a>
                    @if(\Illuminate\Support\Facades\Route::has('admin.shipping-providers.index'))
                        <a href="{{ route('admin.shipping-providers.index') }}" class="{{ Request::routeIs('admin.shipping-providers.*') ? 'active' : '' }}">Shipping</a>
                    @endif
                </div>
            </div>

            <div class="nav-item has-submenu">
                <button type="button" class="submenu-toggle" aria-expanded="false"><i class="fa-solid fa-wrench"></i> <span class="nav-text">System</span> <i class="fa-solid fa-chevron-down ms-auto small submenu-arrow"></i></button>
                <div class="submenu" role="region">
                    <a href="{{ route('admin.settings.index') }}" class="{{ Request::routeIs('admin.settings.*') ? 'active' : '' }}">Settings</a>
                    <a href="{{ route('admin.sandbox.index') }}" class="{{ Request::routeIs('admin.sandbox.*') ? 'active' : '' }}">Sandbox</a>
                    @if(Auth::guard('admin')->user()?->is_super_admin)
                    <a href="{{ route('admin.developer_api.index') }}" class="{{ Request::routeIs('admin.developer_api.*') ? 'active' : '' }}">Developer API</a>
                    <a href="{{ route('admin.audit_logs.index') }}" class="{{ Request::routeIs('admin.audit_logs.*') ? 'active' : '' }}">Audit Logs</a>
                    <a href="{{ route('admin.queue.index') }}" class="{{ Request::routeIs('admin.queue.*') ? 'active' : '' }}">Queue Monitor</a>
                    @endif
                </div>
            </div>
            @elseif($logisticsStaffUser && request()->routeIs('logistics.ops.*'))
            <div class="nav-section">Logistics Ops</div>
            <div class="nav-item {{ Request::routeIs('logistics.ops.dashboard') ? 'active' : '' }}">
                <a href="{{ route('logistics.ops.dashboard') }}"><i class="fa-solid fa-gauge-high"></i> <span class="nav-text">Dashboard</span></a>
            </div>
            <div class="nav-item {{ Request::routeIs('logistics.ops.orders.*') ? 'active' : '' }}">
                <a href="{{ route('logistics.ops.orders.index') }}"><i class="fa-solid fa-boxes-stacked"></i> <span class="nav-text">Orders</span></a>
            </div>
            @if(method_exists($logisticsStaffUser, 'hasPermission') && $logisticsStaffUser->hasPermission('logistics.shipments.monitor'))
            <div class="nav-item {{ Request::routeIs('logistics.ops.shipments.*') ? 'active' : '' }}">
                <a href="{{ route('logistics.ops.shipments.index') }}"><i class="fa-solid fa-truck-fast"></i> <span class="nav-text">Shipments</span></a>
            </div>
            @endif
            @if(method_exists($logisticsStaffUser, 'hasPermission') && $logisticsStaffUser->hasPermission('logistics.agents.view'))
            <div class="nav-item {{ Request::routeIs('logistics.ops.agents.*') ? 'active' : '' }}">
                <a href="{{ route('logistics.ops.agents.index') }}"><i class="fa-solid fa-people-carry-box"></i> <span class="nav-text">Agents</span></a>
            </div>
            @endif
            @if(method_exists($logisticsStaffUser, 'hasPermission') && $logisticsStaffUser->hasPermission('logistics.centers.manage'))
            <div class="nav-item {{ Request::routeIs('logistics.ops.centers.*') ? 'active' : '' }}">
                <a href="{{ route('logistics.ops.centers.index') }}"><i class="fa-solid fa-warehouse"></i> <span class="nav-text">Centers</span></a>
            </div>
            @endif
            @if(method_exists($logisticsStaffUser, 'hasPermission') && $logisticsStaffUser->hasPermission('logistics.inventory.view'))
            <div class="nav-item {{ Request::routeIs('logistics.ops.inventory.*') ? 'active' : '' }}">
                <a href="{{ route('logistics.ops.inventory.index') }}"><i class="fa-solid fa-boxes-packing"></i> <span class="nav-text">Inventory</span></a>
            </div>
            @endif
            @if(method_exists($logisticsStaffUser, 'hasPermission') && $logisticsStaffUser->hasPermission('logistics.analytics.view'))
            <div class="nav-item {{ Request::routeIs('logistics.ops.analytics.*') ? 'active' : '' }}">
                <a href="{{ route('logistics.ops.analytics.index') }}"><i class="fa-solid fa-chart-pie"></i> <span class="nav-text">Analytics</span></a>
            </div>
            @endif
            @elseif($webUser)
            @if($webUser->enrollmentAgent)
            <div class="nav-section">Agency Operations</div>
            <div class="nav-item {{ Request::routeIs('agent.*') ? 'active' : '' }}" style="background: rgba(45,196,175, 0.12); border: 1px solid rgba(45,196,175, 0.25); border-radius: 12px; margin: 4px 12px 10px;">
                <a href="{{ route('agent.dashboard') }}" style="color: #0E7C66; font-weight: 600;">
                    <i class="fa-solid fa-id-card-clip" style="color: #0E7C66;"></i> <span class="nav-text">Agent Dashboard</span>
                </a>
            </div>
            @endif
            <div class="nav-section">Main Menu</div>
            <div class="nav-item {{ Request::routeIs('dashboard') ? 'active' : '' }}">
                <a href="{{ route('dashboard') }}"><i class="fa-solid fa-house"></i> <span class="nav-text">Overview</span></a>
            </div>
            <div class="nav-item {{ Request::routeIs('notifications.*') ? 'active' : '' }}">
                <a href="{{ route('notifications.index') }}"><i class="fa-solid fa-bell"></i> <span class="nav-text">Notifications
                    @if($webUnreadCount > 0)
                        <span class="badge badge-primary rounded-pill ms-auto px-2" style="font-size: 0.65rem;">{{ $webUnreadCount }}</span>
                    @endif
                </span></a>
            </div>
            <div class="nav-item {{ Request::routeIs('services.price_list') ? 'active' : '' }}">
                <a href="{{ route('services.price_list') }}"><i class="fa-solid fa-tags"></i> <span class="nav-text">Price List</span></a>
            </div>
            <div class="nav-item {{ Request::routeIs('developer.portal') ? 'active' : '' }}">
                <a href="{{ route('developer.portal') }}"><i class="fa-solid fa-code"></i> <span class="nav-text">Developer</span></a>
            </div>
            <div class="nav-item {{ Request::routeIs('developer.docs*') ? 'active' : '' }}">
                <a href="{{ route('developer.docs') }}"><i class="fa-solid fa-book-open"></i> <span class="nav-text">API Docs</span></a>
            </div>

            <div class="nav-section">Identity Services</div>
            <div class="nav-item has-submenu">
                <button type="button" class="submenu-toggle" aria-expanded="false"><i class="fa-solid fa-id-card"></i> <span class="nav-text">NIN Services</span> <i class="fa-solid fa-chevron-down ms-auto small submenu-arrow"></i></button>
                <div class="submenu" role="region">
                    @if(\App\Models\SystemSetting::get('nin_service_enabled', 'true') === 'true')
                        <a href="{{ route('services.nin.suite') }}" class="{{ Request::routeIs('services.nin.suite') || Request::routeIs('services.nin') || Request::routeIs('services.validation') || Request::routeIs('services.clearance') || Request::routeIs('services.personalization') ? 'active' : '' }}">NIN Suite</a>
                        <a href="{{ route('services.nin_face') }}" class="{{ Request::routeIs('services.nin_face') ? 'active' : '' }}">NIN Face</a>
                    @endif
                </div>
            </div>

            <div class="nav-item has-submenu">
                <button type="button" class="submenu-toggle" aria-expanded="false"><i class="fa-solid fa-building-columns"></i> <span class="nav-text">BVN Services</span> <i class="fa-solid fa-chevron-down ms-auto small submenu-arrow"></i></button>
                <div class="submenu" role="region">
                    @if(\App\Models\SystemSetting::get('bvn_service_enabled', 'true') === 'true')
                        <a href="{{ route('services.bvn') }}" class="{{ Request::routeIs('services.bvn') ? 'active' : '' }}">BVN Suite</a>
                    @endif
                    <a href="{{ route('services.bvn') }}">Print BVN Slip</a>
                    <a href="{{ route('services.bvn') }}">BVN Modification</a>
                </div>
            </div>

            <div class="nav-item has-submenu">
                <button type="button" class="submenu-toggle" aria-expanded="false"><i class="fa-solid fa-shield-halved"></i> <span class="nav-text">Verification Hub</span> <i class="fa-solid fa-chevron-down ms-auto small submenu-arrow"></i></button>
                <div class="submenu" role="region">
                    <a href="{{ route('services.identity.hub') }}" class="{{ Request::routeIs('services.identity.hub') ? 'active' : '' }}">All Identity Services</a>
                    {{-- All 21 identity services, same links as dashboard cards --}}
                    @php
                        $identityMenu = [
                            'phone' => 'Phone Verify', 'nin-basic' => 'NIN Basic', 'nin-advanced' => 'NIN Advanced',
                            'share-code' => 'Share Code', 'bvn' => 'BVN Verify', 'bvn-advanced' => 'BVN Advanced',
                            'face' => 'Face Match', 'liveness' => 'Liveness', 'bank-account' => 'Bank Account',
                            'business' => 'CAC Verify', 'passport' => 'Passport Verify', 'drivers-licence' => 'DL Verify',
                            'voters-card' => 'Voters Card', 'aml' => 'AML Screen', 'fraud-signals' => 'Fraud Signals',
                            'transfer-check' => 'Transfer Check', 'document' => 'Document Verify', 'otp' => 'OTP Check',
                        ];
                    @endphp
                    @foreach($identityMenu as $slug => $menuTitle)
                        <a href="{{ route('services.identity.show', $slug) }}" class="{{ Request::is('services/identity/' . $slug) ? 'active' : '' }}">{{ $menuTitle }}</a>
                    @endforeach
                    @if(\Illuminate\Support\Facades\Route::has('services.biometric_verify'))
                        <a href="{{ route('services.biometric_verify') }}" class="{{ Request::routeIs('services.biometric_verify') ? 'active' : '' }}">Bio Verify</a>
                    @endif
                    <a href="{{ route('services.tin_verify') }}" class="{{ Request::routeIs('services.tin_verify') ? 'active' : '' }}">TIN Verify</a>
                    <a href="{{ route('services.address_verify') }}" class="{{ Request::routeIs('services.address_verify') ? 'active' : '' }}">Address Verify</a>
                    <a href="{{ route('services.plate_number') }}" class="{{ Request::routeIs('services.plate_number') ? 'active' : '' }}">Plate Verify</a>
                </div>
            </div>

            <div class="nav-section">{{ \App\Models\SystemSetting::get('site_name', 'Fuwa.NG') }} Ecosystem</div>
            @if(\App\Models\SystemSetting::get('airtime_data_enabled', 'true') === 'true')
            <div class="nav-item {{ (Request::routeIs('services.vtu.*') || Request::routeIs('services.airtime*') || Request::routeIs('services.data*')) ? 'active' : '' }}">
                <a href="{{ route('services.vtu.hub') }}"><i class="fa-solid fa-mobile-screen-button"></i> <span class="nav-text">VTU Hub</span></a>
            </div>
            @endif

            @if(\App\Models\SystemSetting::get('legal_service_enabled', 'true') === 'true')
            <div class="nav-item has-submenu">
                <button type="button" class="submenu-toggle" aria-expanded="false"><i class="fa-solid fa-gavel text-indigo"></i> <span class="nav-text">Legal Services</span> <i class="fa-solid fa-chevron-down ms-auto small submenu-arrow"></i></button>
                <div class="submenu" role="region">
                    <a href="{{ route('services.legal') }}" class="{{ Request::routeIs('services.legal') ? 'active' : '' }}">Legal Platform</a>
                    <a href="{{ route('services.legal-hub') }}" class="{{ Request::routeIs('services.legal-hub') ? 'active' : '' }}">AI Legal Hub</a>
                    <a href="{{ route('services.notary') }}" class="{{ Request::routeIs('services.notary') ? 'active' : '' }}">Notary Services</a>
                    <a href="{{ route('services.stamp_duty') }}" class="{{ Request::routeIs('services.stamp_duty') ? 'active' : '' }}">Stamp Duty</a>
                </div>
            </div>
            @endif

            <div class="nav-item has-submenu">
                <button type="button" class="submenu-toggle" aria-expanded="false"><i class="fa-solid fa-store text-info"></i> <span class="nav-text">Commerce & Payments</span> <i class="fa-solid fa-chevron-down ms-auto small submenu-arrow"></i></button>
                <div class="submenu" role="region">
                    <a href="{{ route('services.agency') }}" class="{{ Request::routeIs('services.agency') ? 'active' : '' }}">Agency Banking</a>
                    <a href="{{ route('services.virtual_card') }}" class="{{ Request::routeIs('services.virtual_card') ? 'active' : '' }}">Virtual Cards</a>
                    <a href="{{ route('services.fx') }}" class="{{ Request::routeIs('services.fx') ? 'active' : '' }}">FX Exchange</a>
                    <a href="{{ route('services.invoicing') }}" class="{{ Request::routeIs('services.invoicing') ? 'active' : '' }}">Invoicing</a>
                    <a href="{{ route('services.ticketing') }}" class="{{ Request::routeIs('services.ticketing') ? 'active' : '' }}">Ticketing</a>
                    @if(\App\Models\SystemSetting::get('auction_service_enabled', 'true') === 'true')
                        <a href="{{ route('public.auctions.index') }}" target="_blank" rel="noopener" class="{{ Request::routeIs('public.auctions.index') ? 'active' : '' }}">Auctions <i class="fa-solid fa-up-right-from-square ms-1 small opacity-50"></i></a>
                    @endif
                </div>
            </div>

            <div class="nav-item has-submenu">
                <button type="button" class="submenu-toggle" aria-expanded="false"><i class="fa-solid fa-truck text-danger"></i> <span class="nav-text">Logistics & Utilities</span> <i class="fa-solid fa-chevron-down ms-auto small submenu-arrow"></i></button>
                <div class="submenu" role="region">
                    @if(\App\Models\SystemSetting::get('post_office_service_enabled', 'true') === 'true')
                        <a href="{{ route('logistics.home') }}" target="_blank" rel="noopener"
                           class="{{ request()->routeIs('logistics.home') ? 'active' : '' }}">Logistics Hub</a>
                    @endif
                    @if(\App\Models\SystemSetting::get('education_service_enabled', 'true') === 'true')
                        <a href="{{ route('services.education.waec') }}" class="{{ Request::routeIs('services.education.waec') ? 'active' : '' }}">WAEC Result</a>
                        <a href="{{ route('services.education.waec_registration') }}" class="{{ Request::routeIs('services.education.waec_registration') ? 'active' : '' }}">WAEC Reg. PIN</a>
                    @endif
                    @if(\App\Models\SystemSetting::get('insurance_service_enabled', 'true') === 'true')
                        <a href="{{ route('services.insurance.motor') }}" class="{{ Request::routeIs('services.insurance.motor') ? 'active' : '' }}">Motor Insurance</a>
                    @endif
                </div>
            </div>

            @if(($webUser?->role ?? null) === 'admin')
            <div class="nav-section">Admin Management</div>
            
            @if(Auth::guard('admin')->user()?->is_super_admin)
            <div class="nav-item {{ Request::routeIs('admin.self_funding.*') ? 'active' : '' }}">
                <a href="{{ route('admin.self_funding.index') }}"><i class="fa-solid fa-vault text-primary"></i> <span class="nav-text">Self-Funding</span></a>
            </div>
            @endif

            @if(Auth::guard('admin')->user()?->hasPermission('manage_admins'))
            <div class="nav-item {{ Request::routeIs('admin.admins.*') ? 'active' : '' }}">
                <a href="{{ route('admin.admins.index') }}"><i class="fa-solid fa-users-gear text-danger"></i> <span class="nav-text">System Admins</span></a>
            </div>
            @endif
            @if(Auth::guard('admin')->user()?->hasPermission('manage_roles'))
            <div class="nav-item {{ Request::routeIs('admin.roles.*') ? 'active' : '' }}">
                <a href="{{ route('admin.roles.index') }}"><i class="fa-solid fa-user-shield text-warning"></i> <span class="nav-text">Roles & Permissions</span></a>
            </div>
            @endif

            @if(Auth::guard('admin')->user()?->is_super_admin)
            <div class="nav-item {{ Request::routeIs('admin.logistics-staff.*') ? 'active' : '' }}">
                <a href="{{ route('admin.logistics-staff.index') }}"><i class="fa-solid fa-truck-fast text-danger"></i> <span class="nav-text">Logistics Staff</span></a>
            </div>
            @endif

            <div class="nav-item {{ Request::routeIs('admin.users.*') ? 'active' : '' }}">
                <a href="{{ route('admin.users.index') }}"><i class="fa-solid fa-users"></i> <span class="nav-text">Users Directory</span></a>
            </div>
            <div class="nav-item {{ Request::routeIs('admin.custom_apis.*') ? 'active' : '' }}">
                <a href="{{ route('admin.custom_apis.index') }}"><i class="fa-solid fa-code-merge text-primary"></i> <span class="nav-text">Control Tower</span></a>
            </div>
            <div class="nav-item {{ Request::routeIs('admin.tickets.*') ? 'active' : '' }}">
                <a href="{{ route('admin.tickets') }}"><i class="fa-solid fa-headset text-success"></i> <span class="nav-text">Support Center</span></a>
            </div>
            <div class="nav-item">
                <a href="{{ route('admin.settings.index') }}"><i class="fa-solid fa-gear"></i> <span class="nav-text">System Settings</span></a>
            </div>
            @endif

            <div class="nav-section">Account & Records</div>
            <div class="nav-item {{ Request::routeIs('profile') ? 'active' : '' }}">
                <a href="{{ route('profile') }}"><i class="fa-solid fa-user-gear"></i> <span class="nav-text">Profile</span></a>
            </div>
            <div class="nav-item {{ Request::routeIs('history') ? 'active' : '' }}">
                <a href="{{ route('history') }}"><i class="fa-solid fa-clock-rotate-left"></i> <span class="nav-text">History</span></a>
            </div>
            @elseif($adminUser)
            <div class="nav-section">Admin</div>
            <div class="nav-item {{ Request::routeIs('admin.dashboard') ? 'active' : '' }}">
                <a href="{{ route('admin.dashboard') }}"><i class="fa-solid fa-gauge-high"></i> <span class="nav-text">Admin Dashboard</span></a>
            </div>
            <div class="nav-section">Account</div>
            <div class="nav-item {{ Request::routeIs('admin.profile.*') ? 'active' : '' }}">
                <a href="{{ route('admin.profile.edit') }}"><i class="fa-solid fa-user-gear"></i> <span class="nav-text">Admin Profile</span></a>
            </div>
            @endif
        
            <div class="nav-item mt-auto pt-3" style="border-top: 1px solid rgba(255,255,255,0.05);">
                <button type="button" id="minimizeSidebarBtn" aria-label="Minimize Sidebar">
                    <i class="fa-solid fa-angle-left collapse-icon" style="transition: transform 0.3s;"></i>
                    <span class="nav-text">Collapse Menu</span>
                </button>
            </div>
        </nav>

        <div class="sidebar-footer">
            <a
                href="{{ $showFullAdminSidebar ? route('admin.profile.edit') : route('profile') }}"
                class="sidebar-user-link me-3"
                aria-label="{{ $showFullAdminSidebar ? 'Edit admin profile' : 'Edit profile' }}"
            >
                <div class="sidebar-user">
                    <div class="sidebar-user-avatar">
                        @php
                            $adminAvatarPath = $adminUser?->avatar;
                            $sidebarAvatar = $showFullAdminSidebar
                                ? ($adminAvatarPath ? \Illuminate\Support\Facades\Storage::url($adminAvatarPath) : null)
                                : ($webUser?->avatar_url ?? null);
                            $sidebarName = $showFullAdminSidebar
                                ? ($adminUser?->fullname ?? $adminUser?->username ?? 'Admin')
                                : ($webUser?->fullname ?? $webUser?->username ?? 'User');
                            $sidebarRole = $showFullAdminSidebar ? 'Admin' : ucfirst($webUser?->role ?? 'User');
                        @endphp
                        @if($sidebarAvatar)
                            <img src="{{ $sidebarAvatar }}" alt="{{ $sidebarName }}" class="sidebar-user-avatar-img">
                        @else
                            <span class="sidebar-user-avatar-fallback">{{ strtoupper(substr($sidebarName, 0, 1)) }}</span>
                        @endif
                    </div>
                    <div class="sidebar-user-info">
                        <div class="su-name">{{ $sidebarName }}</div>
                        <div class="su-role text-muted small">{{ $sidebarRole }}</div>
                    </div>
                </div>
            </a>
            <form action="{{ $showFullAdminSidebar ? route('admin.logout') : route('logout') }}" method="POST" id="logout-form" class="m-0">
                @csrf
                <button type="submit" class="logout-btn" title="Sign Out / Logout" aria-label="Sign Out">
                    <i class="fa-solid fa-arrow-right-from-bracket"></i>
                </button>
            </form>
        </div>
    </aside>
    <div class="sidebar-backdrop d-lg-none" id="sidebarBackdrop" aria-hidden="true"></div>
    <style>
        .sidebar-backdrop { display: none; position: fixed; inset: 0; background: rgba(13, 27, 52, 0.55); z-index: 1055; backdrop-filter: blur(2px); }
        .sidebar-backdrop.show { display: block; }
    </style>
    @endif
    @if(!$showDashboardChrome && !$hideNav)
        <!-- Public Top Navigation -->
        <nav class="navbar navbar-expand-lg navbar-dark fixed-top public-nav py-3" style="background: rgba(13,27,52, 0.95); backdrop-filter: blur(15px); border-bottom: 1px solid rgba(255,255,255,0.05); z-index: 1050;">
            <div class="container">
                <a class="navbar-brand fw-bold d-flex align-items-center" href="{{ url('/') }}">
                    <img src="{{ asset('images/logo-horizontal.png') }}" alt="Fuwa.NG" loading="lazy" decoding="async" style="height: 28px; width: auto;">
                </a>
                <button class="navbar-toggler border-0" id="publicNavbarToggle" type="button" data-bs-target="#navbarNav" aria-controls="navbarNav" aria-expanded="false" aria-label="Toggle navigation">
                    <i class="fa-solid fa-bars-staggered"></i>
                </button>
                <div class="collapse navbar-collapse" id="navbarNav">
                    <ul class="navbar-nav mx-auto d-flex flex-column flex-lg-row align-items-lg-center">
                        <li class="nav-item dropdown mx-2">
                            <a class="nav-link dropdown-toggle text-white small fw-bold" href="{{ url('/') }}#services" id="servicesDropdown" role="button" data-bs-toggle="dropdown" data-bs-toggle="dropdown" aria-haspopup="true" aria-expanded="false">
                                Services
                            </a>
                            <div class="dropdown-menu shadow-lg border-0" aria-labelledby="servicesDropdown">
                                <a class="dropdown-item" href="{{ url('/') }}#services">
                                    <i class="fa-solid fa-border-all me-2 text-primary"></i> All Services
                                </a>
                                <div class="dropdown-divider" style="border-top-color: rgba(255,255,255,0.08);"></div>
                                <a class="dropdown-item {{ Request::routeIs('public.auctions.*') ? 'active' : '' }}" href="{{ route('public.auctions.index') }}">
                                    <i class="fa-solid fa-gavel me-2 text-warning"></i> Auctions
                                </a>
                                <a class="dropdown-item" href="{{ url('/') }}#legal-hub">
                                    <i class="fa-solid fa-scale-balanced me-2 text-info"></i> AI Legal Hub
                                </a>
                                <a class="dropdown-item" href="{{ url('/explore/notary-services') }}">
                                    <i class="fa-solid fa-file-signature me-2 text-success"></i> Notary
                                </a>
                            </div>
                        </li>
                        <li class="nav-item mx-2"><a class="nav-link text-white small fw-bold {{ Request::is('vtu*') ? 'text-primary' : '' }}" href="{{ url('/vtu') }}">VTU Hub</a></li>
                        <li class="nav-item mx-2"><a class="nav-link text-white small fw-bold {{ Request::routeIs('agent.*') ? 'text-primary' : '' }}" href="{{ route('agent.landing') }}">Enrollment Agent</a></li>
                        <li class="nav-item mx-2"><a class="nav-link text-white small fw-bold {{ Request::routeIs('webinars.*') ? 'text-primary' : '' }}" href="{{ route('webinars.index') }}">Webinars</a></li>
                        <li class="nav-item mx-2"><a class="nav-link text-white small fw-bold {{ Request::routeIs('logistics.*') ? 'text-primary' : '' }}" href="{{ route('logistics.home') }}">Logistics</a></li>
                        <li class="nav-item mx-2"><a class="nav-link text-white small fw-bold {{ Request::routeIs('blog.*') ? 'text-primary' : '' }}" href="{{ route('blog.index') }}">Blog</a></li>
                        <li class="nav-item mx-2"><a class="nav-link text-white small fw-bold {{ Request::routeIs('developer.docs*') ? 'text-primary' : '' }}" href="{{ route('developer.docs') }}">Developers</a></li>
                    </ul>
                    <div class="nav-actions d-flex align-items-center gap-2">
                        @if($adminUser)
                            <a href="{{ route('admin.dashboard') }}" class="btn btn-primary px-3 py-2 small fw-bold d-inline-flex align-items-center" style="border-radius: 10px;">
                                <i class="fa-solid fa-gauge-high me-2"></i> Admin Dashboard
                            </a>
                            <form method="POST" action="{{ route('admin.logout') }}" class="d-inline m-0">
                                @csrf
                                <button type="submit" class="btn btn-outline-secondary px-3 py-2 small fw-bold text-white" style="border-radius: 10px; border-color: rgba(255,255,255,0.2);" title="Sign Out">
                                    <i class="fa-solid fa-arrow-right-from-bracket"></i>
                                </button>
                            </form>
                        @elseif($webUser)
                            <a href="{{ route('dashboard') }}" class="btn btn-primary px-3 py-2 small fw-bold d-inline-flex align-items-center" style="border-radius: 10px;">
                                <i class="fa-solid fa-house me-2"></i> Dashboard
                            </a>
                            <form method="POST" action="{{ route('logout') }}" class="d-inline m-0">
                                @csrf
                                <button type="submit" class="btn btn-outline-secondary px-3 py-2 small fw-bold text-white" style="border-radius: 10px; border-color: rgba(255,255,255,0.2);" title="Sign Out">
                                    <i class="fa-solid fa-arrow-right-from-bracket"></i>
                                </button>
                            </form>
                        @elseif($logisticsStaffUser)
                            <a href="{{ route('logistics.ops.dashboard') }}" class="btn btn-primary px-3 py-2 small fw-bold" style="border-radius: 10px;">Ops Dashboard</a>
                        @elseif($auctionAdminUser)
                            <a href="{{ route('auction.admin.dashboard') }}" class="btn btn-primary px-3 py-2 small fw-bold" style="border-radius: 10px;">Auction Admin</a>
                        @else
                            <a href="{{ route('login') }}" class="btn btn-link text-white text-decoration-none fw-bold small">Login</a>
                            <a href="{{ route('register') }}" class="btn btn-primary px-4 py-2 small fw-bold" style="border-radius: 10px;">Get Started</a>
                        @endif
                    </div>
                </div>
            </div>
        </nav>
        <div style="height: 80px;"></div> <!-- Spacer for fixed nav -->
    @endif

    <!-- Main Content Area -->
    <main class="{{ $showDashboardChrome ? 'main-content' : 'main m-0' }}">
        @if($showDashboardChrome)
        <header class="top-header">
            <!-- Mobile Toggle -->
            <button class="mobile-toggle d-lg-none me-3" id="sidebarToggle" type="button" aria-label="Toggle Navigation Sidebar" aria-expanded="false" aria-controls="sidebar" onclick="return window.__toggleNexusSidebar(event);">
                <i class="fa-solid fa-bars" aria-hidden="true"></i>
            </button>

            <a href="{{ route('dashboard') }}" class="topbar-logo d-lg-none" aria-label="Fuwa.NG dashboard">
                <img src="{{ asset('images/logo-horizontal.png') }}" alt="Fuwa.NG" loading="lazy" decoding="async">
            </a>

            <div class="topbar-search d-none d-lg-block flex-grow-1 mx-4">
                <div class="search-hub-wrapper">
                    <i class="fa-solid fa-magnifying-glass"></i>
                    <input type="text" id="globalSearchHub" placeholder="Search services (e.g. NIN, VTU, Legal)..." autocomplete="off">
                    <div id="searchHubResults" class="search-results-dropdown" style="display: none;"></div>
                </div>
            </div>
            <div class="topbar-greeting d-none d-sm-block">
                Welcome back, <span>{{ explode(' ', $displayUser->fullname ?? $displayUser->username ?? 'User')[0] }}</span>
            </div>
            <div class="header-actions">
                @if($webUser && $webUser->enrollmentAgent)
                    @if(Request::routeIs('agent.*'))
                        <a href="{{ route('agent.switch_mode', ['mode' => 'user']) }}" class="btn btn-sm btn-outline-light rounded-pill px-2 px-sm-3 py-1 fw-bold m-0 d-inline-flex align-items-center" style="font-size: 0.8rem;" title="Switch to Ordinary User View">
                            <i class="fa-solid fa-user me-sm-1"></i> <span class="d-none d-sm-inline">User View</span>
                        </a>
                    @else
                        <a href="{{ route('agent.switch_mode', ['mode' => 'agency']) }}" class="btn btn-sm btn-primary rounded-pill px-2 px-sm-3 py-1 fw-bold m-0 d-inline-flex align-items-center" style="font-size: 0.8rem; background: linear-gradient(135deg, #0E7C66, #0E7C66); border: none;" title="Switch to Agent Dashboard">
                            <i class="fa-solid fa-id-card-clip me-sm-1"></i> <span class="d-none d-sm-inline">Agency Mode</span>
                        </a>
                    @endif
                @endif
                <button class="action-btn text-decoration-none" id="themeToggle" title="Toggle Light / Dark Mode" aria-label="Toggle theme">
                    <i class="fa-solid fa-sun" id="themeToggleIcon"></i>
                </button>
                @if($webUser)
                <div class="wallet-balance">
                    <span class="text-muted small">Balance:</span>
                    <h5 class="m-0">₦{{ number_format($webUser->balance?->user_balance ?? 0, 2) }}</h5>
                </div>
                @endif
                @if($webUser && ! $showFullAdminSidebar)
                <a class="action-btn text-decoration-none" href="{{ route('notifications.index') }}" aria-label="Notifications">
                    <i class="fa-regular fa-bell"></i>
                    @if($webUnreadCount > 0)
                        <span class="notification-dot"></span>
                    @endif
                </a>
                @endif
            </div>
        </header>
        @endif

        @php $publicWrapperClass = trim($__env->yieldContent('public_wrapper_class')); @endphp
        @if($showDashboardChrome)
            <div class="dashboard-content fade-in">
                @if(session('info'))
                    <div class="alert alert-info" style="background: rgba(45,196,175, 0.12); border: 1px solid rgba(45,196,175, 0.25); color: #E6F8F5;">
                        {!! session('info') !!}
                    </div>
                @endif
                @if(session('error'))
                    <div class="alert alert-danger" style="background: rgba(239, 68, 68, 0.12); border: 1px solid rgba(239, 68, 68, 0.25); color: #F2FBFA;">
                        {!! session('error') !!}
                    </div>
                @endif
                @if(session('success'))
                    <div class="alert alert-success" style="background: rgba(45,196,175, 0.12); border: 1px solid rgba(45,196,175, 0.25); color: #E6F8F5;">
                        {!! session('success') !!}
                    </div>
                @endif
                @yield('content')
            </div>
        @else
            @if($publicWrapperClass === 'none')
                @if(session('error'))
                    <div class="alert alert-danger" style="background: rgba(239, 68, 68, 0.12); border: 1px solid rgba(239, 68, 68, 0.25); color: #F2FBFA;">
                        {!! session('error') !!}
                    </div>
                @endif
                @if(session('success'))
                    <div class="alert alert-success" style="background: rgba(45,196,175, 0.12); border: 1px solid rgba(45,196,175, 0.25); color: #E6F8F5;">
                        {!! session('success') !!}
                    </div>
                @endif
                @yield('content')
            @else
                <div class="{{ $publicWrapperClass ?: 'container py-5' }} fade-in">
                    @if(session('error'))
                        <div class="alert alert-danger" style="background: rgba(239, 68, 68, 0.12); border: 1px solid rgba(239, 68, 68, 0.25); color: #F2FBFA;">
                            {!! session('error') !!}
                        </div>
                    @endif
                    @if(session('success'))
                        <div class="alert alert-success" style="background: rgba(45,196,175, 0.12); border: 1px solid rgba(45,196,175, 0.25); color: #E6F8F5;">
                            {!! session('success') !!}
                        </div>
                    @endif
                    @yield('content')
                </div>
            @endif
        @endif

        <footer class="py-4 {{ $showDashboardChrome ? 'px-4' : '' }}" style="margin-top: auto; border-top: 1px solid rgba(255,255,255,0.06); background: rgba(255,255,255,0.02);">
            <div class="{{ $showDashboardChrome ? '' : 'container' }}">
                <div class="footer-identity-desktop" style="margin-bottom:16px;color:rgba(255,255,255,.65)">@include('partials.identity-service-links')</div>
                <div class="d-flex flex-column flex-md-row align-items-start align-items-md-center justify-content-between" style="gap: 12px;">
                    <div class="text-white-50 small">
                        © {{ date('Y') }} {{ \App\Models\SystemSetting::get('site_name', 'Fuwa.NG') }}. All rights reserved.
                    </div>
                    <div class="d-flex align-items-center" style="gap: 14px;">
                        <a class="text-white-50 small" href="{{ url('/') }}">Home</a>
                        <a class="text-white-50 small" href="{{ route('services.price_list') }}">Pricing</a>
                        <a class="text-white-50 small" href="{{ route('blog.index') }}">Blog</a>
                        <a class="text-white-50 small" href="{{ route('developer.docs') }}">API Docs</a>
                        @if($webUser)
                            <a class="text-white-50 small" href="{{ route('tickets.index') }}">Support</a>
                        @elseif($showFullAdminSidebar)
                            <a class="text-white-50 small" href="{{ route('admin.tickets') }}">Support</a>
                        @else
                            <a class="text-white-50 small" href="{{ route('login') }}">Support</a>
                        @endif
                    </div>
                </div>
            </div>
        </footer>
        
        <!-- Dynamic WhatsApp Widget handled by whatsappWidget.js -->
        <meta name="auth-check" content="{{ Auth::check() ? 'true' : 'false' }}">


    </main>

    <!-- Toast Container -->
    <div class="nexus-toast-container" id="nexusToastContainer"></div>

    <!-- Scripts -->
    <script src="https://cdn.jsdelivr.net/npm/jquery@3.7.1/dist/jquery.min.js"></script>
    <script>window.jQuery || document.write('<script src="https://code.jquery.com/jquery-3.7.1.min.js"><\/script>')</script>
    <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
    <script src="{{ $assetPrefix . '/assets/nexus/js/csrf-fetch.js?v=' . @filemtime(public_path('assets/nexus/js/csrf-fetch.js')) }}"></script>
    <script src="{{ $assetPrefix . '/assets/nexus/js/nexus.js?v=' . @filemtime(public_path('assets/nexus/js/nexus.js')) }}"></script>
    <script>
        // Robust Theme Toggle Logic (Light / Dark Mode)
        (function() {
            const toggleBtn = document.getElementById('themeToggle') || document.getElementById('highContrastToggle');
            const toggleIcon = document.getElementById('themeToggleIcon') || (toggleBtn ? toggleBtn.querySelector('i') : null);

            function updateThemeUI(theme) {
                const isLight = theme === 'light';
                document.documentElement.setAttribute('data-theme', theme);
                document.documentElement.classList.toggle('theme-light', isLight);
                document.documentElement.classList.toggle('theme-dark', !isLight);
                document.body.classList.toggle('theme-light', isLight);
                document.body.classList.toggle('theme-dark', !isLight);

                if (toggleIcon) {
                    if (isLight) {
                        toggleIcon.className = 'fa-solid fa-moon';
                    } else {
                        toggleIcon.className = 'fa-solid fa-sun';
                    }
                }
                if (toggleBtn) {
                    toggleBtn.setAttribute('title', isLight ? 'Switch to Dark Mode' : 'Switch to Light Mode');
                    toggleBtn.setAttribute('aria-label', isLight ? 'Switch to Dark Mode' : 'Switch to Light Mode');
                }
            }

            function getActiveTheme() {
                var stored = localStorage.getItem('theme');
                if (!stored && localStorage.getItem('high-contrast') === 'true') {
                    stored = 'light';
                }
                return (stored === 'light' || stored === 'dark') ? stored : (document.documentElement.getAttribute('data-theme') || 'dark');
            }

            function setTheme(theme, showFeedback) {
                updateThemeUI(theme);
                try {
                    localStorage.setItem('theme', theme);
                    localStorage.setItem('high-contrast', theme === 'light' ? 'true' : 'false');
                } catch (e) {}

                if (showFeedback && window.nexusToast) {
                    window.nexusToast((theme === 'light' ? 'Light' : 'Dark') + ' mode enabled', 'success', 2500);
                }
                window.dispatchEvent(new CustomEvent('fuwa:theme-changed', { detail: { theme: theme } }));
            }

            // Sync UI state on load
            const activeTheme = getActiveTheme();
            updateThemeUI(activeTheme);

            if (toggleBtn) {
                toggleBtn.addEventListener('click', function(e) {
                    e.preventDefault();
                    const current = document.documentElement.getAttribute('data-theme') === 'light' ? 'light' : 'dark';
                    const next = current === 'light' ? 'dark' : 'light';
                    setTheme(next, true);
                });
            }
        })();

        // Global Toast System
        window.nexusToast = function(msg, type = 'success', duration = 4000) {
            const container = document.getElementById('nexusToastContainer');
            if (!container) return;
            
            const toast = document.createElement('div');
            toast.className = `nexus-toast ${type}`;
            const icon = type === 'success' ? 'fa-check-circle' : 'fa-triangle-exclamation';
            toast.innerHTML = `
                <div class="nexus-toast-icon"><i class="fa-solid ${icon}"></i></div>
                <div class="nexus-toast-msg">${msg}</div>
            `;
            
            container.appendChild(toast);
            setTimeout(() => toast.classList.add('show'), 10);
            
            setTimeout(() => {
                toast.classList.remove('show');
                setTimeout(() => toast.remove(), 400);
            }, duration);
        }
    </script>
    @if($showDashboardChrome)
        <script src="{{ $assetPrefix . '/assets/nexus/js/payment-modal.js?v=' . @filemtime(public_path('assets/nexus/js/payment-modal.js')) }}"></script>
    @endif
    <script nonce="{{ $cspNonce ?? '' }}">
        window.__toggleNexusSidebar = function (event) {
            if (event) {
                if (typeof event.preventDefault === 'function') event.preventDefault();
                if (typeof event.stopPropagation === 'function') event.stopPropagation();
                if (typeof event.stopImmediatePropagation === 'function') event.stopImmediatePropagation();
            }
            var now = Date.now();
            if (window.__lastSidebarToggleTs && (now - window.__lastSidebarToggleTs) < 300) {
                return false;
            }
            window.__lastSidebarToggleTs = now;

            var sidebar = document.getElementById('sidebar');
            var mobileToggle = document.getElementById('sidebarToggle');
            if (!sidebar || !mobileToggle) {
                return false;
            }
            if (window.matchMedia('(max-width: 991.98px)').matches) {
                sidebar.classList.remove('minimized');
            }
            var isOpen = sidebar.classList.toggle('open');
            mobileToggle.setAttribute('aria-expanded', isOpen ? 'true' : 'false');
            var backdrop = document.getElementById('sidebarBackdrop');
            if (backdrop) backdrop.classList.toggle('show', isOpen);
            return false;
        };

        document.addEventListener('DOMContentLoaded', () => {
            const sidebarHandledByExternalJs = !!window.__NEXUS_SIDEBAR_HANDLED;

            // Public mobile navbar toggle (prevents Bootstrap double-collapse conflict)
            const publicToggle = document.getElementById('publicNavbarToggle') || document.querySelector('.public-nav .navbar-toggler');
            const publicNav = document.getElementById('navbarNav');
            if (publicToggle && publicNav) {
                let lastPublicToggleTs = 0;
                publicToggle.addEventListener('click', (e) => {
                    e.preventDefault();
                    e.stopPropagation();
                    e.stopImmediatePropagation();
                    const now = Date.now();
                    if (now - lastPublicToggleTs < 300) return;
                    lastPublicToggleTs = now;

                    publicNav.classList.remove('collapsing');
                    publicNav.style.height = '';
                    const isOpen = publicNav.classList.toggle('show');
                    publicToggle.setAttribute('aria-expanded', isOpen ? 'true' : 'false');
                });

                document.addEventListener('click', (e) => {
                    if (window.innerWidth < 992 && publicNav.classList.contains('show') && !publicNav.contains(e.target) && e.target !== publicToggle && !publicToggle.contains(e.target)) {
                        publicNav.classList.remove('show');
                        publicToggle.setAttribute('aria-expanded', 'false');
                    }
                });
            }

            // Sidebar Navigation Logic
            const sidebar = document.getElementById('sidebar');
            const minBtn = document.getElementById('minimizeSidebarBtn');
            
            if (sidebar && minBtn && !sidebarHandledByExternalJs) {
                // Restore minimize state
                if (localStorage.getItem('sidebar-minimized') === 'true') {
                    sidebar.classList.add('minimized');
                    minBtn.querySelector('.collapse-icon').style.transform = 'rotate(180deg)';
                }
                
                minBtn.addEventListener('click', () => {
                    const isMin = sidebar.classList.toggle('minimized');
                    localStorage.setItem('sidebar-minimized', isMin);
                    minBtn.querySelector('.collapse-icon').style.transform = isMin ? 'rotate(180deg)' : 'rotate(0)';
                    
                    // close all submenus if minimized
                    if (isMin) {
                        document.querySelectorAll('.nav-item.has-submenu').forEach(el => {
                            el.classList.remove('open');
                            const btn = el.querySelector('.submenu-toggle');
                            if(btn) btn.setAttribute('aria-expanded', 'false');
                        });
                    }
                });
            }
            
            // Submenu Toggles
            document.querySelectorAll('.submenu-toggle').forEach((toggle, index) => {
                const parent = toggle.closest('.nav-item');
                // Give unique IDs to submenus for aria-controls
                const submenu = parent.querySelector('.submenu');
                if (submenu) {
                    const subId = 'submenu-' + index;
                    submenu.id = subId;
                    toggle.setAttribute('aria-controls', subId);
                }
                
                // Check if active item is inside to keep it open initially
                if (parent.querySelector('.submenu a.active')) {
                    parent.classList.add('open');
                    toggle.setAttribute('aria-expanded', 'true');
                }
                
                // Restore expanded state from localStorage
                const stateKey = 'submenu-open-' + index;
                if (localStorage.getItem(stateKey) === 'true' && (!sidebar || !sidebar.classList.contains('minimized'))) {
                    parent.classList.add('open');
                    toggle.setAttribute('aria-expanded', 'true');
                }
                
                toggle.addEventListener('click', (e) => {
                    // If sidebar is minimized, don't toggle click unless we want it to expand?
                    if (sidebar && sidebar.classList.contains('minimized') && window.innerWidth >= 992) {
                        e.preventDefault();
                        return;
                    }
                    
                    const isOpen = parent.classList.toggle('open');
                    toggle.setAttribute('aria-expanded', isOpen);
                    localStorage.setItem(stateKey, isOpen);
                });
            });

            // Mobile Sidebar Toggle
            const mobileToggle = document.getElementById('sidebarToggle');
            if (mobileToggle && sidebar && !sidebarHandledByExternalJs) {
                mobileToggle.addEventListener('click', (e) => {
                    window.__toggleNexusSidebar(e);
                });
                
                // Close sidebar when clicking outside on mobile
                document.addEventListener('click', (e) => {
                    if (window.innerWidth < 992 && sidebar.classList.contains('open') && !sidebar.contains(e.target) && e.target !== mobileToggle && !mobileToggle.contains(e.target)) {
                        sidebar.classList.remove('open');
                        mobileToggle.setAttribute('aria-expanded', 'false');
                    }
                });
            }

            const input = document.getElementById('globalSearchHub');
            const dropdown = document.getElementById('searchHubResults');
            if (!input || !dropdown) return;

            const services = [
                { title: 'NIN Suite', cat: 'Identity', url: '{{ route("services.nin.suite") }}', icon: 'fa-id-card-clip' },
                { title: 'BVN Suite', cat: 'Identity', url: '{{ route("services.bvn") }}', icon: 'fa-building-columns' },
                { title: 'Enrollment Agent', cat: 'Agency', url: '{{ route("agent.landing") }}', icon: 'fa-user-shield' },
                { title: 'VTU Hub', cat: 'Ecosystem', url: '{{ route("services.vtu.hub") }}', icon: 'fa-mobile-screen-button' },
                { title: 'Legal Hub', cat: 'Ecosystem', url: '{{ route("services.legal-hub") }}', icon: 'fa-gavel' },
                { title: 'Notary', cat: 'Ecosystem', url: '{{ route("services.notary") }}', icon: 'fa-file-signature' },
                { title: 'Wallet Funding', cat: 'Wallet', url: '{{ route("wallet.fund") }}', icon: 'fa-wallet' },
                { title: 'Transactions', cat: 'Wallet', url: '{{ route("history") }}', icon: 'fa-receipt' },
                { title: 'Profile Settings', cat: 'Account', url: '{{ route("profile") }}', icon: 'fa-user-gear' }
            ];

            const hideDropdown = () => {
                dropdown.style.display = 'none';
            };

            const showDropdown = () => {
                dropdown.style.display = 'block';
            };

            var searchLogTimer = null;
            var lastLoggedQuery = '';
            var logSearchQuery = function (q, count) {
                if (!q || q.length < 2 || q === lastLoggedQuery) return;
                lastLoggedQuery = q;
                try {
                    fetch('/analytics/search-keyword', {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
                        body: JSON.stringify({ keyword: q, source: 'search_hub', results_count: count })
                    }).catch(function () {});
                } catch (e) {}
            };

            input.addEventListener('keydown', (e) => {
                if (e.key === 'Enter') {
                    const query = (input.value || '').trim();
                    if (query.length >= 2) {
                        clearTimeout(searchLogTimer);
                        logSearchQuery(query, dropdown.querySelectorAll('.search-result-item').length);
                    }
                }
            });

            input.addEventListener('input', () => {
                const query = (input.value || '').toLowerCase().trim();

                if (!query) {
                    hideDropdown();
                    return;
                }

                const filtered = services.filter((s) =>
                    s.title.toLowerCase().includes(query) ||
                    s.cat.toLowerCase().includes(query)
                );

                clearTimeout(searchLogTimer);
                if (query.length >= 2) {
                    searchLogTimer = setTimeout(() => {
                        logSearchQuery(query, filtered.length);
                    }, 800);
                }

                if (filtered.length > 0) {
                    dropdown.innerHTML = filtered.map((s) => {
                        return `
                            <a href="${s.url}" class="search-result-item">
                                <i class="fa-solid ${s.icon} text-primary"></i>
                                <div class="search-result-info">
                                    <span class="search-result-title">${s.title}</span>
                                    <span class="search-result-category">${s.cat}</span>
                                </div>
                            </a>
                        `;
                    }).join('');
                    showDropdown();
                } else {
                    dropdown.innerHTML = '<div class="p-3 text-center text-muted small">No services found.</div>';
                    showDropdown();
                }
            });

            document.addEventListener('click', (e) => {
                const target = e.target;
                if (!(target instanceof Element)) return;
                if (!target.closest('.search-hub-wrapper')) {
                    hideDropdown();
                }
            });
        });
    </script>
    @if($showDashboardChrome && trim($__env->yieldContent('hide_mobile_nav')) !== 'true')
        <x-nexus.mobile-nav />
    @endif

    @stack('scripts')
</body>
</html>
