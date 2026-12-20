<section class="mb-8 overflow-hidden rounded-xl border border-slate-200 bg-white shadow-sm" aria-labelledby="rated-pcr-heading">
    <div class="flex flex-wrap items-center justify-between gap-3 border-b border-slate-100 p-5">
        <div>
            <h3 id="rated-pcr-heading" class="text-lg font-bold">Approved and rated PCRs · Finalized campus OPCRs</h3>
            <p class="mt-1 text-sm text-slate-500">All offices and evaluation periods. Target ratings are shown separately from overall scores.</p>
        </div>
        <span class="spms-badge" data-tone="success">{{ number_format($ratedReports->total()) }} {{ Str::plural('report', $ratedReports->total()) }}</span>
    </div>
    @if($ratedReports->isEmpty())
        <p class="p-6 text-center text-sm text-slate-500">No approved and rated PCRs yet. Campus OPCRs appear here after internal review and rating.</p>
    @else
        <div class="overflow-x-auto">
            <table class="w-full text-left" aria-labelledby="rated-pcr-heading">
                <thead>
                    <tr>
                        <th scope="col">Report</th>
                        <th scope="col">Personnel / Office</th>
                        <th scope="col">Evaluation period</th>
                        <th scope="col">Rating</th>
                        <th scope="col">Actions</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100">
                    @foreach($ratedReports as $item)
                        <tr>
                            <td>
                                <div class="max-w-xs">
                                    <span class="spms-badge" data-tone="info">{{ strtoupper($item['type']) }}</span>
                                    <p class="mt-1 break-words font-semibold">{{ $item['title'] }}</p>
                                </div>
                            </td>
                            <td>
                                <div>
                                    @if($item['employee'])<strong>{{ $item['employee'] }}</strong>@endif
                                    <p class="text-slate-600">{{ $item['office'] }}</p>
                                </div>
                            </td>
                            <td><p>{{ $item['period'] }}</p></td>
                            <td>
                                <div>
                                    <span class="text-xs text-slate-500">{{ $item['rating']['label'] }}</span>
                                    <strong class="block text-base tabular-nums text-spms-navy">{{ $item['rating']['value'] }}</strong>
                                    <span class="text-xs text-slate-600">{{ $item['rating']['description'] }}</span>
                                </div>
                            </td>
                            <td>
                                <a class="inline-flex items-center gap-2 whitespace-nowrap rounded-lg border border-slate-200 px-3 py-2 font-semibold text-spms-navy hover:bg-spms-tint"
                                   href="{{ route('reports.finished', [$item['type'], $item['id']]) }}"
                                   aria-label="View {{ strtoupper($item['type']) }} · {{ $item['title'] }}">
                                    View <span aria-hidden="true">→</span>
                                </a>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
    @if($ratedReports->hasPages())
        <div class="border-t border-slate-100 p-4">{{ $ratedReports->links() }}</div>
    @endif
</section>
