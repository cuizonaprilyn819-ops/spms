<x-app-layout>
    <x-slot name="header"><h1 class="text-2xl font-bold">Carry forward a target</h1></x-slot>
    <div class="planning-page mx-auto max-w-5xl space-y-5 px-4 py-8" data-action-plain>
        <a href="{{ route('planning.index') }}" class="font-semibold underline">Back to Commitment Planning</a>
        @include('planning.messages')
        <p>{{ $document->original_name }} → {{ $document->evaluationCycle->label }}</p>
        @include('target-documents.inline-assignment')
    </div>
</x-app-layout>
