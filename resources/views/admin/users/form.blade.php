@extends('layouts.admin')
@section('title', $user->exists ? 'Edit user' : 'New user')
@section('page-title', $user->exists ? 'Edit user — '.$user->name : 'New user')
@section('content')
<div class="rcl-card" style="max-width:760px;">
    <div class="rcl-card-body">
        <form method="POST" action="{{ $user->exists ? route('admin.users.update',$user) : route('admin.users.store') }}" autocomplete="off">
            @csrf
            @if($user->exists) @method('PUT') @endif

            <div class="row g-3">
                <div class="col-md-6">
                    <label class="form-label">Full name *</label>
                    <input type="text" name="name" class="form-control" maxlength="80" required value="{{ old('name', $user->name) }}">
                </div>
                <div class="col-md-6">
                    <label class="form-label">Role *</label>
                    <select name="role_id" id="role_id" class="form-select" required>
                        @foreach($roles as $r)
                            <option value="{{ $r->id }}" data-scoped="{{ $r->team_scoped ? 1 : 0 }}"
                                @selected((int) old('role_id', $user->role_id ?? $roles->firstWhere('is_default', true)?->id) === $r->id)>
                                {{ $r->display_name }}
                            </option>
                        @endforeach
                    </select>
                </div>
                <div class="col-md-6">
                    <label class="form-label">Phone</label>
                    <input type="tel" name="phone" class="form-control" maxlength="32" value="{{ old('phone', $user->phone) }}" placeholder="0300 1234567 or +44…">
                </div>
                <div class="col-md-6">
                    <label class="form-label">Email</label>
                    <input type="email" name="email" class="form-control" maxlength="191" value="{{ old('email', $user->email) }}" placeholder="Needed for password reset by email">
                </div>
                <div class="col-12" id="team-row">
                    <label class="form-label">Club <span style="color:var(--rcl-muted);font-weight:400;">— required for “own club only” roles such as Captain</span></label>
                    <select name="team_id" class="form-select">
                        <option value="">No club</option>
                        @foreach($teams as $t)
                            <option value="{{ $t->id }}" @selected((int) old('team_id', $user->team_id) === $t->id)>{{ $t->name }} ({{ $t->short_code }})</option>
                        @endforeach
                    </select>
                </div>

                <div class="col-12"><hr style="border-color:var(--rcl-border);margin:.25rem 0;"></div>

                <div class="col-md-6">
                    <label class="form-label">{{ $user->exists ? 'New password' : 'Password *' }}</label>
                    <input type="password" name="password" class="form-control" autocomplete="new-password" {{ $user->exists ? '' : 'required' }}
                           placeholder="{{ $user->exists ? 'Leave empty to keep the current one' : 'At least 8 characters, letters and numbers' }}">
                </div>
                <div class="col-md-6">
                    <label class="form-label">Confirm password</label>
                    <input type="password" name="password_confirmation" class="form-control" autocomplete="new-password">
                </div>
                <div class="col-12">
                    <label class="perm-item" style="padding-left:0;">
                        <input type="hidden" name="must_change_password" value="0">
                        <input type="checkbox" name="must_change_password" value="1"
                            {{ old('must_change_password', $user->exists ? $user->must_change_password : true) ? 'checked' : '' }}>
                        <span><b>Must change password at first sign-in</b>
                            <small>They sign in with the password you set, then choose their own before doing anything else.</small></span>
                    </label>
                    @if($user->exists)
                        <small style="color:var(--rcl-muted);">Setting a new password signs this account out of the app on every phone.</small>
                    @endif
                </div>

                <div class="col-12 d-flex gap-2 mt-2">
                    <button type="submit" class="btn btn-rcl-primary">{{ $user->exists ? 'Save' : 'Create account' }}</button>
                    <a href="{{ route('admin.users.index') }}" class="btn btn-rcl-secondary">Cancel</a>
                </div>
            </div>
        </form>

        @if($user->exists && ! $user->is(auth()->user()))
        <form method="POST" action="{{ route('admin.users.destroy',$user) }}" class="mt-4 pt-3" style="border-top:1px solid var(--rcl-border);"
              onsubmit="return confirm('Delete {{ $user->name }}? Their personal details are removed and they are signed out everywhere.')">
            @csrf @method('DELETE')
            <button class="btn btn-rcl-danger"><i class="bi bi-trash"></i> Delete account</button>
        </form>
        @endif
    </div>
</div>

@push('scripts')
<script>
    (function () {
        const sel = document.getElementById('role_id'), row = document.getElementById('team-row');
        const sync = () => row.style.outline = sel.selectedOptions[0]?.dataset.scoped === '1' ? '1px dashed var(--rcl-gold)' : 'none';
        sel.addEventListener('change', sync); sync();
    })();
</script>
@endpush
@endsection
