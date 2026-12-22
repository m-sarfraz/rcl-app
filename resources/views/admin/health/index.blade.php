@extends('layouts.admin')
@section('title','Match health')
@section('page-title','Match health')
@section('content')
<form method="GET" class="d-flex gap-2 mb-3 align-items-center flex-wrap">
    <select name="edition" class="form-select" style="max-width:260px;" onchange="this.form.submit()">
        @foreach($editions as $e)<option value="{{ $e->id }}" @selected($editionId === $e->id)>{{ $e->name }}</option>@endforeach
    </select>
    <span style="font-size:.8rem;color:var(--rcl-muted);">
        Matches whose saved scores disagree with their balls, or that were left unfinished.
        Fix them in the app: <b>Score → match → Scorebook mode</b>, then Rebuild / Finalize.
    </span>
</form>

@if($rows->isEmpty())
    <div class="rcl-card"><div class="rcl-card-body" style="text-align:center;padding:2.5rem;">
        <i class="bi bi-check-circle-fill" style="font-size:2rem;color:var(--rcl-primary);"></i>
        <div style="margin-top:.5rem;font-weight:600;">Every match in this edition checks out.</div>
    </div></div>
@else
    <p style="font-size:.85rem;"><b>{{ $rows->count() }}</b> {{ Str::plural('match', $rows->count()) }} need attention.</p>
    @foreach($rows as $row)
        @php $m = $row['match']; @endphp
        <div class="rcl-card mb-2">
            <div class="rcl-card-header" style="display:flex;gap:.6rem;align-items:center;">
                <b>#{{ $m->match_number }}</b>
                <span>{{ $m->homeTeam?->short_code }} v {{ $m->awayTeam?->short_code }}</span>
                <span style="font-size:.75rem;color:var(--rcl-muted);">{{ $m->scheduled_at?->format('d M Y') }} · id {{ $m->id }}</span>
                <span class="badge-rcl {{ $m->status === 'completed' ? 'badge-paid' : ($m->status === 'live' ? 'badge-live' : 'badge-unpaid') }} ms-auto">{{ $m->status }}</span>
                <a href="{{ route('admin.matches.manage', $m) }}" class="btn btn-rcl-secondary" style="font-size:.7rem;padding:.2rem .6rem;">Inspect</a>
            </div>
            <div class="rcl-card-body" style="padding:.75rem 1.25rem;">
                @foreach($row['issues'] as $issue)
                    <div style="font-size:.8rem;padding:.2rem 0;">
                        <i class="bi {{ $issue['level'] === 'error' ? 'bi-x-circle-fill' : 'bi-exclamation-triangle-fill' }}"
                           style="color:{{ $issue['level'] === 'error' ? '#ef4444' : 'var(--rcl-gold)' }};"></i>
                        {{ $issue['message'] }}
                    </div>
                @endforeach
            </div>
        </div>
    @endforeach
@endif
@endsection
