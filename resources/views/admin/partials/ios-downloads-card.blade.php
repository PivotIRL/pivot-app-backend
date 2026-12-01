{{-- iOS Downloads. $iosDownloads comes from AppDownload::dashboardSummary(). A dash means "no data". --}}
@php
    $count = fn ($value) => $value === null ? '—' : number_format($value, floor($value) == $value ? 0 : 2);
    $from = \Illuminate\Support\Carbon::parse($iosDownloads['from']);
    $to = \Illuminate\Support\Carbon::parse($iosDownloads['to']);
    // "24–30 Nov" within one month, "28 Nov – 4 Dec" across two.
    $range = $from->isSameMonth($to)
        ? $from->format('j').'–'.$to->format('j M')
        : $from->format('j M').' – '.$to->format('j M');
@endphp
<div class="card stat-card">
    <div>
        <span style="color: var(--text-muted); font-size: 0.875rem; font-weight: 500;">iOS Downloads</span>
        <div class="stat-value">{{ $count($iosDownloads['total']) }}</div>
        <span style="display: block; color: var(--text-muted); font-size: 0.75rem; font-weight: 600;">
            <span title="{{ $range }}" style="cursor: help;">Last 7 days</span>: {{ $count($iosDownloads['lastSevenDays']) }}
        </span>
        <span style="display: block; color: var(--text-muted); font-size: 0.75rem; font-weight: 600;">
            {{ $iosDownloads['latestDate'] ? 'Latest report: '.\Illuminate\Support\Carbon::parse($iosDownloads['latestDate'])->format('j M Y') : 'No reports yet' }}
        </span>
    </div>
    <div class="stat-icon primary">
        <i class="fa-brands fa-apple"></i>
    </div>
</div>
