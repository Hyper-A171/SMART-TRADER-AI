@extends('layouts.app')

@section('title', 'Sign In')

@section('content')
<div class="row justify-content-center mt-4">
    <div class="col-md-5 col-lg-4">
        <div class="card shadow-sm border-0 rounded-4">
            <div class="card-body p-4">
                <h4 class="fw-bold mb-1">Smart Trader AI</h4>
                <p class="text-muted small mb-4">Sign in to your ₹1,000 NSE Paper Trading Console</p>

                <form method="POST" action="{{ route('login.submit') }}">
                    @csrf
                    <div class="mb-3">
                        <label for="email" class="form-label fw-semibold">Email</label>
                        <input id="email" type="email" name="email" value="{{ old('email', app()->environment('local') ? 'trader@smarttrader.ai' : '') }}"
                               class="form-control" required autofocus>
                    </div>
                    <div class="mb-3">
                        <label for="password" class="form-label fw-semibold">Password</label>
                        <input id="password" type="password" name="password" value=""
                               class="form-control" required>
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

                <div class="text-center mt-3 small">
                    New user? <a href="{{ route('register') }}">Create a free paper account (₹1,000 virtual capital)</a>
                </div>
            </div>
        </div>
    </div>
</div>
@endsection
