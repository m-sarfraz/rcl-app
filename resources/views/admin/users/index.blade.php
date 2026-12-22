@extends('layouts.admin')
@section('title','Users')
@section('page-title','Users')
@section('topbar-actions')
<a href="{{ route('admin.users.create') }}" class="topbar-btn"><i class="bi bi-person-plus"></i> New user</a>
@endsection
@section('content')
<form method="GET" class="d-flex gap-2 mb-3 flex-wrap">
    <input type="search" name="q" value="{{ $q }}" class="form-control" style="max-width:280px;" placeholder="Name, email or phone">
    <select name="role" class="form-select" style="max-width:220px;" onchange="this.form.submit()">
        <option value="">All roles</option>
        @foreach($roles as $r)<option value="{{ $r->id }}" @selected($roleId === $r->id)>{{ $r->display_name }}</option>@endforeach
    </select>
    <button class="btn btn-rcl-secondary">Search</button>
</form>

<div class="rcl-card">
    <div class="rcl-card-body p-0">
        <table class="rcl-table">
            <thead><tr><th>Name</th><th>Sign-in</th><th>Role</th><th>Club</th><th>Status</th><th>Last sign-in</th><th></th></tr></thead>
            <tbody>
            @forelse($users as $u)
                <tr style="{{ $u->is_active ? '' : 'opacity:.55;' }}">
                    <td style="font-weight:700;">
                        {{ $u->name }}
                        @if($u->is(auth()->user()))<span class="badge-rcl badge-live" style="font-size:.6rem;">You</span>@endif
                        @if($u->must_change_password)<div style="font-size:.68rem;color:var(--rcl-gold);font-weight:500;">Must change password</div>@endif
                    </td>
                    <td style="font-size:.8rem;">
                        @if($u->phone)<div><i class="bi bi-phone"></i> {{ $u->phone }}</div>@endif
                        @if($u->email)<div><i class="bi bi-envelope"></i> {{ $u->email }}</div>@endif
                        @if($u->google_id)<div style="color:var(--rcl-muted);"><i class="bi bi-google"></i> Google</div>@endif
                    </td>
                    <td><span class="badge-rcl {{ $u->role?->name === 'super_admin' ? 'badge-live' : 'badge-paid' }}">{{ $u->role?->display_name ?? '—' }}</span></td>
                    <td style="font-size:.8rem;">{{ $u->team?->short_code ?? '—' }}</td>
                    <td><span class="badge-rcl {{ $u->is_active ? 'badge-paid' : 'badge-unpaid' }}">{{ $u->is_active ? 'Active' : 'Inactive' }}</span></td>
                    <td style="font-size:.78rem;color:var(--rcl-muted);">{{ $u->last_login_at?->diffForHumans() ?? 'Never' }}</td>
                    <td class="text-end" style="white-space:nowrap;">
                        <a href="{{ route('admin.users.edit',$u) }}" class="btn btn-rcl-secondary" style="font-size:.72rem;padding:.25rem .6rem;">Edit</a>
                        @unless($u->is(auth()->user()))
                        <form method="POST" action="{{ route('admin.users.toggle',$u) }}" class="d-inline">
                            @csrf @method('PATCH')
                            <button class="btn btn-rcl-secondary" style="font-size:.72rem;padding:.25rem .6rem;">{{ $u->is_active ? 'Deactivate' : 'Activate' }}</button>
                        </form>
                        @endunless
                    </td>
                </tr>
            @empty
                <tr><td colspan="7" style="text-align:center;padding:2rem;color:var(--rcl-muted);">No users found.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
</div>
<div class="mt-3">{{ $users->links() }}</div>
@endsection
