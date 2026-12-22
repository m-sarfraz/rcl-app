@extends('layouts.admin')
@section('title','Roles & Permissions')
@section('page-title','Roles & Permissions')
@section('topbar-actions')
<a href="{{ route('admin.roles.create') }}" class="topbar-btn"><i class="bi bi-plus-lg"></i> New role</a>
<a href="{{ route('admin.users.index') }}" class="topbar-btn"><i class="bi bi-people"></i> Users</a>
@endsection
@section('content')
<p style="color:var(--rcl-muted);font-size:.85rem;max-width:760px;">
    Tick what each role may do. The app shows people only the buttons their role allows, and the server checks the same
    permissions on every change — so unticking takes effect straight away, with no need to sign out.
</p>
<div class="row g-3">
    @foreach($roles as $role)
    <div class="col-md-6 col-xl-4">
        <div class="rcl-card h-100">
            <div class="rcl-card-header" style="display:flex;align-items:center;gap:.5rem;">
                <span style="font-weight:700;">{{ $role->display_name }}</span>
                @if($role->name === 'super_admin')<span class="badge-rcl badge-live" style="font-size:.62rem;">Everything</span>@endif
                @if($role->is_default)<span class="badge-rcl badge-paid" style="font-size:.62rem;">New sign-ups</span>@endif
                @if($role->team_scoped)<span class="badge-rcl badge-unpaid" style="font-size:.62rem;">Own club only</span>@endif
            </div>
            <div class="rcl-card-body">
                <div style="font-size:.8rem;color:var(--rcl-muted);min-height:2.4em;">{{ $role->description ?: 'No description.' }}</div>
                <div style="display:flex;gap:1rem;font-size:.75rem;color:var(--rcl-muted);margin:.6rem 0;">
                    <span><i class="bi bi-people"></i> {{ $role->users_count }} {{ Str::plural('user', $role->users_count) }}</span>
                    <span><i class="bi bi-check2-square"></i>
                        {{ $role->name === 'super_admin' ? $total : $role->permissions_count }} / {{ $total }} permissions</span>
                </div>
                <div class="d-flex gap-1">
                    @unless($role->is_locked)
                        <a href="{{ route('admin.roles.edit',$role) }}" class="btn btn-rcl-secondary" style="font-size:.75rem;padding:.3rem .8rem;"><i class="bi bi-sliders"></i> Permissions</a>
                    @else
                        <span style="font-size:.72rem;color:var(--rcl-muted);"><i class="bi bi-lock-fill"></i> Fixed role</span>
                    @endunless
                    <a href="{{ route('admin.users.index', ['role' => $role->id]) }}" class="btn btn-rcl-secondary" style="font-size:.75rem;padding:.3rem .8rem;">Members</a>
                    @unless($role->is_system)
                        <form method="POST" action="{{ route('admin.roles.destroy',$role) }}" onsubmit="return confirm('Delete {{ $role->display_name }}? Its members become Fans.')">
                            @csrf @method('DELETE')
                            <button class="btn btn-rcl-danger" style="font-size:.75rem;padding:.3rem .8rem;">Delete</button>
                        </form>
                    @endunless
                </div>
            </div>
        </div>
    </div>
    @endforeach
</div>
@endsection
