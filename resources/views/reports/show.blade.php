<x-app-layout>
    <x-slot name="header">
        <div class="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
            <div>
                <h2 class="text-xl font-bold leading-tight text-spms-ink">{{ $title }}</h2>
                <p class="mt-1 text-sm text-gray-500">{{ $archiveId ? 'Approved report archived in Reports.' : 'Preview generated '.$generatedAt->format('F d, Y h:i A').'.' }}</p>
            </div>
            <div class="flex flex-wrap gap-2">
                @php($exportParams = $ratedOnly ? ['type' => $type, 'mode' => 'final'] : $type)
                @if(!$archiveId && request()->filled('plan'))@php($exportParams = array_merge(is_array($exportParams) ? $exportParams : ['type' => $type], ['plan' => request()->query('plan')]))@endif
                @if($type === 'ipcr' && !$archiveId)
                    @php($modeParams = array_merge(['type' => 'ipcr'], $ratedOnly ? [] : ['mode' => 'final'], request()->filled('plan') ? ['plan' => request()->query('plan')] : []))
                    <a class="spms-button spms-button-secondary" href="{{ route('reports.show', $modeParams) }}">{{ $ratedOnly ? 'View IPCR draft' : 'View final IPCR · Rated targets' }}</a>
                @endif
                @if($canExport)
                <a href="{{ $archiveId ? route('reports.finished.pdf', [$type, $archiveId]) : route('reports.pdf', $exportParams) }}" class="rounded-lg bg-spms-navy px-5 py-2.5 text-sm font-semibold text-white transition hover:bg-spms-navy-hover">Export PDF</a>
                <a href="{{ $archiveId ? route('reports.finished.excel', [$type, $archiveId]) : route('reports.excel', $exportParams) }}" class="rounded-lg border border-gray-300 px-5 py-2.5 text-sm font-semibold text-spms-ink transition hover:bg-gray-50">Export Excel</a>
                <a download href="{{ $archiveId ? route('reports.finished.word', [$type, $archiveId]) : route('reports.word', $exportParams) }}" class="rounded-lg border border-gray-300 px-5 py-2.5 text-sm font-semibold text-spms-ink transition hover:bg-gray-50">Export Word (.docx)</a>
                @endif
                <p class="text-xs text-gray-500">Generate anytime. Unrecorded accomplishments remain blank. Each generation is logged.</p>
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

            @include('reports.partials.form-report')
        </div>
    </div>
</x-app-layout>
