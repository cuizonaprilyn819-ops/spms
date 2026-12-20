@props(['role' => null])
@php
    $onDashboard = request()->routeIs('dashboard', 'api.dashboard');
    $overview = app(\App\Services\HrIpcrRating::class)->overview($role, $onDashboard);
@endphp
<section id="employee-ratings" class="mb-6 scroll-mt-28 rounded-xl border border-spms-line bg-white p-5" aria-labelledby="employee-rating-heading">
    <div class="flex flex-wrap items-center justify-between gap-3">
        <h2 id="employee-rating-heading" class="text-lg font-bold text-spms-ink">Employee overall ratings</h2>
        @if($overview['period'])
            <form method="get" action="{{ request()->routeIs('dashboard', 'api.dashboard') ? route('dashboard') : route('ratings.index') }}#employee-ratings" class="flex flex-wrap items-center gap-2 text-sm">
                @if($role)<input type="hidden" name="role" value="{{ $role }}">@endif
                <label>Period
                    <select name="rating_period" class="max-w-full rounded-lg border-gray-300 text-sm">
                        @foreach($overview['periods'] as $cycle)
                            <option value="{{ $cycle->id }}" @selected($cycle->is($overview['period']))>{{ $cycle->label }}</option>
                        @endforeach
                    </select>
                </label>
                <button class="rounded-lg bg-spms-navy px-4 py-2 font-semibold text-white">Show ratings</button>
            </form>
        @endif
    </div>
    @if($overview['period'])
        <p class="my-3 text-sm text-slate-600">Pending means no complete approved IPCR score is available for this period. Approved target weights must total at least 100%. Above 100%, the system divides the weighted sum by the total weight.</p>
        <div class="overflow-x-auto">
            <table class="w-full text-left text-sm">
                <thead class="bg-spms-surface"><tr><th class="p-3">Personnel</th><th class="p-3">Office</th>
                    @if($onDashboard)<th>IPCR submission</th><th>Target completion</th>@endif
                    <th class="p-3">Overall IPCR</th><th class="p-3">Adjectival rating</th></tr></thead>
                <tbody>
                @forelse($overview['people'] as $person)
                    @php($score = $overview['scores'][$person->id] ?? null)
                    <tr class="border-t border-slate-100">
                        <th scope="row" class="p-3 font-semibold">{{ $person->name }}</th>
                        <td class="p-3">{{ $person->office_name ?? 'Unassigned' }}</td>
                        @if($onDashboard)
                            @php($progress = $overview['progress']->get($person->id))
                            <td>
                                @forelse($progress['statuses'] ?? [] as $status => $count)
                                    <p>{{ ucfirst($status) }} @if($count > 1) ({{ $count }}) @endif</p>
                                @empty
                                    <span>—</span>
                                @endforelse
                            </td>
                            <td>
                                @if($progress)
                                    @include('planning.progress-bars', ['values' => $progress])
                                @else
                                    <span>—</span>
                                @endif
                            </td>
                        @endif
                        <td class="p-3 font-bold text-spms-navy">{{ $score === null ? 'Pending' : number_format($score, 2) }}</td>
                        <td class="p-3">{{ $score === null ? '—' : \App\Models\Evaluation::finalAdjectivalRating($score) }}</td>
                    </tr>
                @empty
                    <tr><td colspan="{{ $onDashboard ? 6 : 4 }}" class="p-3">No personnel found.</td></tr>
                @endforelse
                </tbody>
            </table>
        </div>
        {{ $overview['people']->links() }}
        @if(request()->routeIs('dashboard', 'api.dashboard'))
            <a class="mt-3 inline-block text-sm font-semibold text-spms-navy underline" href="{{ route('ratings.index', ['rating_period' => $overview['period']->id]) }}">View all ratings</a>
        @endif
    @else
        <p class="mt-3 text-sm">No evaluation period available.</p>
    @endif
</section>
