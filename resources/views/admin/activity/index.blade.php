@extends('layouts.admin')
@section('title','Activity log')
@section('page-title','Activity log')
@section('content')
<form method="GET" class="d-flex gap-2 mb-3 flex-wrap">
    <select name="user" class="form-select" style="max-width:220px;" onchange="this.form.submit()">
        <option value="">Everyone</option>
        @foreach($users as $u)<option value="{{ $u->id }}" @selected($filters['userId'] === $u->id)>{{ $u->name }}</option>@endforeach
    </select>
    <select name="type" class="form-select" style="max-width:200px;" onchange="this.form.submit()">
        <option value="">Anything</option>
        @foreach($types as $t)<option value="{{ $t }}" @selected($filters['type'] === $t)>{{ $t }}</option>@endforeach
    </select>
    <select name="action" class="form-select" style="max-width:200px;" onchange="this.form.submit()">
        <option value="">Any action</option>
        @foreach($actions as $a)<option value="{{ $a }}" @selected($filters['action'] === $a)>{{ str_replace('_',' ',$a) }}</option>@endforeach
    </select>
    @if(array_filter($filters))<a href="{{ route('admin.activity.index') }}" class="btn btn-rcl-secondary">Clear</a>@endif
</form>

<div class="rcl-card">
    <div class="rcl-card-body p-0">
        <table class="rcl-table">
            <thead><tr><th style="width:150px;">When</th><th>Who</th><th>What</th><th>Changes</th><th>From</th></tr></thead>
            <tbody>
            @forelse($logs as $log)
                <tr>
                    <td style="font-size:.76rem;color:var(--rcl-muted);" title="{{ $log->created_at }}">{{ $log->created_at?->format('d M, H:i:s') }}</td>
                    <td style="font-size:.82rem;font-weight:600;">{{ $log->user?->name ?? 'System' }}</td>
                    <td style="font-size:.8rem;">
                        <span class="badge-rcl {{ $log->action === 'deleted' ? 'badge-unpaid' : 'badge-paid' }}" style="font-size:.62rem;">{{ str_replace('_',' ',$log->action) }}</span>
                        {{ $log->summary }}
                    </td>
                    <td style="font-size:.72rem;max-width:380px;">
                        @if($log->changes)
                            @foreach(array_slice($log->changes, 0, 6, true) as $field => $change)
                                <div><code>{{ $field }}</code>:
                                    @if(is_array($change) && array_key_exists('from', $change))
                                        <span style="color:var(--rcl-muted);">{{ Str::limit(is_scalar($change['from']) || $change['from'] === null ? var_export($change['from'], true) : json_encode($change['from']), 40) }}</span>
                                        → {{ Str::limit(is_scalar($change['to']) || $change['to'] === null ? var_export($change['to'], true) : json_encode($change['to']), 40) }}
                                    @else
                                        {{ Str::limit(json_encode($change), 80) }}
                                    @endif
                                </div>
                            @endforeach
                        @endif
                    </td>
                    <td style="font-size:.7rem;color:var(--rcl-muted);">{{ strtoupper($log->channel) }}<br>{{ $log->ip }}</td>
                </tr>
            @empty
                <tr><td colspan="5" style="text-align:center;padding:2rem;color:var(--rcl-muted);">Nothing logged yet.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
</div>
<div class="mt-3">{{ $logs->links() }}</div>
@endsection
