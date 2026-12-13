<x-app-layout>
    <x-slot name="header"><h2 class="text-xl font-bold text-spms-ink">Import targets from a document</h2></x-slot>
    <div class="mx-auto max-w-5xl space-y-6 px-4 py-8">
        @if(session('status'))<p role="status" class="spms-alert rounded-lg bg-green-50 p-4 text-sm text-green-800" data-tone="success">{{ session('status') }}</p>@endif
        <div class="rounded-xl border border-gray-200 bg-white p-6 shadow-sm">
            <h3 class="text-lg font-bold">Upload options</h3>
            @if($errors->any())<div role="alert" class="spms-alert mt-4 rounded-lg bg-red-50 p-4 text-sm text-red-700" data-tone="danger">@foreach($errors->all() as $error)<p>{{ $error }}</p>@endforeach</div>@endif
            <a class="font-semibold text-blue-800 underline" href="{{ route('planning.index') }}#target-entry">Import targets from a document in Commitment Planning</a>
        </div>
        <section class="rounded-xl border border-gray-200 bg-white p-6">
            <h2 class="text-lg font-bold">Your documents</h2>
            @forelse($documents as $document)
                <a href="{{ route('target-documents.show', $document) }}" class="mt-3 flex items-center justify-between gap-4 rounded-lg border border-gray-200 p-4 hover:bg-blue-50"><span class="break-all font-semibold">{{ $document->original_name }}</span><span class="text-xs uppercase text-gray-500">{{ $document->status }}</span></a>
            @empty<p class="mt-3 text-sm text-gray-500">No documents uploaded yet.</p>@endforelse
            <div class="mt-4">{{ $documents->links() }}</div>
        </section>
    </div>
</x-app-layout>
