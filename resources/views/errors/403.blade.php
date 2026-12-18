@extends('layouts.app')
@section('title', '403 — Access Restricted')
@section('content')
<div class="row justify-content-center py-5">
    <div class="col-md-6 text-center">
        <div class="card p-4 p-md-5">
            <div class="display-5 fw-bold text-warning mono">403</div>
            <h4 class="fw-bold mt-2">Access Restricted</h4>
            <p class="text-muted small mb-4">You are not authorized to access this resource or perform this action.</p>
            <div><a href="{{ url('/') }}" class="btn btn-primary btn-sm">Return to Command Center</a></div>
        </div>
    </div>
</div>
@endsection
