@extends('layouts.app')

@section('title', 'Register')

@section('content')
<div class="row justify-content-center py-3 py-md-5">
    <div class="col-12 col-sm-10 col-md-7 col-lg-5 col-xl-4">
        <div class="card">
            <div class="card-body p-4 p-md-5">
                <span class="badge bg-success-subtle text-success-emphasis border border-success-subtle mb-2">PAPER ACCOUNT</span>
                <h4 class="fw-bold mb-1">Create Paper Account</h4>
                <p class="text-muted small mb-4">Starts automatically with ₹1,000.00 virtual NSE capital.</p>

                <form method="POST" action="{{ route('register.submit') }}">
                    @csrf
                    <div class="mb-3">
                        <label for="name" class="form-label fw-semibold small">Full Name</label>
                        <input id="name" type="text" name="name" value="{{ old('name') }}" class="form-control" autocomplete="name" required autofocus>
                    </div>
                    <div class="mb-3">
                        <label for="email" class="form-label fw-semibold small">Email Address</label>
                        <input id="email" type="email" name="email" value="{{ old('email') }}" class="form-control" autocomplete="email" required>
                    </div>
                    <div class="mb-3">
                        <label for="password" class="form-label fw-semibold small">Password (min 8 chars)</label>
                        <input id="password" type="password" name="password" class="form-control" autocomplete="new-password" required>
                    </div>
                    <div class="mb-3">
                        <label for="password_confirmation" class="form-label fw-semibold small">Confirm Password</label>
                        <input id="password_confirmation" type="password" name="password_confirmation" class="form-control" autocomplete="new-password" required>
                    </div>
                    <button type="submit" class="btn btn-primary w-100 fw-semibold">Create ₹1,000 Paper Portfolio</button>
                </form>

                <div class="text-center mt-4 small">
                    Already registered? <a href="{{ route('login') }}" class="fw-semibold">Sign in</a>
                </div>
            </div>
        </div>
    </div>
</div>
@endsection
