<!DOCTYPE html>
<html lang="en" data-bs-theme="light">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>@yield('title', 'Smart Trader AI') — NSE Paper Trading</title>
    <script>
        !function () {
            try {
                var saved = localStorage.getItem('st_theme');
                if (saved === 'dark' || saved === 'light') {
                    document.documentElement.setAttribute('data-bs-theme', saved);
                }
            } catch (_) {}
        }();
    </script>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="{{ asset('css/smart-trader.css') }}" rel="stylesheet">
</head>
<body>
<a href="#mainContent" class="skip-link">Skip to main content</a>

<div class="st-shell">
    @auth
        <aside class="st-sidebar" aria-label="Primary Sidebar Navigation">
            <div class="st-sidebar-brand">
                <a href="{{ route('dashboard') }}" class="d-flex align-items-center gap-2 text-decoration-none text-white min-w-0">
                    <span class="st-brand-mark">ST</span>
                    <span class="st-brand-text text-truncate">
                        <span class="fw-bold d-block lh-sm">Smart Trader AI</span>
                        <span class="small text-secondary" style="font-size: 0.7rem;">NSE Paper Terminal</span>
                    </span>
                </a>
                <button type="button" id="sidebarCollapseBtn" class="btn btn-sm btn-outline-secondary border-0 text-light" title="Toggle sidebar" aria-label="Toggle sidebar">
                    &#9776;
                </button>
            </div>

            <div class="flex-grow-1 py-2">
                <div class="st-nav-section-title">Trading Console</div>
                <a class="st-nav-link {{ request()->routeIs('dashboard') ? 'active' : '' }}" href="{{ route('dashboard') }}">
                    <svg class="st-nav-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="3" y="3" width="7" height="9"/><rect x="14" y="3" width="7" height="5"/><rect x="14" y="12" width="7" height="9"/><rect x="3" y="16" width="7" height="5"/></svg>
                    <span class="st-nav-label">Command Center</span>
                </a>
                <a class="st-nav-link {{ request()->routeIs('strategies.*') ? 'active' : '' }}" href="{{ route('strategies.index') }}">
                    <svg class="st-nav-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="22 12 18 12 15 21 9 3 6 12 2 12"/></svg>
                    <span class="st-nav-label">Strategies &amp; Backtests</span>
                </a>
                <a class="st-nav-link {{ request()->routeIs('learning.*') ? 'active' : '' }}" href="{{ route('learning.index') }}">
                    <svg class="st-nav-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="9"/><path d="M9.09 9a3 3 0 0 1 5.83 1c0 2-3 3-3 3"/><line x1="12" y1="17" x2="12.01" y2="17"/></svg>
                    <span class="st-nav-label">Self-Learning &amp; AI</span>
                </a>
                <a class="st-nav-link {{ request()->routeIs('automation.*') ? 'active' : '' }}" href="{{ route('automation.logs') }}">
                    <svg class="st-nav-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/><line x1="16" y1="13" x2="8" y2="13"/><line x1="16" y1="17" x2="8" y2="17"/></svg>
                    <span class="st-nav-label">Agent Logs</span>
                </a>

                <div class="st-nav-section-title">Channels &amp; Signals</div>
                <a class="st-nav-link {{ request()->routeIs('tradingview.*') ? 'active' : '' }}" href="{{ route('tradingview.index') }}">
                    <svg class="st-nav-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M3 3v18h18"/><path d="m19 9-5 5-4-4-3 3"/></svg>
                    <span class="st-nav-label">TradingView</span>
                </a>
                <a class="st-nav-link {{ request()->routeIs('settings.telegram*') ? 'active' : '' }}" href="{{ route('settings.telegram') }}">
                    <svg class="st-nav-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="m22 2-7 20-4-9-9-4Z"/><path d="M22 2 11 13"/></svg>
                    <span class="st-nav-label">Telegram Alerts</span>
                </a>

                @if (Auth::user()?->isAdmin())
                    <div class="st-nav-section-title">Admin Infrastructure</div>
                    <a class="st-nav-link {{ request()->routeIs('settings.integrations*') ? 'active' : '' }}" href="{{ route('settings.integrations') }}">
                        <svg class="st-nav-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="3"/><path d="M19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 1 1-2.83 2.83l-.06-.06a1.65 1.65 0 0 0-1.82-.33 1.65 1.65 0 0 0-1 1.51V21a2 2 0 0 1-4 0v-.09A1.65 1.65 0 0 0 9 19.4a1.65 1.65 0 0 0-1.82.33l-.06.06a2 2 0 1 1-2.83-2.83l.06-.06a1.65 1.65 0 0 0 .33-1.82 1.65 1.65 0 0 0-1.51-1H3a2 2 0 0 1 0-4h.09A1.65 1.65 0 0 0 4.6 9a1.65 1.65 0 0 0-.33-1.82l-.06-.06a2 2 0 1 1 2.83-2.83l.06.06a1.65 1.65 0 0 0 1.82.33H9a1.65 1.65 0 0 0 1-1.51V3a2 2 0 0 1 4 0v.09a1.65 1.65 0 0 0 1 1.51 1.65 1.65 0 0 0 1.82-.33l.06-.06a2 2 0 1 1 2.83 2.83l-.06.06a1.65 1.65 0 0 0-.33 1.82V9c.26.6.79 1 1.44 1.07H21a2 2 0 0 1 0 4h-.09a1.65 1.65 0 0 0-1.51 1Z"/></svg>
                        <span class="st-nav-label">Integrations</span>
                    </a>
                    <a class="st-nav-link {{ request()->routeIs('market-data.connections*') ? 'active' : '' }}" href="{{ route('market-data.connections') }}">
                        <svg class="st-nav-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><ellipse cx="12" cy="5" rx="9" ry="3"/><path d="M3 5v14c0 1.66 4 3 9 3s9-1.34 9-3V5"/><path d="M3 12c0 1.66 4 3 9 3s9-1.34 9-3"/></svg>
                        <span class="st-nav-label">Market Data</span>
                    </a>
                @endif
            </div>

            <div class="p-3 border-top border-secondary border-opacity-25 small st-sidebar-footer-text">
                <div class="text-success fw-semibold">PAPER ONLY ACTIVE</div>
                <div class="text-secondary" style="font-size: 0.72rem;">Mandatory Stop-Loss &bull; Real broker disabled</div>
            </div>
        </aside>
    @endauth

    <div class="st-main-wrap @guest st-auth-shell @endguest">
        <header class="st-topbar">
            <div class="d-flex align-items-center gap-2 min-w-0">
                @auth
                    <button class="btn btn-outline-secondary btn-sm d-lg-none navbar-toggler" type="button" data-bs-toggle="offcanvas" data-bs-target="#mobileNavDrawer" aria-controls="mobileNavDrawer" aria-label="Open navigation menu">
                        <span class="navbar-toggler-icon"></span>
                    </button>
                @else
                    <a class="fw-bold text-decoration-none d-flex align-items-center gap-2" href="{{ url('/') }}">
                        <span class="st-brand-mark">ST</span>
                        <span>Smart Trader AI</span>
                    </a>
                @endauth
                <span class="badge bg-success-subtle text-success-emphasis border border-success-subtle">PAPER ONLY</span>
                <span class="badge bg-danger text-white d-none d-md-inline-block">REAL TRADING DISABLED</span>
            </div>

            <div class="d-flex align-items-center gap-2 ms-auto">
                <span id="globalIstClock" class="badge bg-light text-dark border mono d-none d-sm-inline-block">--:--:-- IST</span>
                <button type="button" id="themeToggleBtn" class="btn btn-outline-secondary btn-sm" aria-label="Toggle color theme">
                    <span id="themeToggleLabel">Light</span>
                </button>
                @auth
                    <span class="small fw-semibold d-none d-md-inline">{{ Auth::user()->name }}</span>
                    <form method="POST" action="{{ route('logout') }}" class="m-0">
                        @csrf
                        <button type="submit" class="btn btn-outline-danger btn-sm">Logout</button>
                    </form>
                @endauth
            </div>
        </header>

        <main class="st-content" id="mainContent">
            @if (session('status'))
                <div class="alert alert-success alert-dismissible fade show shadow-sm" role="alert">
                    {{ session('status') }}
                    <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
                </div>
            @endif

            @if ($errors->any())
                <div class="alert alert-danger alert-dismissible fade show shadow-sm" role="alert">
                    <strong>Action blocked:</strong>
                    <ul class="mb-0 mt-1">
                        @foreach ($errors->all() as $error)
                            <li>{{ $error }}</li>
                        @endforeach
                    </ul>
                    <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
                </div>
            @endif

            @yield('content')
        </main>
    </div>
