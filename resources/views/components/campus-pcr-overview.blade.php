@props(['report'])

@php
    $overview = app(\App\Services\CampusPcrOverview::class);
    $canPrepare = $overview->canPrepare($report, auth()->user());
    $canView = $report->office?->organization_scope !== 'university'
        && ($canPrepare || auth()->user()->hasRole('Administrator'));
    $rollup = $overview->saved($report);
@endphp

@if ($canView || !empty($rollup['rows']))
    <section class="mt-6 space-y-4 rounded-lg border border-gray-200 bg-white p-5" aria-labelledby="campus-targets-heading">
        <h3 id="campus-targets-heading" class="text-lg font-bold text-spms-ink">Campus targets from child reports</h3>
        @if ($canView)
            @php($sources = $overview->sources($report))
            @if ($sources->isEmpty())
                <p class="text-sm text-gray-600">Approved DPCRs and UPCRs that report directly to the campus will appear here.</p>
            @else
                <ul class="space-y-1 text-sm">
                    @foreach ($sources as $child)
                        @php($type = $child instanceof \App\Models\Dpcr ? 'dpcr' : 'upcr')
                        <li><a class="text-blue-700 underline" href="{{ route($type.'s.show', $child) }}">{{ strtoupper($type) }} · {{ $child->title }}</a></li>
                    @endforeach
                </ul>
            @endif
            @if ($canPrepare && $report->evaluationCycle?->isOpen())
                <form method="post" action="{{ route('opcrs.campus-wording', $report) }}">
                    @csrf
                    <x-primary-button :disabled="$sources->isEmpty()">Generate campus target wording with AI</x-primary-button>
                </form>
            @endif
            @error('campus_wording')<p class="text-sm text-red-700" role="alert">{{ $message }}</p>@enderror
        @endif
        @if (!empty($rollup['rows']))
            <p class="whitespace-pre-line text-sm text-gray-700">{{ $rollup['summary'] }}</p>
            <dl class="divide-y divide-gray-200">
                @foreach ($rollup['rows'] as $target)
                    <div class="py-3">
                        <dt class="font-semibold text-spms-ink">{{ $target['title'] }}</dt>
                        <dd class="mt-1 whitespace-pre-line text-sm text-gray-700">{{ $target['indicator'] }}</dd>
                    </div>
                @endforeach
            </dl>
        @endif
    </section>
@endif

@if ($canView)
    <section class="mt-6 rounded-lg border border-gray-200 bg-white p-5" aria-labelledby="campus-progress-heading">
        <h3 id="campus-progress-heading" class="text-lg font-bold text-spms-ink">Campus PCR progress</h3>
        @if ($report->commitmentPlan)
            <p class="mt-1 text-sm text-gray-600">Commitment approval status for this evaluation period.</p>
        @endif
        <div class="mt-3 overflow-x-auto">
            <table class="w-full text-left text-sm">
                <thead><tr class="border-b border-gray-200">
                    <th class="p-2" scope="col">Report</th>
                    <th class="p-2" scope="col">Draft</th>
                    <th class="p-2" scope="col">Awaiting review</th>
                    <th class="p-2" scope="col">Returned</th>
                    <th class="p-2" scope="col">Approved</th>
                </tr></thead>
                <tbody>
                    @foreach (array_reverse($overview->progress($report), true) as $level => $counts)
                        <tr class="border-b border-gray-100">
                            <th class="p-2" scope="row">{{ $level }}</th>
                            @foreach ($counts as $count)<td class="p-2 tabular-nums">{{ $count }}</td>@endforeach
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        <a class="mt-3 inline-block text-sm text-blue-700 underline" href="{{ route('dashboard') }}">View office and employee progress</a>
    </section>
@endif
