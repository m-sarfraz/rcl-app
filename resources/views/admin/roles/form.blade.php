@extends('layouts.admin')
@section('title', $role->exists ? 'Edit role' : 'New role')
@section('page-title', $role->exists ? 'Permissions — '.$role->display_name : 'New role')
@section('content')
<form method="POST" action="{{ $role->exists ? route('admin.roles.update',$role) : route('admin.roles.store') }}" style="max-width:980px;">
    @csrf
    @if($role->exists) @method('PUT') @endif

    <div class="rcl-card mb-3">
        <div class="rcl-card-body">
            <div class="row g-3">
                <div class="col-md-5">
                    <label class="form-label">Role name *</label>
                    <input type="text" name="display_name" class="form-control" maxlength="60" required
                           value="{{ old('display_name', $role->display_name) }}" placeholder="e.g. Cabinet – Finance">
                </div>
                <div class="col-md-7">
                    <label class="form-label">Description</label>
                    <input type="text" name="description" class="form-control" maxlength="255"
                           value="{{ old('description', $role->description) }}" placeholder="What this role is for">
                </div>
                <div class="col-12">
                    <label class="perm-item" style="padding-left:0;">
                        <input type="hidden" name="team_scoped" value="0">
                        <input type="checkbox" name="team_scoped" value="1" {{ old('team_scoped', $role->team_scoped) ? 'checked' : '' }}>
                        <span><b>Own club only</b>
                            <small>Club and player permissions apply only to the club this person is linked to (set on their user account). Used for Captains.</small></span>
                    </label>
                </div>
            </div>
        </div>
    </div>

    <div style="display:flex;align-items:center;gap:.6rem;margin-bottom:.75rem;">
        <strong style="font-size:.9rem;">Permissions</strong>
        <span id="perm-count" style="font-size:.75rem;color:var(--rcl-muted);"></span>
        <button type="button" class="btn btn-rcl-secondary ms-auto" style="font-size:.72rem;padding:.25rem .7rem;" onclick="permAll(true)">Tick all</button>
        <button type="button" class="btn btn-rcl-secondary" style="font-size:.72rem;padding:.25rem .7rem;" onclick="permAll(false)">Clear all</button>
    </div>

    @php $checked = old('permissions', $assigned); @endphp
    <div class="row g-3">
        @foreach($groups as $key => $group)
        <div class="col-lg-6">
            <div class="perm-group" data-group>
                <h6>
                    {{ $group['label'] }}
                    <button type="button" class="ms-auto btn p-0" style="font-size:.68rem;color:var(--rcl-muted);" onclick="permGroup(this)">toggle group</button>
                </h6>
                @foreach($group['items'] as $item)
                <label class="perm-item">
                    <input type="checkbox" name="permissions[]" value="{{ $item['name'] }}" {{ in_array($item['name'], $checked, true) ? 'checked' : '' }}>
                    <span>
                        <b>{{ $item['label'] }} @if($item['scoped'])<i class="bi bi-house-door" title="Limited to own club for “own club only” roles" style="font-size:.7rem;color:var(--rcl-gold);"></i>@endif</b>
                        <small>{{ $item['description'] }}</small>
                        <code>{{ $item['name'] }}</code>
                    </span>
                </label>
                @endforeach
            </div>
        </div>
        @endforeach
    </div>

    <div class="d-flex gap-2 mt-2 mb-4">
        <button type="submit" class="btn btn-rcl-primary">{{ $role->exists ? 'Save permissions' : 'Create role' }}</button>
        <a href="{{ route('admin.roles.index') }}" class="btn btn-rcl-secondary">Cancel</a>
    </div>
</form>

@push('scripts')
<script>
    const boxes = () => document.querySelectorAll('input[name="permissions[]"]');
    function permCount() {
        const all = boxes(), on = [...all].filter(b => b.checked).length;
        document.getElementById('perm-count').textContent = on + ' of ' + all.length + ' ticked';
    }
    function permAll(v) { boxes().forEach(b => b.checked = v); permCount(); }
    function permGroup(btn) {
        const g = btn.closest('[data-group]').querySelectorAll('input[type=checkbox]');
        const any = [...g].some(b => !b.checked);
        g.forEach(b => b.checked = any);
        permCount();
    }
    document.addEventListener('change', e => { if (e.target.name === 'permissions[]') permCount(); });
    permCount();
</script>
@endpush
@endsection