</div>

@auth
    <nav class="st-bottom-nav" aria-label="Mobile Quick Navigation">
        <a class="st-bottom-nav-item {{ request()->routeIs('dashboard') ? 'active' : '' }}" href="{{ route('dashboard') }}">
            <span>Dashboard</span>
        </a>
        <a class="st-bottom-nav-item {{ request()->routeIs('strategies.*') ? 'active' : '' }}" href="{{ route('strategies.index') }}">
            <span>Strategies</span>
        </a>
        <a class="st-bottom-nav-item {{ request()->routeIs('learning.*') ? 'active' : '' }}" href="{{ route('learning.index') }}">
            <span>Learning</span>
        </a>
        <a class="st-bottom-nav-item {{ request()->routeIs('automation.*') ? 'active' : '' }}" href="{{ route('automation.logs') }}">
            <span>Logs</span>
        </a>
        <button type="button" class="st-bottom-nav-item" data-bs-toggle="offcanvas" data-bs-target="#mobileNavDrawer" aria-controls="mobileNavDrawer">
            <span>Menu</span>
        </button>
    </nav>

    <div class="offcanvas offcanvas-start" tabindex="-1" id="mobileNavDrawer" aria-labelledby="mobileNavDrawerLabel">
        <div class="offcanvas-header border-bottom">
            <h5 class="offcanvas-title fw-bold d-flex align-items-center gap-2" id="mobileNavDrawerLabel">
                <span class="st-brand-mark">ST</span>
                <span>Smart Trader AI</span>
            </h5>
            <button type="button" class="btn-close" data-bs-dismiss="offcanvas" aria-label="Close"></button>
        </div>
        <div class="offcanvas-body d-flex flex-column gap-1">
            <a class="btn btn-sm text-start {{ request()->routeIs('dashboard') ? 'btn-primary' : 'btn-light' }}" href="{{ route('dashboard') }}">Command Center</a>
            <a class="btn btn-sm text-start {{ request()->routeIs('strategies.*') ? 'btn-primary' : 'btn-light' }}" href="{{ route('strategies.index') }}">Strategies &amp; Backtests</a>
            <a class="btn btn-sm text-start {{ request()->routeIs('learning.*') ? 'btn-primary' : 'btn-light' }}" href="{{ route('learning.index') }}">Self-Learning &amp; AI</a>
            <a class="btn btn-sm text-start {{ request()->routeIs('automation.*') ? 'btn-primary' : 'btn-light' }}" href="{{ route('automation.logs') }}">Agent Logs</a>
            <a class="btn btn-sm text-start {{ request()->routeIs('tradingview.*') ? 'btn-primary' : 'btn-light' }}" href="{{ route('tradingview.index') }}">TradingView</a>
            <a class="btn btn-sm text-start {{ request()->routeIs('settings.telegram*') ? 'btn-primary' : 'btn-light' }}" href="{{ route('settings.telegram') }}">Telegram Alerts</a>
            @if (Auth::user()?->isAdmin())
                <hr class="my-2">
                <a class="btn btn-sm text-start {{ request()->routeIs('settings.integrations*') ? 'btn-primary' : 'btn-light' }}" href="{{ route('settings.integrations') }}">Integrations &amp; Readiness</a>
                <a class="btn btn-sm text-start {{ request()->routeIs('market-data.connections*') ? 'btn-primary' : 'btn-light' }}" href="{{ route('market-data.connections') }}">Market Data Connections</a>
            @endif
        </div>
    </div>
@endauth

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<script src="{{ asset('js/smart-trader.js') }}"></script>
@stack('scripts')
</body>
</html>
