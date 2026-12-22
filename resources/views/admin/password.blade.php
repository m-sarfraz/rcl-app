@extends('layouts.admin')
@section('title','Change password')
@section('page-title','Change password')
@section('content')
<div class="rcl-card" style="max-width:520px;">
    <div class="rcl-card-body">
        @if($forced)
            <p style="font-size:.85rem;color:var(--rcl-gold);"><i class="bi bi-shield-lock"></i> Choose your own password before continuing.</p>
        @endif
        <form method="POST" action="{{ route('admin.password.update') }}">
            @csrf @method('PUT')
            <div class="mb-3">
                <label class="form-label">Current password</label>
                <input type="password" name="current_password" class="form-control" required autocomplete="current-password">
            </div>
            <div class="mb-3">
                <label class="form-label">New password</label>
                <input type="password" name="password" class="form-control" required autocomplete="new-password" placeholder="At least 8 characters, letters and numbers">
            </div>
            <div class="mb-3">
                <label class="form-label">Confirm new password</label>
                <input type="password" name="password_confirmation" class="form-control" required autocomplete="new-password">
            </div>
            <button class="btn btn-rcl-primary">Change password</button>
        </form>
    </div>
</div>
@endsection
