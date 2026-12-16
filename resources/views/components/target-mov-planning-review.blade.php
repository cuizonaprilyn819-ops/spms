@props(['file', 'report', 'canDecide'])

<section class="mt-4 rounded-lg border border-gray-200 p-4 text-sm">
    <h3 class="font-semibold text-spms-ink">Planning Officer review</h3>
    @if($file->planningReview?->action === \App\Services\TargetMovReview::REVIEWED)
        <p class="mt-2 font-semibold text-green-800">Planning Officer review completed.</p>
    @else
        <p class="mt-2 text-slate-600">The office head approved the IPCR. Awaiting Planning Officer review.</p>
        @if($canDecide)
            <a href="{{ route('ipcrs.show', $report) }}" class="mt-2 inline-block font-semibold text-spms-navy underline">View approved IPCR</a>
            <form method="POST" action="{{ route('target-movs.review', $file) }}" class="mt-3">
                @csrf @method('PATCH')
                <button class="rounded-lg bg-spms-navy px-4 py-2 font-semibold text-white">Done review</button>
            </form>
        @endif
    @endif
</section>
