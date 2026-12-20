<section class="mb-6" aria-labelledby="closed-period-heading">
    <h3 id="closed-period-heading" class="text-lg font-bold">Archived PCRs from closed periods</h3>
    <p class="mt-1 text-sm text-slate-600">SPMS saves a read-only copy of each approved and rated PCR when the evaluation period closes. The original reports and their evidence stay in place.</p>
    @if($periodCopies->isEmpty())
        <p class="mt-4 rounded-lg border border-dashed p-5 text-sm text-slate-600">No approved and rated PCRs have been archived for you yet.</p>
    @else
        <div class="mt-4 grid gap-4 lg:grid-cols-2" data-action-plain>
        @foreach($periodCopies as $copy)
            @php($summary = $copy->summary)
            <article class="min-w-0 break-words rounded-xl border border-slate-200 bg-white p-5">
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <span class="spms-badge" data-tone="primary">{{ strtoupper($copy->type) }} #{{ $copy->report_id }}</span>
                    <span class="text-xs font-semibold text-slate-600">{{ $summary['period'] }}</span>
                </div>
                <h4 class="mt-4 font-bold">{{ $summary['title'] }}</h4>
                <p class="mt-1 text-sm">{{ implode(' · ', array_filter([$summary['person'], $summary['office']])) }}</p>
                <div class="mt-4 rounded-lg bg-blue-50 p-3">
                    <p class="text-xs">{{ $summary['rating']['label'] }}</p>
                    <p class="font-bold">{{ $summary['rating']['value'] }} · {{ $summary['rating']['description'] }}</p>
                </div>
                <p class="mt-3 text-sm">Approved by {{ $summary['approved_by'] }} @if($summary['approved_on']) · {{ $summary['approved_on'] }} @endif</p>
                <p class="mt-1 text-xs text-slate-600">Archived {{ $copy->archived_at->timezone('Asia/Manila')->format('M j, Y g:i A') }} · Copy #{{ $copy->id }}</p>
                <div class="mt-4 flex flex-wrap gap-2">
                    <a class="spms-button spms-button-secondary" href="{{ route('archived-reports.show', $copy) }}">View copy</a>
                    <a class="spms-button spms-button-secondary" data-no-spa href="{{ route('archived-reports.show', [$copy, 'pdf']) }}">Download PDF</a>
                </div>
            </article>
        @endforeach
        </div>
    @endif
    @if($periodCopies instanceof \Illuminate\Pagination\LengthAwarePaginator)
        <div class="mt-4">{{ $periodCopies->links() }}</div>
    @elseif($periodCopies->isNotEmpty())
        <a class="mt-4 inline-block font-semibold underline" href="{{ route('historical-pcrs.index') }}#closed-period-heading">View all archived PCRs</a>
    @endif
</section>
