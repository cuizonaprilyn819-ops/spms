<x-app-layout>
    <x-slot name="header">
        <div class="flex flex-wrap items-center justify-between gap-4">
            <div>
                <h2 class="text-2xl font-bold">Accomplishment Tracking</h2>
                <p class="mt-1">Follow reported progress, supporting evidence and final reviews.</p>
            </div>
            <a href="{{ route('accomplishments.pdf', $params) }}" data-no-spa class="spms-button bg-white text-spms-navy">
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path d="M12 3v12m-5-5 5 5 5-5M4 15v5h16v-5"/></svg>
                Generate Accomplishment Report
            </a>
        </div>
    </x-slot>
    <div class="tracking-page" data-action-plain>
        <form action="{{ route('accomplishments.index') }}" method="get" class="tracking-filters" data-no-spa>
            <label>Evaluation period
                <select name="period">
                    <option value="all" @selected(!$period)>All periods</option>
                    @foreach($periods as $option)
                        <option value="{{ $option->id }}" @selected($period?->is($option))>{{ $option->label }}</option>
                    @endforeach
                </select>
            </label>
            <label>Search
                <input name="q" type="search" maxlength="120" placeholder="Name, office or target" value="{{ $search }}">
            </label>
            <input type="hidden" name="status" value="{{ $state }}">
            <button type="submit" class="spms-button spms-button-primary">Apply filters</button>
            <a href="{{ route('accomplishments.index') }}" class="tracking-link">Reset</a>
        </form>

        <section aria-label="Progress overview" class="tracking-overview">
            @php($total = $counts['all'])
            <div class="tracking-chart">
                <div class="tracking-ring">
                    <svg viewBox="0 0 120 120" aria-hidden="true">
                        <circle cx="60" cy="60" r="50" fill="none" stroke="#e6edf6" stroke-width="15"/>
                        @php($offset = 0)
                        @foreach(\App\Services\AccomplishmentTracking::STATES as $key => $label)
                            @if($counts[$key])
                                @php($portion = $counts[$key] * 100 / $total)
                                <circle cx="60" cy="60" r="50" pathLength="100" fill="none" class="tracking-{{ $key }}"
                                    stroke="currentColor" stroke-width="15" stroke-dasharray="{{ $portion }} {{ 100 - $portion }}"
                                    stroke-dashoffset="{{ -$offset }}" transform="rotate(-90 60 60)"/>
                                @php($offset += $portion)
                            @endif
                        @endforeach
                    </svg>
                    <div><strong>{{ $total ? round(100 * ($counts['completed'] + $counts['exceeded']) / $total) .'%' : '—' }}</strong>Met target</div>
                </div>
                <div>
                    <h3>Reported progress</h3>
                    <p>{{ $counts['completed'] + $counts['exceeded'] }} of {{ $total }} assignments met or exceeded their target.</p>
                    <span data-dashboard-refresh data-tracking-refresh>Updates every 15 seconds<br>Last checked {{ now('Asia/Manila')->format('g:i:s A') }}</span>
                </div>
            </div>
            <nav aria-label="Filter by progress" class="tracking-counts">
                @foreach(\Illuminate\Support\Arr::except($labels, 'rated') as $key => $label)
                    <a href="{{ route('accomplishments.index', [...$params, 'status' => $key]) }}#assignments"
                       @if($state === $key) aria-current="true" @endif class="tracking-stat tracking-{{ $key }}">
                        <span><i></i>{{ $label }}</span><strong>{{ $counts[$key] }}</strong>
                    </a>
                @endforeach
            </nav>
        </section>

        <section id="assignments" class="tracking-list">
            <div class="tracking-top">
                <div>
                    <h3>{{ $state === 'all' ? 'Assigned targets' : $labels[$state] }} <span>{{ $rows->total() }}</span></h3>
                    <p>Each assignment counts once. Overdue includes unfinished work past its deadline.</p>
                </div>
                @if($counts['rated'] && $state !== 'rated')
                    <a class="tracking-link" href="{{ route('accomplishments.index', [...$params, 'status' => 'rated']) }}#assignments">My rated targets ({{ $counts['rated'] }})</a>
                @endif
                @if($state !== 'all')
                    <a class="tracking-link" href="{{ route('accomplishments.index', [...$params, 'status' => 'all']) }}">Show all statuses</a>
                @endif
            </div>
            @if($errors->any())<p role="alert" class="spms-alert" data-tone="danger">{{ $errors->first() }}</p>@endif
            <div class="tracking-columns tracking-head" aria-hidden="true">
                <span>Personnel &amp; office</span><span>Target &amp; deadline</span><span>Reported / allocated</span><span>Evidence &amp; review</span><span>Details</span>
            </div>
            @forelse($rows as $row)
                <article class="tracking-entry">
                    <div class="tracking-columns">
                        <div><strong>{{ $row['person'] }}</strong><p>{{ $row['office'] }}</p>
                            <small>{{ $row['type'] }} @if(!$period) · {{ $row['period'] }} @endif</small>
                        </div>
                        <div><strong>{{ $row['title'] }}</strong>
                            <p @class(['tracking-late' => $row['overdue']])>{{ $row['overdue'] ? 'Overdue · ' : '' }}{{ $row['due'] ? 'Due '.$row['due'] : 'No deadline' }}</p>
                            @if($row['details'])<p class="line-clamp-2">{{ $row['details'] }}</p>@endif
                        </div>
                        <div class="tracking-{{ $row['state'] }}">
                            <div class="tracking-volume"><strong>{{ $row['reported'] }} / {{ $row['allocated'] }}</strong></div>
                            @if($row['percent'] !== null)
                                <div class="tracking-meter"><span style="width: {{ min(100,max(0,$row['percent'])) }}%"></span></div>
                            @endif
                            <b>{{ $row['progress'] }} · {{ $labels[$row['state']] }}</b>
                        </div>
                        <div>
                            <strong>{{ count($row['files']) }} MOV {{ count($row['files']) === 1 ? 'file' : 'files' }}</strong>
                            @if($row['files'])<p>AI · {{ $row['ai']['label'] }}</p>@endif
                            <p>{{ $row['review'] }}</p>
                            <p>PCR · {{ $row['approval'] }} @if($row['score'] !== null) · Rating {{ $row['score'] }} @endif</p>
                        </div>
                        <details class="tracking-detail" data-tracking-key="{{ $row['key'] }}">
                            <summary aria-label="View details for {{ $row['title'] }} assigned to {{ $row['person'] }}">View details</summary>
                            <div class="tracking-body">
                                <div>
                                    <h4>Assignment · {{ $row['type'] }}</h4>
                                    <p>{{ $row['period'] }}</p>
                                    <p>{{ $row['indicator'] }}</p>
                                    @if($row['validated'] !== null)<p><strong>Validated</strong> {{ $row['confirmed'] }}</p>@endif
                                    @if($row['details'])<p class="whitespace-pre-line">{{ $row['details'] }}</p>@endif
                                    <div class="tracking-links">
                                        @if($row['url'])<a href="{{ $row['url'] }}">{{ $row['action'] }}</a>@endif
                                        @if($row['upload'])<a href="{{ $row['upload'] }}">Upload MOV</a>@endif
                                        @foreach($row['entries'] as $entry)
                                            <a href="{{ route('accomplishments.show', $entry) }}">View {{ $entry->completion_percentage }}% · {{ $entry->submittedBy?->name }}</a>
                                            @if($row['editable'] && $entry->submitted_by === auth()->id())
                                                <a href="{{ route('accomplishments.edit', $entry) }}">Edit progress</a>
                                            @endif
                                        @endforeach
                                    </div>
                                </div>
                                <div>
                                    <h4>Supporting evidence</h4>
                                    @forelse($row['files'] as $file)
                                        <p><a data-no-spa href="{{ $file['url'] }}">{{ $file['name'] }}</a> · {{ $file['date']?->format('M j, Y') }}</p>
                                    @empty
                                        <p>No MOV attached yet.</p>
                                    @endforelse
                                    @if($row['files'])
                                        <h4 class="mt-3">Latest AI review · {{ $row['ai']['label'] }}</h4>
                                        <p class="whitespace-pre-line">{{ $row['ai']['summary'] }}</p>
                                        <small>AI findings are advisory. The reviewer confirms the evidence and rating.</small>
                                    @endif
                                </div>
                            </div>
                        </details>
                    </div>
                </article>
            @empty
                <div class="tracking-empty">
                    <h3>{{ $search || $state !== 'all' ? 'No matching assignments' : 'No assignments for this period yet' }}</h3>
                    <p>Approved commitments, office assignments and earlier PCR targets appear here automatically.</p>
                    <a class="tracking-link" href="{{ route('accomplishments.index', ['period' => 'all']) }}">View all periods</a>
                </div>
            @endforelse
            @if($rows->hasPages())<div class="p-4">{{ $rows->links() }}</div>@endif
        </section>
    </div>
</x-app-layout>
