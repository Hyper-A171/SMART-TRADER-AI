@extends('layouts.app')
@section('title', '500 — Server Error')
@section('content')
<div class="row justify-content-center py-5">
    <div class="col-md-6 text-center">
        <div class="card p-4 p-md-5">
            <div class="display-5 fw-bold text-danger mono">500</div>
            <h4 class="fw-bold mt-2">Unexpected Server Error</h4>
            <p class="text-muted small mb-4">An unexpected issue interrupted this request. All paper trading risk guards remain active.</p>
            <div><a href="{{ url('/') }}" class="btn btn-primary btn-sm">Return to Command Center</a></div>
        </div>
    </div>
</div>
@endsection
