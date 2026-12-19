@php
    $groups = collect($charts)->pluck('values', 'title');
    $reports = $groups['Performance records'];
    $roles = collect($groups['Employees by role'])->filter()->sortKeys()->sortDesc()->all();
    $cards = [
        ['Personnel', $counts['Employees'], 'people', route('employees.index')],
        ['Offices', $counts['Offices'], 'office', '#office-status'],
        ['PCRs', array_sum($reports), 'document', '#performance-records'],
        ['MOV files', $counts['MOV Files'], 'files', '#mov-sources'],
    ];
    $now = now('Asia/Manila');
    $colors = [
        'Approved' => 1, 'Active' => 1, 'Completed' => 1, 'In progress' => 0, 'Draft' => 4,
        'Inactive' => 4, 'Not started' => 4, 'Submitted' => 0, 'Resubmitted' => 2, 'Returned' => 3,
        'OPCR' => 0, 'DPCR' => 1, 'UPCR' => 2, 'IPCR' => 3,
    ];
@endphp

<div class="admin-overview" data-action-plain>
    <header class="ao-banner">
        @include('admin.campus')
        <div class="ao-intro">
            <p class="ao-kicker">Administrator dashboard</p>
            <h1>Welcome back, {{ auth()->user()->name }}!</h1>
            <p>All SPMS records at a glance</p>
        </div>
        <nav aria-label="Administrator shortcuts">
            <a href="{{ route('employees.index') }}">Manage personnel <span aria-hidden="true">→</span></a>
            <a href="{{ route('evaluation-cycles.index') }}">Evaluation periods <span aria-hidden="true">→</span></a>
        </nav>
    </header>

    <section aria-labelledby="system-totals">
        <div class="ao-heading">
            <h2 id="system-totals">System totals <small>All periods</small></h2>
            <div class="ao-refresh">
                <span @if(PHP_SAPI !== 'cli-server') data-dashboard-refresh @endif role="status">
                    Updated <time datetime="{{ $now->toIso8601String() }}">{{ $now->format('g:i:s A') }} PHT</time>
                </span>
                <a href="{{ route('dashboard', request()->query(), absolute: false) }}" aria-label="Refresh dashboard">
                    <svg aria-hidden="true" viewBox="0 0 24 24"><path d="M21 4v6h-6M3 20v-6h6M4 9a8.5 8.5 0 0 1 14-3l3 4M20 15a8.5 8.5 0 0 1-14 3l-3-4"/></svg>
                    Refresh
                </a>
            </div>
        </div>
        <div class="ao-totals">
            @foreach($cards as [$label, $value, $icon, $url])
                <a class="ao-card ao-{{ $icon }}" href="{{ $url }}">
                    <svg class="ao-icon" aria-hidden="true" viewBox="0 0 24 24">
                        @switch($icon)
                            @case('people')
                                <circle cx="9" cy="8" r="3.5"/><path d="M2 20v-1a5 5 0 0 1 5-5h4a5 5 0 0 1 5 5v1m0-15a3 3 0 0 1 0 6m2 3a5 5 0 0 1 4 5v1"/>
                                @break
                            @case('office')
                                <path d="M2 21h20M4 21V3h11v18m0-13h5v13M8 7h3M8 11h3M8 21v-5h3v5"/>
                                @break
                            @case('document')
                                <path d="M5 21V3h9l5 5v13H5Zm9-18v6h5M9 17v-3m3 3v-6m3 6v-2"/>
                                @break
                            @case('files')
                                <path d="M3 18V6a2 2 0 0 1 2-2h5l2 3h6a2 2 0 0 1 2 2v2M3 19h16l3-8H6L3 19Z"/>
                        @endswitch
                    </svg>
                    <span>{{ $label }}<strong>{{ number_format($value) }}</strong></span>
                    <svg aria-hidden="true" viewBox="0 0 24 24"><path d="M6 18 18 6M6 6h12v12"/></svg>
                </a>
            @endforeach
        </div>
    </section>

    <section aria-labelledby="system-charts" class="ao-grid">
        <h2 id="system-charts" class="sr-only">System distributions</h2>
        <article class="ao-panel" id="performance-records">
            <h3>Performance records</h3>
            <p>Reports by commitment level</p>
            <div class="ao-report">
                @php
                    $total = array_sum($reports);
                    $offset = 0;
                @endphp
                <div class="ao-ring" aria-hidden="true">
                    <svg viewBox="0 0 120 120" fill="none" stroke-width="15">
                        <circle cx="60" cy="60" r="51" stroke="#edf1f7"/>
                        @if($total)
                            @foreach($reports as $value)
                                @php
                                    $share = $value * 100 / $total;
                                @endphp
                                @if($value)
                                    <circle cx="60" cy="60" r="51" pathLength="100" stroke="currentColor"
                                        class="ao-color-{{ $loop->index }}" stroke-dasharray="{{ $share }} 100" stroke-dashoffset="{{ -$offset }}"/>
                                @endif
                                @php
                                    $offset += $share;
                                @endphp
                            @endforeach
                        @endif
                    </svg>
                    <span><strong>{{ number_format($total) }}</strong>Total PCRs</span>
                </div>
                <ul aria-label="{{ number_format($total) }} total PCRs">
                    @foreach($reports as $label => $value)
                        <li>
                            <i aria-hidden="true" class="ao-color-{{ $loop->index }}"></i>
                            <span>{{ $label }}</span>
                            <strong>{{ number_format($value) }}</strong>
                            <span>{{ $total ? number_format(100 * $value / $total, 1).'%' : '—' }}</span>
                        </li>
                    @endforeach
                </ul>
            </div>
        </article>
        <article class="ao-panel">
            <h3>Employees by role</h3>
            <p>Each person counts once per assigned role.</p>
            <ul class="ao-bars">
                @forelse($roles as $role => $value)
                    <li>
                        <span>{{ $role }}</span>
                        <strong>{{ number_format($value) }}</strong>
                        <div aria-hidden="true"><i style="width: {{ 100 * $value / max($roles) }}%"></i></div>
                    </li>
                @empty
                    <li>No roles assigned yet</li>
                @endforelse
            </ul>
        </article>
    </section>

    <div class="ao-heading">
        <h2>Record breakdown</h2>
        <span>{{ number_format($counts['Position Titles']) }} position titles</span>
    </div>
    <div class="ao-breakdown">
        @foreach([
            'Report status' => 'report-status', 'Targets by form' => 'report-targets', 'Accomplishment progress' => 'progress',
            'Offices' => 'office-status', 'Evaluation periods' => 'periods', 'Evaluation ratings' => 'ratings',
            'MOV files by source' => 'mov-sources', 'Report MOV file types' => 'mov-types',
        ] as $title => $id)
            @php
                $values = $groups[$title];
                $total = array_sum($values);
            @endphp
            <article class="ao-panel" id="{{ $id }}">
                <h3>{{ $title }} <strong>{{ number_format($total) }}</strong></h3>
                @if($id === 'office-status')<p>Across all campuses</p>@endif
                @if($total)
                    <div class="ao-stack" aria-hidden="true">
                        @foreach($values as $label => $value)
                            <i class="ao-color-{{ $colors[$label] ?? $loop->index % 6 }}" style="flex: {{ $value }}"></i>
                        @endforeach
                    </div>
                    <ul class="ao-key">
                        @foreach($values as $label => $value)
                            <li>
                                <i aria-hidden="true" class="ao-color-{{ $colors[$label] ?? $loop->index % 6 }}"></i>
                                <span>{{ $label }}</span>
                                <strong>{{ number_format($value) }}</strong>
                                <span>{{ number_format(100 * $value / $total, 1) }}%</span>
                            </li>
                        @endforeach
                    </ul>
                @else
                    <p class="ao-empty">No records yet</p>
                @endif
            </article>
        @endforeach
    </div>
</div>

@hasanyrole('HR|HR Head')
    <x-employee-ratings />
@endhasanyrole
<x-workspace-shortcuts />
@include('planning.dashboard')
