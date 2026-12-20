<a href="{{ route('target-documents.show', $document) }}" class="mt-3 flex flex-wrap items-center justify-between gap-3 rounded-lg border border-gray-200 p-4 hover:bg-blue-50">
    <span class="min-w-0">
        <strong class="break-all text-spms-navy">{{ $document->original_name }}</strong>
        <span class="mt-1 block text-xs text-slate-600">{{ $document->workspaceOffice?->name ?? 'Private upload' }} · {{ $document->evaluationCycle->label }} · Uploaded by {{ $document->uploader?->name }}</span>
    </span>
    <span class="text-sm font-semibold text-spms-navy">
        @if($document->drafts_count)
            {{ $document->drafts_count - $document->remaining_count }} of {{ $document->drafts_count }} assigned · {{ $document->remaining_count }} remaining
        @else
            {{ ucfirst($document->status) }}
        @endif
    </span>
</a>
