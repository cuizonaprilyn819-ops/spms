<x-app-layout>
    @if($reviewQueue->isNotEmpty())
    <section class="mx-auto max-w-7xl space-y-3 px-4 py-6"><h2 class="text-lg font-bold">Approved UPCRs and DPCRs for Planning Officer review</h2>
    @foreach($reviewQueue as $item)<a class="block rounded-lg border bg-white p-4" href="{{ route($item['type'].'s.show', $item['report']) }}">{{ strtoupper($item['type']) }}: {{ $item['report']->title }} — {{ $item['report']->preparedBy?->name }}</a>@endforeach
    </section>
    @endif

    <x-slot name="header">
        <div>
            <h2 class="text-xl font-bold leading-tight text-spms-ink">My Reports</h2>
            <p class="mt-1 text-sm text-gray-500">Prepare a form, generate a report or find a finished copy.</p>
        </div>
    </x-slot>

    <div class="py-8">
        <div class="mx-auto max-w-7xl px-4 sm:px-6 lg:px-8">
            <nav class="spms-page-tabs" data-workspace-tabs data-workspace-default="{{ $selectedType ? '#finished-report-forms' : '#current-report-forms' }}" aria-label="Report sections"><a href="#current-report-forms">Current PCRs</a><a href="#historical-report-forms">Historical &amp; related PCRs</a><a href="#finished-report-forms">Finished reports</a><a href="#report-generation-history">Generation history</a></nav>
            <section id="historical-report-forms" class="mb-10" aria-labelledby="historical-pcr-heading">
                @include('historical-pcrs.period-copies')
                <div class="flex flex-wrap items-end justify-between gap-3"><div><h3 id="historical-pcr-heading" class="text-lg font-bold text-spms-ink">Historical PCRs · Uploaded PDFs</h3><p class="mt-1 text-sm text-slate-500">Original documents and reviewed transcriptions from previous periods.</p></div><a class="inline-flex rounded-lg border bg-white px-4 py-2 text-sm font-semibold text-spms-navy" href="{{ route('historical-pcrs.index') }}">View historical PCRs</a></div>
                @include('historical-pcrs.cards', ['items' => $historicalPcrs->take(4)])
            </section>
            <div id="current-report-forms">
            <x-target-deadlines />
            <section class="mb-6" aria-labelledby="generate-heading">
                <h3 id="generate-heading" class="text-lg font-bold">Generate a report</h3>
                <p class="mt-1 text-sm text-slate-500">Choose Draft for all assigned targets, or Final for rated targets after review and any required approval. Open the report name to check progress.</p>
                <div class="spms-report-options" data-action-plain>
                    @foreach($generationTypes as $type => $title)
                        @php
                            [$level, $icon] = match($type) {
                                'opcr' => ['Office', 'offices'], 'dpcr' => ['Division', 'planning'],
                                'upcr' => ['Unit', 'employees'], 'ipcr' => ['Individual', 'movs'],
                            };
                        @endphp
                        <div>
                        <a href="{{ route('reports.show', $type) }}" class="spms-report-option" data-report="{{ $type }}">
                            <x-workspace-icon :section="$icon" />
                            <span><small>{{ $level }}</small><strong>Generate {{ strtoupper($type) }}</strong></span>
                            <span aria-hidden="true">→</span>
                        </a>
                        <div class="mt-2 flex flex-wrap gap-2">
                            <a class="spms-button spms-button-secondary" href="{{ route('reports.show', ['type' => $type, 'mode' => 'draft']) }}">Draft {{ strtoupper($type) }}</a>
                            <a class="spms-button spms-button-primary" href="{{ route('reports.show', ['type' => $type, 'mode' => 'final']) }}">Final {{ strtoupper($type) }}</a>
                        </div>
                        </div>
                    @endforeach
                </div>
            </section>
            @if($ratedReports !== null)
                @include('reports.partials.approved-ratings')
            @endif
            @if($myReportTypes)
            <section class="mb-10" aria-labelledby="my-report-forms-heading">
                <h3 id="my-report-forms-heading" class="text-lg font-bold text-spms-ink">My report forms</h3>
                <p class="mt-1 text-sm text-slate-500">Open an existing form{{ Auth::user()->office_id ? ' or prepare a new one for your role' : ' to review its details' }}.</p>
                <div class="mt-4 grid gap-4 {{ count($myReportTypes) > 1 ? 'lg:grid-cols-2' : '' }}">
                    @foreach ($myReportTypes as $type => $label)
                        @php($linkedPlans = $type === 'upcr' ? $officePlans : collect())
                        <div class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
                            <div class="flex flex-wrap items-start justify-between gap-3">
                                <div>
                                    @php($formCount = $myReports[$type]->total() + $linkedPlans->count())
                                    <h4 class="text-base font-bold text-spms-ink">{{ strtoupper($type) }} <span class="spms-form-count">{{ number_format($formCount) }} {{ Str::plural('form', $formCount) }}</span></h4>
                                    <p class="mt-1 text-sm text-slate-500">{{ $label }}</p>
                                </div>
                                @if($linkedPlans->isNotEmpty())
                                    <a href="{{ route('planning.show', $linkedPlans->first()->commitmentPlan) }}" class="spms-button spms-button-primary">Open office plan</a>
                                @elseif(Auth::user()->office_id)
                                    <a href="{{ route($type.'s.create') }}" class="rounded-lg bg-spms-navy px-4 py-2 text-sm font-semibold text-white hover:bg-spms-navy-hover">Prepare {{ strtoupper($type) }}</a>
                                @endif
                            </div>
                            <div class="mt-4 divide-y divide-slate-100 border-t border-slate-100">
                                @foreach ($linkedPlans as $source)
                                    <a href="{{ route('planning.show', $source->commitmentPlan) }}" class="flex items-center justify-between gap-3 py-3 text-sm text-spms-navy">
                                        <span>UPCR · {{ $source->commitmentPlan->cycle->label }}<small class="block">Uses your office’s existing division-level commitments.</small></span>
                                        <span class="spms-badge">{{ ucfirst($source->status) }}</span>
                                    </a>
                                @endforeach
                                @foreach ($myReports[$type] as $report)
                                    <a href="{{ route($type.'s.show', $report) }}" class="flex items-center justify-between gap-3 py-3 text-sm hover:text-spms-navy">
                                        <span class="min-w-0 truncate font-semibold text-spms-ink">{{ $report->title }}</span>
                                        <span class="spms-badge shrink-0 rounded-full bg-slate-100 px-2.5 py-1 text-xs font-semibold capitalize text-slate-600" data-tone="{{ match($report->status) { 'approved', 'finalized' => 'success', 'returned' => 'warning', 'submitted', 'resubmitted' => 'info', default => 'neutral' } }}">{{ $report->status }}</span>
                                    </a>
                                @endforeach
                                @if (!$formCount)
                                    <p class="py-4 text-sm text-slate-500">No {{ strtoupper($type) }} forms yet.</p>
                                @endif
                            </div>
                            @if ($myReports[$type]->hasPages())
                                <div class="mt-3">{{ $myReports[$type]->links() }}</div>
                            @endif
                        </div>
                    @endforeach
                </div>
            </section>
            @endif
            </div>
            <section id="report-generation-history" class="mb-10" aria-labelledby="generation-history-heading">
                <h3 id="generation-history-heading" class="text-lg font-bold text-spms-ink">Generation history / Audit log</h3>
                <p class="mt-1 text-sm text-slate-500">Your report generations, with a saved snapshot of the content at generation time.</p>
                <ul class="mt-4 divide-y divide-slate-200 rounded-lg bg-white p-4">
                    @forelse($generationHistory as $generation)
                        <li class="py-3 text-sm">#{{ $generation->id }} | {{ strtoupper($generation->report_type) }} | {{ ucfirst($generation->format) }} | {{ $generation->created_at->format('M d, Y h:i:s A') }} | Generated by {{ Auth::user()->name }} | {{ count($generation->record_ids) }} record(s)</li>
                    @empty
                        <li class="text-sm text-slate-500">No reports generated yet.</li>
                    @endforelse
                </ul>
                <div class="mt-3">{{ $generationHistory->withQueryString()->links() }}</div>
            </section>
            <section id="finished-report-forms" aria-labelledby="finished-reports-heading">
                <div class="flex flex-wrap items-end justify-between gap-3">
                    <div>
                        <h3 id="finished-reports-heading" class="text-lg font-bold text-spms-ink">Finished reports</h3>
                        <p class="mt-1 text-sm text-slate-500">Approved reports and finalized campus OPCRs appear here automatically.</p>
                    </div>
                    <span class="rounded-full bg-spms-tint px-3 py-1 text-xs font-semibold text-spms-navy">{{ number_format(array_sum($finishedCounts)) }} finished</span>
                </div>

                <div class="mt-4 flex flex-wrap gap-2" aria-label="Filter finished reports">
                    <a href="{{ route('reports.index') }}#finished-report-forms" class="rounded-full px-4 py-2 text-xs font-semibold {{ $selectedType === null ? 'bg-spms-navy text-white' : 'bg-white text-spms-navy ring-1 ring-slate-200 hover:bg-spms-tint' }}">All</a>
                    @foreach($reports as $type => $title)
                        <a href="{{ route('reports.index', ['type' => $type]) }}" class="rounded-full px-4 py-2 text-xs font-semibold {{ $selectedType === $type ? 'bg-spms-navy text-white' : 'bg-white text-spms-navy ring-1 ring-slate-200 hover:bg-spms-tint' }}">{{ strtoupper($type) }} <span class="opacity-70">{{ number_format($finishedCounts[$type]) }}</span></a>
                    @endforeach
                </div>

                <div class="mt-4 overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-sm">
                    <div class="overflow-x-auto">
                        <table class="min-w-full divide-y divide-slate-100">
                            <thead class="bg-spms-tint text-left text-xs font-semibold uppercase tracking-wide text-slate-500">
                                <tr>
                                    <th class="px-5 py-3">Report</th>
                                    <th class="px-5 py-3">Prepared by</th>
                                    <th class="px-5 py-3">Approved by</th>
                                    <th class="px-5 py-3">Finished</th>
                                    <th class="px-5 py-3 text-right">Actions</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-slate-100">
                                @forelse($finishedReports as $item)
                                    <tr class="hover:bg-slate-50/70">
                                        <td class="min-w-56 px-5 py-4">
                                            <span class="text-xs font-bold uppercase text-[#3979a8]">{{ strtoupper($item['type']) }}</span>
                                            <p class="mt-1 text-sm font-semibold text-spms-ink">{{ $item['title'] }}</p>
                                        </td>
                                        <td class="px-5 py-4 text-sm text-slate-600">{{ $item['prepared_by'] }}</td>
                                        <td class="px-5 py-4 text-sm text-slate-600">{{ $item['approved_by'] }}</td>
                                        <td class="whitespace-nowrap px-5 py-4 text-sm text-slate-600">{{ $item['approved_at']?->format('M d, Y') ?? '—' }}</td>
                                        <td class="whitespace-nowrap px-5 py-4 text-right text-xs font-semibold">
                                            <a class="text-spms-navy hover:underline" href="{{ route('reports.finished', [$item['type'], $item['id']]) }}">View</a>
                                            <a class="ml-3 text-spms-navy hover:underline" href="{{ route('reports.finished.pdf', [$item['type'], $item['id']]) }}">PDF</a>
                                            <a class="ml-3 text-spms-navy hover:underline" href="{{ route('reports.finished.excel', [$item['type'], $item['id']]) }}">Excel</a>
                                        </td>
                                    </tr>
                                @empty
                                    <tr><td colspan="5" class="px-5 py-12 text-center text-sm text-slate-500">No finished reports yet. Completed reports will appear here.</td></tr>
                                @endforelse
                            </tbody>
                        </table>
                    </div>
                </div>
                @if($selectedType)
                    <div class="mt-4">{{ $finishedReports->links() }}</div>
                @endif
            </section>

        </div>
    </div>
</x-app-layout>
