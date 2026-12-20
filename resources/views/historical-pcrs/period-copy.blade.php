<x-app-layout>
    <x-slot name="header"><h1 class="text-xl font-bold">{{ $title }}</h1></x-slot>
    <div class="mx-auto max-w-7xl space-y-5 px-4 py-8" data-action-plain>
        <div class="flex flex-wrap items-center justify-between gap-3">
            <a class="font-semibold underline" href="{{ route('historical-pcrs.index') }}">Back to historical PCRs</a>
            <a data-no-spa class="spms-button spms-button-secondary" href="{{ route('archived-reports.show', [$periodCopy, 'pdf']) }}">Download PDF</a>
        </div>
        <section class="rounded-lg border bg-white p-5">
            <h2 class="font-bold">Read-only copy #{{ $periodCopy->id }} · Archived {{ $generatedAt->timezone('Asia/Manila')->format('M j, Y g:i A') }}</h2>
            <dl class="mt-4 grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
                @foreach($headers as $i => $label)
                    <div class="min-w-0 break-words"><dt class="text-sm text-slate-600">{{ $label }}</dt><dd class="font-semibold">{{ $rows[0][$i] ?? 'Not recorded' }}</dd></div>
                @endforeach
            </dl>
            @if($periodCopy->snapshot['targets'])<p class="mt-3 whitespace-pre-line">{{ $periodCopy->snapshot['targets'] }}</p>@endif
            @if($periodCopy->snapshot['remarks'])<p class="mt-3 whitespace-pre-line">{{ $periodCopy->snapshot['remarks'] }}</p>@endif
        </section>
        @include('reports.partials.form-report')
    </div>
</x-app-layout>
