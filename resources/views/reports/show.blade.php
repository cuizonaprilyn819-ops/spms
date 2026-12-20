<x-app-layout>
    <x-slot name="header">
        <div class="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
            <div>
                <h2 class="text-xl font-bold leading-tight text-spms-ink">{{ $title }}</h2>
                <p class="mt-1 text-sm text-gray-500">{{ $archiveId ? 'Finished report archived in Reports.' : match($mode) {
                    'draft' => 'All assigned targets. Accomplishments, ratings, remarks and MOV stay blank.',
                    'final' => $type === 'opcr' ? 'Reviewed and rated targets only. Campus OPCRs finalize automatically when all targets have validated MOV and ratings.' : 'Only reviewed, approved and rated targets. A partial list does not certify the whole report.',
                    default => 'Progress preview with the latest submissions. Choose Draft or Final for your PCR.',
                } }}</p>
            </div>
            <div class="flex flex-wrap gap-2">
                @php($base = ['type' => $type] + (request()->filled('plan') ? ['plan' => request()->query('plan')] : []))
                @php($exportParams = $base + ($mode ? ['mode' => $mode] : []))
                @if(!$archiveId)
                    @foreach(['draft' => 'Draft', 'final' => 'Final'] as $key => $label)
                        <a class="spms-button {{ $mode === $key ? 'spms-button-primary' : 'spms-button-secondary' }}" @if($mode === $key) aria-current="page" @endif href="{{ route('reports.show', $base + ['mode' => $key]) }}">{{ $label }} {{ strtoupper($type) }}</a>
                    @endforeach
                @endif
                @if($canExport)
                <a href="{{ $archiveId ? route('reports.finished.pdf', [$type, $archiveId]) : route('reports.pdf', $exportParams) }}" class="rounded-lg bg-spms-navy px-5 py-2.5 text-sm font-semibold text-white transition hover:bg-spms-navy-hover">Export PDF</a>
                <a href="{{ $archiveId ? route('reports.finished.excel', [$type, $archiveId]) : route('reports.excel', $exportParams) }}" class="rounded-lg border border-gray-300 px-5 py-2.5 text-sm font-semibold text-spms-ink transition hover:bg-gray-50">Export Excel</a>
                <a download href="{{ $archiveId ? route('reports.finished.word', [$type, $archiveId]) : route('reports.word', $exportParams) }}" class="rounded-lg border border-gray-300 px-5 py-2.5 text-sm font-semibold text-spms-ink transition hover:bg-gray-50">Export Word (.docx)</a>
                @endif
                <p class="text-xs text-gray-500">Each generation is logged.</p>
            </div>
        </div>
    </x-slot>

    <div class="py-8">
        <div class="mx-auto max-w-7xl px-4 sm:px-6 lg:px-8">
            <div class="mb-6 overflow-hidden rounded-lg border border-gray-200 bg-white shadow-sm">
                <div class="overflow-x-auto">
                    @include('reports.partials.table')
                </div>
            </div>

            @if($ratedOnly && !$forms)
                <p class="rounded-xl border bg-white p-5">{{ $type === 'opcr' ? 'No reviewed targets with ratings yet.' : 'No targets have both approval and a rating yet.' }} Open Draft to see your assignments.</p>
            @else
                @include('reports.partials.form-report')
            @endif
        </div>
    </div>
</x-app-layout>
