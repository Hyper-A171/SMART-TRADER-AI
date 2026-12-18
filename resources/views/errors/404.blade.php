@extends('layouts.app')
@section('title', '404 — Page Not Found')
@section('content')
<div class="row justify-content-center py-5">
    <div class="col-md-6 text-center">
        <div class="card p-4 p-md-5">
            <div class="display-5 fw-bold text-primary mono">404</div>
            <h4 class="fw-bold mt-2">Page Not Found</h4>
            <p class="text-muted small mb-4">The requested Smart Trader AI route could not be found.</p>
            <div><a href="{{ url('/') }}" class="btn btn-primary btn-sm">Return to Command Center</a></div>
        </div>
    </div>
</div>
@endsection
