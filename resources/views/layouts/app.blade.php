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

    <!-- Fuwa.NG Styles -->
    <link rel="stylesheet" href="{{ asset('assets/nexus/css/nexus.css?v=' . @filemtime(public_path('assets/nexus/css/nexus.css')) ) }}">
    <link rel="stylesheet" href="{{ asset('assets/nexus/css/payment-modal.css?v=' . @filemtime(public_path('assets/nexus/css/payment-modal.css')) ) }}">
    <link rel="stylesheet" href="{{ asset('assets/nexus/css/fuwa-desk.css?v=' . @filemtime(public_path('assets/nexus/css/fuwa-desk.css'))) }}">
    <!-- Payment Gateway Scripts -->
    <script src="https://js.paystack.co/v1/inline.js" defer></script>
    <script src="https://checkout.flutterwave.com/v3.js" defer></script>
    <script nonce="{{ $cspNonce ?? '' }}">
        window.authUserEmail = @json(Auth::check() ? Auth::user()->email : null);
    </script>
    
    @vite(['resources/js/vendor.js', 'resources/js/layout.js'])
    <link rel="stylesheet" href="https://unpkg.com/intro.js/minified/introjs.min.css">
    
    <!-- Theme Detection (Eliminates Flash of Unstyled Theme) -->
    <script nonce="{{ $cspNonce ?? '' }}">
        (function() {
            try {
                var savedTheme = localStorage.getItem('theme');
                if (!savedTheme && localStorage.getItem('high-contrast') === 'true') {
                    savedTheme = 'light';
                }
                var theme = (savedTheme === 'light' || savedTheme === 'dark') ? savedTheme : 'dark';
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
        }
        
        html, body {
            margin: 0;
            padding: 0;
            width: 100%;
            height: 100%;
            background-color: var(--clr-bg);
            color: var(--clr-text-main);
            font-family: 'Outfit', sans-serif;
        }

        .container-main, .main, .nexus-main {
            margin: 0;
            padding: 0;
            width: 100%;
        }

        @media (max-width: 991.98px) {
            .topbar {
                padding-left: 72px;
            }
        }

        @media(min-width: 900px) {
            .nexus-main {
                margin-left: var(--sidebar-w);
            }
        }
        
        .fade-in { animation: fadeIn 0.3s ease; }
        @keyframes fadeIn { from { opacity: 0; transform: translateY(10px); } to { opacity: 1; transform: translateY(0); } }

        /* Bootstrap Overrides for Fuwa.NG */
        .modal-content { background: var(--clr-bg-card); backdrop-filter: blur(20px); border: var(--border-glass); border-radius: 20px; }
        .form-control { background: rgba(255,255,255,0.05); border: var(--border-glass); color: #fff; border-radius: 12px; padding: 12px; }
        .form-control:focus { background: rgba(255,255,255,0.08); border-color: var(--clr-primary); color: #fff; box-shadow: none; }
        .btn-primary { background: linear-gradient(135deg, var(--clr-primary), var(--clr-primary-hover)); border: none; border-radius: 12px; padding: 12px 24px; font-weight: 600; }
        .btn-primary:hover { transform: translateY(-2px); box-shadow: var(--shadow-glow); }
        .dropdown-menu { background: var(--clr-bg-nav); backdrop-filter: blur(15px); border: var(--border-glass); border-radius: 15px; }
        .dropdown-item { color: var(--clr-text-muted); padding: 10px 20px; }
        .dropdown-item:hover { background: rgba(255,255,255,0.05); color: #fff; }
    </style>
    
    @stack('styles')
</head>
<body class="{{ Auth::check() ? 'dashboard-body' : '' }}">
    <!-- Background Elements -->
    <div class="bg-glow blob-1"></div>
    <div class="bg-glow blob-2"></div>

    @auth
    <!-- Mobile Toggle -->
    <button class="mobile-toggle d-block d-lg-none" id="sidebarToggle" aria-label="Toggle Navigation Sidebar" aria-expanded="false" aria-controls="sidebar">
        <i class="fa-solid fa-bars" aria-hidden="true"></i>
    </button>

    <!-- Sidebar -->
    <aside class="sidebar" id="sidebar">
        <div class="sidebar-header">
            <div class="sidebar-logo">
                <img src="{{ asset('images/logo-horizontal.png') }}" alt="Fuwa.NG" loading="lazy" decoding="async" style="height: 28px; width: auto;">
            </div>
            <div class="sidebar-user">
                <div class="sidebar-avatar" style="background: url('{{ asset('images/avatar-placeholder.png') }}') center/cover;"></div>
                <div class="sidebar-user-info">
                    <div class="su-name">{{ Auth::user()->fullname ?? Auth::user()->username }}</div>
                    <div class="su-role">{{ ucfirst(Auth::user()->role ?? 'User') }}</div>
                </div>
            </div>
        </div>

        <nav class="sidebar-nav">
            <div class="nav-section">Main Menu</div>
            @if(Auth::user() && method_exists(Auth::user(), 'isApprovedEnrollmentAgent') && Auth::user()->isApprovedEnrollmentAgent())
                <div class="nav-item {{ Request::routeIs('agent.dashboard') ? 'active' : '' }}">
                    <a href="{{ route('agent.dashboard') }}" class="text-warning fw-bold"><i class="fa-solid fa-id-card-clip text-warning"></i> Agency Dashboard</a>
                </div>
            @elseif(Auth::user() && isset(Auth::user()->enrollmentAgent) && Auth::user()->enrollmentAgent)
                <div class="nav-item {{ Request::routeIs('agent.onboarding.*') ? 'active' : '' }}">
                    <a href="{{ route('agent.onboarding.index') }}"><i class="fa-solid fa-user-shield text-info"></i> Enrollment Agent</a>
                </div>
            @else
                <div class="nav-item {{ Request::routeIs('agent.*') ? 'active' : '' }}">
                    <a href="{{ route('agent.landing') }}"><i class="fa-solid fa-user-shield text-info"></i> Enrollment Agent</a>
                </div>
            @endif
            <div class="nav-item {{ Request::routeIs('dashboard') ? 'active' : '' }}">
                <a href="{{ route('dashboard') }}"><i class="fa-solid fa-house"></i> Overview</a>
            </div>
            @if(Route::has('parcels.dashboard'))
            <div class="nav-item {{ Request::is('parcels-agent*') ? 'active' : '' }}">
                <a href="{{ route('parcels.dashboard') }}"><i class="fa-solid fa-box-open"></i> Parcels Agent</a>
            </div>
            @endif

            <div class="nav-section">Identity & Trust</div>
            <div class="nav-item {{ Request::routeIs('services.nin') ? 'active' : '' }}">
                <a href="{{ route('services.nin') }}"><i class="fa-solid fa-id-card"></i> NIN Verify</a>
            </div>
            <div class="nav-item {{ Request::routeIs('services.bvn') ? 'active' : '' }}">
                <a href="{{ route('services.bvn') }}"><i class="fa-solid fa-building-columns"></i> BVN Verify</a>
            </div>

            <div class="nav-item {{ (Request::routeIs('services.vtu.*') || Request::routeIs('services.airtime*') || Request::routeIs('services.data*')) ? 'active' : '' }}">
                <a href="{{ route('services.vtu.hub') }}"><i class="fa-solid fa-mobile-screen-button"></i> VTU Hub</a>
            </div>

            <div style="padding:8px 14px;color:inherit">@include('partials.identity-service-links')</div>
            <div class="nav-section">Fuwa.NG Ecosystem</div>
            <div class="nav-item {{ Request::routeIs('services.agency') ? 'active' : '' }}">
                <a href="{{ route('services.agency') }}"><i class="fa-solid fa-store text-info"></i> Agency Banking</a>
            </div>
            <div class="nav-item {{ Request::routeIs('services.virtual_card') ? 'active' : '' }}">
                <a href="{{ route('services.virtual_card') }}"><i class="fa-solid fa-credit-card text-primary"></i> Virtual Cards</a>
            </div>
            <div class="nav-item {{ Request::routeIs('services.fx') ? 'active' : '' }}">
                <a href="{{ route('services.fx') }}"><i class="fa-solid fa-arrows-rotate text-purple"></i> FX Exchange</a>
            </div>
            <div class="nav-item {{ Request::routeIs('services.invoicing') ? 'active' : '' }}">
                <a href="{{ route('services.invoicing') }}"><i class="fa-solid fa-file-invoice-dollar text-warning"></i> Invoicing</a>
            </div>
            <div class="nav-item {{ Request::routeIs('services.notary') ? 'active' : '' }}">
                <a href="{{ route('services.notary') }}"><i class="fa-solid fa-file-signature text-secondary"></i> Notary Services</a>
            </div>
            <div class="nav-item {{ Request::routeIs('services.user.logistics.*') || Request::routeIs('logistics.*') || Request::routeIs('services.postoffice') ? 'active' : '' }}">
                <a href="{{ Route::has('services.user.logistics.dashboard') ? route('services.user.logistics.dashboard') : (Route::has('logistics.home') ? route('logistics.home') : url('/logistics')) }}"><i class="fa-solid fa-mail-bulk text-danger"></i> Post Office</a>
            </div>
            <div class="nav-item {{ Request::routeIs('services.ticketing') ? 'active' : '' }}">
                <a href="{{ route('services.ticketing') }}"><i class="fa-solid fa-ticket text-accent"></i> Ticketing</a>
            </div>
            <div class="nav-item {{ Request::routeIs('services.auctions.*') || Request::routeIs('auction.*') || Request::routeIs('public.auctions.*') ? 'active' : '' }}">
                <a href="{{ Route::has('services.auctions.dashboard') ? route('services.auctions.dashboard') : (Route::has('public.auctions.index') ? route('public.auctions.index') : url('/auction')) }}"><i class="fa-solid fa-gavel text-white-50"></i> Auctions</a>
            </div>

            <div class="nav-section">Settings & Support</div>
            <div class="nav-item {{ Request::routeIs('profile') ? 'active' : '' }}">
                <a href="{{ route('profile') }}"><i class="fa-solid fa-user-gear"></i> Profile</a>
            </div>
            <div class="nav-item {{ Request::routeIs('history') ? 'active' : '' }}">
                <a href="{{ route('history') }}"><i class="fa-solid fa-clock-rotate-left"></i> History</a>
            </div>
            <div class="nav-item {{ Request::routeIs('profile.activity') ? 'active' : '' }}">
                <a href="{{ route('profile.activity') }}"><i class="fa-solid fa-list-check"></i> Activity Log</a>
            </div>
            <div class="nav-item {{ Request::routeIs('tickets.*') ? 'active' : '' }}">
                <a href="{{ route('tickets.index') }}"><i class="fa-solid fa-headset text-success"></i> Support Center</a>
            </div>
        </nav>

        <div class="sidebar-footer">
            <form action="{{ route('logout') }}" method="POST" id="logout-form">
                @csrf
                <button type="submit" class="logout-btn">
                    <i class="fa-solid fa-arrow-right-from-bracket"></i> Logout
                </button>
            </form>
        </div>
    </aside>
    @endauth

    <!-- Main Content Area -->
    <main class="main {{ Auth::check() ? 'nexus-main' : 'm-0' }}">
        @auth
        <header class="topbar">
            <div class="topbar-greeting">
                Welcome back, <span>{{ explode(' ', Auth::user()->fullname)[0] ?? Auth::user()->username }}</span>
            </div>
            <div class="topbar-right">
                <button class="action-btn text-decoration-none me-2" id="themeToggle" title="Toggle Light / Dark Mode" aria-label="Toggle theme" style="background: transparent; border: none; font-size: 1.15rem; cursor: pointer; color: var(--clr-text-muted);">
                    <i class="fa-solid fa-sun" id="themeToggleIcon"></i>
                </button>
                <div class="wallet-balance d-none d-md-block">
                    <span class="text-muted small">Balance:</span>
                    <h5 class="m-0">₦{{ number_format(Auth::user()->balance?->user_balance ?? 0, 2) }}</h5>
                </div>
                <div class="notif-btn">
                    <i class="fa-regular fa-bell"></i>
                    <div class="notif-dot"></div>
                </div>
            </div>
        </header>
        @endauth

        <div class="{{ Auth::check() ? 'dash-content' : 'container py-5' }} fade-in">
            @yield('content')
        </div>

        <footer class="py-4 {{ Auth::check() ? 'px-4' : '' }}" style="margin-top: auto; border-top: 1px solid rgba(255,255,255,0.06); background: rgba(255,255,255,0.02);">
            <div class="{{ Auth::check() ? '' : 'container' }}">
                <div class="d-flex flex-column flex-md-row align-items-start align-items-md-center justify-content-between" style="gap: 12px;">
                    <div class="text-white-50 small">
                        © {{ date('Y') }} {{ \App\Models\SystemSetting::get('site_name', 'Fuwa.NG') }}. All rights reserved.
                    </div>
                    <div class="d-flex align-items-center" style="gap: 14px;">
                        <a class="text-white-50 small" href="{{ url('/') }}">Home</a>
                        <a class="text-white-50 small" href="{{ route('services.price_list') }}">Pricing</a>
                        <a class="text-white-50 small" href="{{ route('blog.index') }}">Blog</a>
                        <a class="text-white-50 small" href="{{ route('developer.docs') }}">API Docs</a>
                        @auth
                            <a class="text-white-50 small" href="{{ route('tickets.index') }}">Support</a>
                        @else
                            <a class="text-white-50 small" href="{{ route('login') }}">Support</a>
                        @endauth
                    </div>
                </div>
            </div>
        </footer>
    </main>

    <!-- Scripts -->
    <script src="{{ asset('assets/nexus/js/csrf-fetch.js') }}"></script>
    <script src="{{ asset('assets/nexus/js/nexus.js') }}"></script>
    <script src="{{ asset('assets/nexus/js/payment-modal.js') }}"></script>
    <script src="https://unpkg.com/intro.js/minified/intro.min.js"></script>
    <script>
        (function() {
            const toggleBtn = document.getElementById('themeToggle');
            const toggleIcon = document.getElementById('themeToggleIcon');

            function updateThemeUI(theme) {
                const isLight = theme === 'light';
                document.documentElement.setAttribute('data-theme', theme);
                document.documentElement.classList.toggle('theme-light', isLight);
                document.documentElement.classList.toggle('theme-dark', !isLight);
                document.body.classList.toggle('theme-light', isLight);
                document.body.classList.toggle('theme-dark', !isLight);

                if (toggleIcon) {
                    toggleIcon.className = isLight ? 'fa-solid fa-moon' : 'fa-solid fa-sun';
                }
                if (toggleBtn) {
                    toggleBtn.setAttribute('title', isLight ? 'Switch to Dark Mode' : 'Switch to Light Mode');
                }
            }

            function getActiveTheme() {
                var stored = localStorage.getItem('theme');
                if (!stored && localStorage.getItem('high-contrast') === 'true') stored = 'light';
                return (stored === 'light' || stored === 'dark') ? stored : (document.documentElement.getAttribute('data-theme') || 'dark');
            }

            updateThemeUI(getActiveTheme());

            if (toggleBtn) {
                toggleBtn.addEventListener('click', function(e) {
                    e.preventDefault();
                    const current = document.documentElement.getAttribute('data-theme') === 'light' ? 'light' : 'dark';
                    const next = current === 'light' ? 'dark' : 'light';
                    updateThemeUI(next);
                    try {
                        localStorage.setItem('theme', next);
                        localStorage.setItem('high-contrast', next === 'light' ? 'true' : 'false');
                    } catch (e) {}
                    window.dispatchEvent(new CustomEvent('fuwa:theme-changed', { detail: { theme: next } }));
                });
            }
        })();
    </script>
    @stack('scripts')
</body>
</html>
