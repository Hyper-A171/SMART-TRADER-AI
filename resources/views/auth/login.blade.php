@extends('layouts.app')

@section('title', 'Sign In')

@section('content')
<div class="row justify-content-center align-items-center py-3 py-md-5">
    <div class="col-12 col-lg-9 col-xl-8">
        <div class="card overflow-hidden">
            <div class="row g-0">
                <div class="col-md-6 bg-dark text-light p-4 p-lg-5 d-flex flex-column justify-content-between">
                    <div>
                        <span class="badge bg-success-subtle text-success-emphasis border border-success-subtle mb-3">PAPER ONLY · NO REAL ORDERS</span>
                        <h3 class="fw-bold mb-2">Smart Trader AI Terminal</h3>
                        <p class="text-secondary small mb-4">
                            Quantitative NSE paper trading powered by live Upstox market feeds, calibrated prediction modeling, and self-learning execution controls.
                        </p>
                        <ul class="list-unstyled small text-secondary d-grid gap-2 mb-0">
                            <li>&bull; ₹1,000.00 isolated virtual starting capital</li>
                            <li>&bull; 1% risk/trade sizing &amp; 3% daily loss breaker</li>
                            <li>&bull; Mandatory Stop-Loss &amp; zero leverage/shorting</li>
                            <li>&bull; Bayesian + EV after-cost signal evaluation</li>
                        </ul>
                    </div>
                    <div class="small text-secondary pt-4 border-top border-secondary border-opacity-25 mt-4">
                        Exchange: NSE India &bull; Timezone: Asia/Kolkata
                    </div>
                </div>
                <div class="col-md-6 p-4 p-lg-5">
                    <h4 class="fw-bold mb-1">Sign In</h4>
                    <p class="text-muted small mb-4">Access your paper trading console</p>

                    <form method="POST" action="{{ route('login.submit') }}">
                        @csrf
                        <div class="mb-3">
                            <label for="email" class="form-label fw-semibold small">Email Address</label>
                            <input id="email" type="email" name="email"
                                   value="{{ old('email', app()->environment('local') ? 'trader@smarttrader.ai' : '') }}"
                                   class="form-control" autocomplete="email" required autofocus>
                        </div>
                        <div class="mb-3">
                            <label for="password" class="form-label fw-semibold small">Password</label>
                            <input id="password" type="password" name="password" value=""
                                   class="form-control" autocomplete="current-password" required>
                        </div>
                        <div class="form-check mb-3">
                            <input id="remember" type="checkbox" name="remember" class="form-check-input">
                            <label for="remember" class="form-check-label small">Keep me signed in</label>
                        </div>
                        <button type="submit" class="btn btn-primary w-100 fw-semibold">Sign In</button>
                    </form>

                    @if (app()->environment('local'))
                        <div class="alert alert-info small mt-3 mb-0">
                            <strong>Seeded Demo Account:</strong><br>
                            Email: <code>trader@smarttrader.ai</code><br>
                            Password: <code>password</code>
                        </div>
                    @endif

                    <div class="text-center mt-4 small">
                        New user? <a href="{{ route('register') }}" class="fw-semibold">Create a free paper account (₹1,000 virtual capital)</a>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>
@endsection
