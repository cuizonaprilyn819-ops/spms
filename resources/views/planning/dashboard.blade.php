@php
    $rows = $monitor['rows'];
    $levels = $monitor['levels'];
    $period = $monitor['period'];
    $documents = $monitor['documents'];
    $fmt = fn ($v) => $v === null ? '—' : rtrim(rtrim(number_format((float) $v, 2, '.', ''), '0'), '.');
    $level = is_string(request('level')) && $levels->has(request('level')) ? request('level') : '';
    $filtered = $level ? $rows->where('label', $level) : $rows;
    $states = $filtered->countBy('state');
    $status = is_string(request('stage')) && $states->has(request('stage')) ? request('stage') : '';
    $filtered = $status ? $filtered->where('state', $status) : $filtered;
    $link = fn ($level = '', $status = '', $page = 1) => route('dashboard', array_filter([
        'level' => $level, 'stage' => $status, 'targets_page' => $page > 1 ? $page : null,
        'rating_period' => request()->integer('rating_period'),
    ])).'#progress-details';
    $pages = max(1, (int) ceil($filtered->count() / 10));
    $page = max(1, min(request()->integer('targets_page', 1), $pages));
@endphp
@if($period && ($levels->isNotEmpty() || $documents->isNotEmpty()))
<section class="pcr-monitor" data-action-plain aria-labelledby="monitor-title">
    <div class="pcr-heading">
        <div>
            <h2 id="monitor-title">Commitment progress</h2>
            <p>{{ $period->label }} · Checks for updates every 15 seconds</p>
        </div>
        <a href="{{ route('accomplishments.index', ['period' => $period->id]) }}">Track accomplishments →</a>
    </div>
    @if($documents->isNotEmpty())
        @php
            $total = $documents->sum('drafts_count');
            $remaining = $documents->sum('remaining_count');
            $assigned = $total - $remaining;
        @endphp
        <div class="pcr-assignment">
            <div>
                <h3>Shared OPCR assignments</h3>
                <p>{{ $assigned }} of {{ $total }} assigned · {{ $remaining }} remaining</p>
            </div>
            <div class="pcr-assignment-bar">
                @if($total)
                    <span class="pcr-track" aria-hidden="true"><i style="width: {{ 100 * $assigned / $total }}%"></i></span>
                    <strong>{{ $fmt(100 * $assigned / $total) }}%</strong>
                @else
                    <span>Awaiting target analysis</span>
                @endif
            </div>
            <a href="{{ route('target-documents.index') }}">Open documents →</a>
        </div>
    @endif
    @if($levels->isNotEmpty())
        <div class="pcr-levels">
            @foreach($levels as $label => $summary)
                <a href="{{ $link($label) }}" @if($level === $label) aria-current="true" @endif>
                    <h3>{{ $label }} <span>{{ $summary['count'] }} {{ Str::plural('target', $summary['count']) }}</span></h3>
                    @include('planning.progress-bars', ['values' => $summary])
                    <p>{{ $summary['measured'] }} measurable · {{ $summary['states']->get('Completed', 0) + $summary['states']->get('Exceeded', 0) }} met or exceeded</p>
                </a>
            @endforeach
        </div>
        <p>Select a level to filter the table. Each measurable target counts equally, up to 100% in its level average. Only reviewer-confirmed work counts as validated.</p>
        <div class="pcr-details" id="progress-details">
            <div class="pcr-heading">
                <h3>{{ $level ?: 'All levels' }} · Target details</h3>
                @if($level || $status)<a href="{{ $link() }}">Clear filters</a>@endif
            </div>
            @if(!$level && $levels->count() > 1)
                <p>One assignment can appear at several levels. Each row shows that level’s share.</p>
            @endif
            <nav class="pcr-filters" aria-label="Filter by reported progress">
                <a href="{{ $link($level) }}" @if(!$status) aria-current="true" @endif>All {{ $states->sum() }}</a>
                @foreach($states as $state => $count)
                    <a href="{{ $link($level, $state) }}" @if($status === $state) aria-current="true" @endif>{{ $state }} {{ $count }}</a>
                @endforeach
            </nav>
            <div class="pcr-list">
                <table>
                    <thead><tr><th>Target &amp; responsibility</th><th>Committed</th><th>Reported</th><th>Validated</th><th>Progress toward target</th></tr></thead>
                    <tbody>
                    @foreach($filtered->forPage($page, 10) as $row)
                        @php
                            $plan = $row['plan'];
                            $target = $row['target'];
                            $progress = $row['progress'];
                        @endphp
                        <tr>
                            <th scope="row">
                                <a href="{{ route('planning.show', $plan) }}#{{ $plan->state === 'approved' ? 'target-'.$target->id : 'planning-history' }}">{{ $target->target }}</a>
                                <small>{{ $row['label'] }} · {{ $plan->person ?? $plan->responsibility }}</small>
                                @if($plan->state !== 'approved')<small>Last approved revision · amendment pending</small>@endif
                                @if($progress['unallocated'] > 0)<small>{{ $fmt($progress['unallocated']) }} unallocated</small>@endif
                            </th>
                            <td>{{ $fmt($target->quantity) }} {{ $target->measurement === 'rate' ? '%' : $target->unit }}</td>
                            <td>{{ $fmt($progress['reported']) }}</td><td>{{ $fmt($progress['validated']) }}</td>
                            <td>
                                <span class="pcr-state">{{ $row['state'] }}</span>
                                @if($row['measured'])@include('planning.progress-bars', ['values' => $row])@endif
                            </td>
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            </div>
            @if($pages > 1)
                <nav class="pcr-filters" aria-label="Target pages">
                    @if($page > 1)<a href="{{ $link($level, $status, $page - 1) }}">← Previous</a>@endif
                    <span>Page {{ $page }} of {{ $pages }}</span>
                    @if($page < $pages)<a href="{{ $link($level, $status, $page + 1) }}">Next →</a>@endif
                </nav>
            @endif
        </div>
        <section class="pcr-recent" aria-labelledby="pcr-recent-title">
            <div class="pcr-heading">
                <h3 id="pcr-recent-title">Recent activity</h3>
                <a href="{{ route('planning.index') }}">Open planning →</a>
            </div>
            <ol>
                @forelse($monitor['activity'] as $event)
                    <li>
                        <time datetime="{{ $event['time']->toIso8601String() }}">{{ $event['time']->format('M j, g:i A') }} PHT</time>
                        <div><strong>{{ $event['action'] }}</strong> · {{ $event['actor'] }}
                            <small>{{ $event['label'] }} · {{ $event['plan']->person ?? $event['plan']->responsibility }}@if($event['target']) · {{ $event['target'] }}@endif</small>
                        </div>
                        <a href="{{ route('planning.show', $event['plan']) }}#planning-history">History →</a>
                    </li>
                @empty
                    <li>No activity recorded for these commitments yet.</li>
                @endforelse
            </ol>
        </section>
    @endif
</section>
@endif
