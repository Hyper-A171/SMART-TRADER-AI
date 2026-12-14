<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>@yield('title', 'Smart Trader AI') — NSE Paper Trading</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <style>
        body {
            background-color: #f4f6f9;
            font-family: system-ui, -apple-system, "Segoe UI", Roboto, sans-serif;
        }
        .navbar-brand {
            font-weight: 700;
            letter-spacing: -0.02em;
        }
        .kpi-card {
            border: 1px solid #e2e8f0;
            border-radius: 0.75rem;
            background: #ffffff;
            transition: box-shadow 0.15s ease;
        }
        .kpi-card:hover {
            box-shadow: 0 4px 14px rgba(15, 23, 42, 0.06);
        }
        .kpi-label {
            font-size: 0.75rem;
            text-transform: uppercase;
            letter-spacing: 0.04em;
            color: #64748b;
            font-weight: 600;
        }
        .kpi-value {
            font-size: 1.35rem;
            font-weight: 700;
            color: #0f172a;
        }
        .mono {
            font-variant-numeric: tabular-nums;
        }
    </style>
</head>
<body>
<nav class="navbar navbar-expand-lg navbar-dark bg-dark border-bottom border-secondary">
    <div class="container-fluid px-3 px-lg-4">
        <a class="navbar-brand d-flex align-items-center gap-2" href="{{ url('/') }}">
            <span>Smart Trader AI</span>
            <span class="badge bg-success-subtle text-success-emphasis border border-success-subtle small">
                PAPER ONLY
            </span>
        </a>
        <button class="navbar-toggler ms-2" type="button" data-bs-toggle="collapse" data-bs-target="#mainNavCollapse" aria-controls="mainNavCollapse" aria-expanded="false" aria-label="Toggle navigation">
            <span class="navbar-toggler-icon"></span>
        </button>
        <div class="collapse navbar-collapse" id="mainNavCollapse">
            @auth
                <div class="navbar-nav gap-lg-3 ms-lg-3 my-2 my-lg-0">
                    <a class="nav-link {{ request()->routeIs('dashboard') ? 'active fw-semibold text-white' : 'text-secondary' }}"
                       href="{{ route('dashboard') }}">Dashboard</a>
                    <a class="nav-link {{ request()->routeIs('strategies.*') ? 'active fw-semibold text-white' : 'text-secondary' }}"
                       href="{{ route('strategies.index') }}">Strategies &amp; Backtests</a>
                    <a class="nav-link {{ request()->routeIs('learning.*') ? 'active fw-semibold text-white' : 'text-secondary' }}"
                       href="{{ route('learning.index') }}">Self-Learning &amp; Alerts</a>
                    <a class="nav-link {{ request()->routeIs('automation.*') ? 'active fw-semibold text-white' : 'text-secondary' }}"
                       href="{{ route('automation.logs') }}">Agent Logs</a>
                    <a class="nav-link {{ request()->routeIs('tradingview.*') ? 'active fw-semibold text-white' : 'text-secondary' }}"
                       href="{{ route('tradingview.index') }}">TradingView</a>
                    <a class="nav-link {{ request()->routeIs('settings.telegram*') ? 'active fw-semibold text-white' : 'text-secondary' }}"
                       href="{{ route('settings.telegram') }}">Telegram</a>
                    @if (Auth::user()?->isAdmin())
                        <a class="nav-link {{ request()->routeIs('settings.integrations*') ? 'active fw-semibold text-white' : 'text-secondary' }}"
                           href="{{ route('settings.integrations') }}">Integrations</a>
                        <a class="nav-link {{ request()->routeIs('market-data.connections*') ? 'active fw-semibold text-white' : 'text-secondary' }}"
                           href="{{ route('market-data.connections') }}">Market Data</a>
                    @endif
                </div>
            @endauth
            <div class="d-flex align-items-center gap-3 ms-auto mt-2 mt-lg-0">
                <span class="badge bg-danger text-white d-none d-md-inline-block">
                    REAL TRADING DISABLED
                </span>
                @auth
                    <span class="text-light small d-none d-sm-inline">{{ Auth::user()->name }}</span>
                    <form method="POST" action="{{ route('logout') }}" class="m-0">
                        @csrf
                        <button type="submit" class="btn btn-outline-light btn-sm">Logout</button>
                    </form>
                @endauth
            </div>
        </div>
    </div>
</nav>

<main class="container-fluid px-3 px-lg-4 py-4">
    @if (session('status'))
        <div class="alert alert-success alert-dismissible fade show" role="alert">
            {{ session('status') }}
            <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
        </div>
    @endif

    @if ($errors->any())
        <div class="alert alert-danger alert-dismissible fade show" role="alert">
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

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
@stack('scripts')
</body>
</html>
