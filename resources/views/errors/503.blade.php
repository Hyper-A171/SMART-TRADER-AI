@extends('layouts.app')
@section('title', '503 — Service Unavailable')
@section('content')
<div class="row justify-content-center py-5">
    <div class="col-md-6 text-center">
        <div class="card p-4 p-md-5">
            <div class="display-5 fw-bold text-secondary mono">503</div>
            <h4 class="fw-bold mt-2">Maintenance / Temporarily Unavailable</h4>
            <p class="text-muted small mb-4">Smart Trader AI is momentarily unavailable. Please retry in a moment.</p>
            <div><a href="{{ url('/') }}" class="btn btn-primary btn-sm">Retry</a></div>
        </div>
    </div>
</div>
@endsection
