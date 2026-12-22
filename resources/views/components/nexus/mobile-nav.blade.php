@php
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
        'email.unsubscribe'
    ) || request()->is('/')
      || request()->is('explore*')
      || request()->is('webinars*')
      || request()->is('blog*')
      || request()->is('pages*')
      || request()->is('agents*')
      || request()->is('logistics*');

    $isExplicitPublic = trim($__env->yieldContent('is_public_page')) === 'true';
    $isAuthPage = request()->routeIs(
        'login', 'register', 'password.*', 'admin.login', 'admin.2fa.*',
        'logistics.ops.login', 'auction.login', 'auction.register',
        '2fa.*', 'auth.google.*', 'verification.*'
    );
    $hideMobileNav = trim($__env->yieldContent('hide_mobile_nav')) === 'true' || trim($__env->yieldContent('hide_bottom_nav')) === 'true';
    $shouldRender = ! ($isPublicRoute || $isExplicitPublic || $isAuthPage || $hideMobileNav);
    // Admin sessions must never be sent to user wallet/profile pages.
    $isAdminContext = auth('admin')->check() && (request()->routeIs('admin.*') || ! auth()->check());
    $isSuperAdmin = $isAdminContext && (bool) auth('admin')->user()?->is_super_admin;
@endphp
@if($shouldRender && $isAdminContext)
<nav class="nexus-mobile-bottom-nav d-md-none" aria-label="Admin Mobile Navigation">
    <a href="{{ route('admin.dashboard') }}" class="mobile-nav-link {{ request()->routeIs('admin.dashboard') ? 'active' : '' }}">
        <i class="fa-solid fa-house"></i>
        <span>Home</span>
    </a>
    <a href="{{ route('admin.users.index') }}" class="mobile-nav-link {{ request()->routeIs('admin.users.*') ? 'active' : '' }}">
        <i class="fa-solid fa-users"></i>
        <span>Users</span>
    </a>
    @if($isSuperAdmin)
    <a href="{{ route('admin.settings.index') }}" class="mobile-nav-link mobile-nav-highlight {{ request()->routeIs('admin.settings.*') ? 'active' : '' }}">
        <div class="highlight-icon">
            <i class="fa-solid fa-gear"></i>
        </div>
        <span>Settings</span>
    </a>
    @else
    <a href="{{ route('admin.verifications.index') }}" class="mobile-nav-link mobile-nav-highlight {{ request()->routeIs('admin.verifications.*') ? 'active' : '' }}">
        <div class="highlight-icon">
            <i class="fa-solid fa-shield-halved"></i>
        </div>
        <span>Verify</span>
    </a>
    @endif
    <a href="{{ route('admin.transactions.index') }}" class="mobile-nav-link {{ request()->routeIs('admin.transactions.*') ? 'active' : '' }}">
        <i class="fa-solid fa-clock-rotate-left"></i>
        <span>History</span>
    </a>
    <a href="{{ route('admin.profile.edit') }}" class="mobile-nav-link {{ request()->routeIs('admin.profile.*') ? 'active' : '' }}">
        <i class="fa-solid fa-user-gear"></i>
        <span>Profile</span>
    </a>
</nav>
@elseif($shouldRender)
<nav class="nexus-mobile-bottom-nav d-md-none" aria-label="Mobile Navigation">
    <a href="{{ route('dashboard') }}" class="mobile-nav-link {{ request()->routeIs('dashboard') ? 'active' : '' }}">
        <i class="fa-solid fa-house"></i>
        <span>Home</span>
    </a>
    <a href="{{ Route::has('services.identity.hub') ? route('services.identity.hub') : url('services/identity') }}" class="mobile-nav-link {{ request()->is('services*') ? 'active' : '' }}">
        <i class="fa-solid fa-screwdriver-wrench"></i>
        <span>Services</span>
    </a>
    <a href="{{ Route::has('wallet.fund') ? route('wallet.fund') : url('wallet/fund') }}" class="mobile-nav-link mobile-nav-highlight {{ request()->is('wallet*') ? 'active' : '' }}">
        <div class="highlight-icon">
            <i class="fa-solid fa-wallet"></i>
        </div>
        <span>Wallet</span>
    </a>
    <a href="{{ Route::has('history') ? route('history') : url('history') }}" class="mobile-nav-link {{ request()->is('history*') ? 'active' : '' }}">
        <i class="fa-solid fa-clock-rotate-left"></i>
        <span>History</span>
    </a>
    <a href="{{ Route::has('profile.edit') ? route('profile.edit') : (Route::has('profile') ? route('profile') : url('profile')) }}" class="mobile-nav-link {{ request()->is('profile*') ? 'active' : '' }}">
        <i class="fa-solid fa-user"></i>
        <span>Profile</span>
    </a>
</nav>
@endif
