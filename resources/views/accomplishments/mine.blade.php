<x-app-layout>
    <x-slot name="header">
        <h1 class="text-2xl font-bold">My Assigned Targets</h1>
        <p class="mt-1">Review new assignments, record your actual output and upload supporting evidence.</p>
    </x-slot>
    <div class="tracking-page" data-action-plain>
        <form action="{{ route('my-targets.index') }}" method="get" class="tracking-filters">
            <label>Evaluation period
                <select name="period">
                    <option value="all" @selected(!$period)>All periods</option>
                    @foreach($periods as $option)
                        <option value="{{ $option->id }}" @selected($period?->is($option))>{{ $option->label }}</option>
                    @endforeach
                </select>
            </label>
            <label>Search targets<input name="q" type="search" maxlength="120" placeholder="Target or office" value="{{ $search }}"></label>
            <label>Progress
                <select name="status">
                    @foreach($labels as $key => $label)
                        <option value="{{ $key }}" @selected($state === $key)>{{ $key === 'all' ? 'All statuses' : $label }}</option>
                    @endforeach
                </select>
            </label>
            <button class="spms-button spms-button-primary" type="submit">Apply filters</button>
            <a class="tracking-link" href="{{ route('my-targets.index') }}">Reset</a>
        </form>
        <section id="assignments" class="tracking-list" aria-labelledby="my-assignments">
            <div class="tracking-top">
                <div>
                    <h3 id="my-assignments">{{ auth()->user()->office?->name ?? 'My assignments' }} <span>{{ $rows->total() }}</span></h3>
                    <small data-dashboard-refresh data-tracking-refresh>Updates every 15 seconds · Last checked {{ now('Asia/Manila')->format('g:i:s A') }} PHT</small>
                </div>
                <a class="tracking-link" href="{{ route('accomplishments.index', ['period' => $params['period']]) }}">Accomplishment tracking</a>
            </div>
            @forelse($rows as $row)
                <article class="border-t border-slate-200 p-5">
                    <div class="flex flex-wrap items-start justify-between gap-4">
                        <div class="min-w-0 flex-1 basis-72">
                            <div class="flex flex-wrap items-center gap-2 text-xs">
                                <span class="font-bold text-spms-navy">{{ $row['type'] }}</span>
                                <span>{{ $row['period'] }}</span>
                                <span @class(['tracking-late font-semibold' => $row['overdue']])>{{ $row['overdue'] ? 'Overdue · ' : '' }}{{ $row['due'] ? 'Due '.$row['due'] : 'No deadline' }}</span>
                            </div>
                            <h4 class="mt-2 break-words text-base font-bold">{{ $row['title'] }}</h4>
                            <p>{{ $row['indicator'] }}</p>
                            <p><strong>{{ $row['reported'] }} / {{ $row['allocated'] }}</strong> · {{ $labels[$row['state']] }} · {{ count($row['files']) }} MOV {{ count($row['files']) === 1 ? 'file' : 'files' }}</p>
                            <p>{{ $row['review'] }} · {{ $row['approval'] === 'No PCR yet' ? $row['approval'] : 'PCR '.$row['approval'] }}</p>
                            @if($row['delegated'] ?? false)
                                <p>Assigned to your team. Progress and evidence come from their submissions.</p>
                            @elseif($row['action'] === 'Review and accept')
                                <p>Accept the assignment first to enable MOV upload. @if($row['type'] !== 'IPCR')Office heads can then assign available targets to employees.@endif</p>
                            @elseif($row['action'] === 'Correct wording')
                                <p>Only the report wording needs correction. Your original files stay attached.</p>
                            @endif
                        </div>
                        <div class="flex flex-wrap items-center gap-2">
                            @if($row['delegate'] ?? null)
                                <a class="spms-button spms-button-primary" href="{{ $row['delegate'] }}">Assign to employees</a>
                            @endif
                            @if($row['upload'])
                                <a class="spms-button spms-button-primary" href="{{ $row['upload'] }}" aria-label="Upload MOV for {{ $row['title'] }}">Upload MOV</a>
                            @endif
                            @if($row['url'])
                                <a class="spms-button {{ $row['upload'] ? 'spms-button-secondary' : 'spms-button-primary' }}" href="{{ $row['url'] }}">{{ $row['action'] }}</a>
                            @endif
                            @if(!$row['upload'] && !$row['url'] && !empty($row['entries']) && count($row['entries']))
                                <a class="tracking-link" href="{{ route('accomplishments.show', $row['entries']->first()) }}">View progress</a>
                            @endif
                        </div>
                    </div>
                </article>
            @empty
                <div class="tracking-empty">
                    <h3>{{ $search || $state !== 'all' ? 'No matching targets' : 'No targets assigned to you in this period' }}</h3>
                    <p>Check your active office and evaluation period. New assignments appear here once approved.</p>
                    <a class="tracking-link" href="{{ route('my-targets.index', ['period' => 'all']) }}">View all periods</a>
                </div>
            @endforelse
            @if($rows->hasPages())<div class="p-4">{{ $rows->links() }}</div>@endif
        </section>
    </div>
</x-app-layout>
