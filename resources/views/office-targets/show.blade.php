<x-app-layout>
@php
    $canEdit = Auth::user()->hasRole('Administrator') || $target->created_by === Auth::id();
@endphp
<x-slot name="header">
    <div class="flex flex-col items-start gap-4 sm:flex-row">
        <div class="min-w-0 flex-1 break-words">
            <h2 class="text-xl font-bold text-spms-ink">{{ $target->title }}</h2>
            <p class="mt-1 text-sm text-gray-500">Assigned by {{ $target->createdBy?->name }}</p>
        </div>
        @if($canEdit || $target->file_path)
            <div class="flex max-w-full shrink-0 flex-wrap gap-2">
                @if($canEdit)
                    <a href="{{ route('office-targets.edit', $target) }}" class="shrink-0 whitespace-nowrap rounded-lg border border-gray-300 bg-white px-5 py-2.5 text-sm font-semibold text-spms-ink">Edit</a>
                @endif
                @if($target->file_path)
                    <a href="{{ route('office-targets.download', $target) }}" class="shrink-0 whitespace-nowrap rounded-lg bg-spms-navy px-5 py-2.5 text-sm font-semibold text-white">Download Reference</a>
                @endif
            </div>
        @endif
    </div>
</x-slot>
<div class="py-8"><div class="mx-auto max-w-4xl px-4 sm:px-6 lg:px-8"><div class="rounded-lg border border-gray-200 bg-white p-6 shadow-sm">
<x-target-deadline-badge source="office" :target-id="$target->id" />
@if($target->strategic_goal || $target->strategic_objective)<div class="mb-8 rounded-lg border border-blue-200 bg-blue-50/40 p-5"><p class="text-xs font-bold uppercase tracking-wide text-spms-navy">Breakthrough Goal</p><h3 class="mt-1 text-lg font-bold text-spms-ink">{{ $target->strategic_goal }}</h3><div class="mt-4 border-t border-blue-200 pt-4"><p class="text-xs font-bold uppercase tracking-wide text-spms-navy">Strategic Objective</p><p class="mt-1 font-semibold text-spms-ink">{{ $target->strategic_objective }}</p></div></div>@endif
@hasanyrole('Administrator|Planning Officer|Campus Director|Supervisor|Division Head|Unit Head|HR Head')
@php
    $contributors = $target->assignedEmployees->filter(fn ($p) => $target->offices->contains('id', $p->office_id));
    $actualFor = fn ($p) => (float) ($p->pivot->completed_value ?? ($p->pivot->completed_at ? $p->pivot->allocated_target_value : 0));
    $totalActual = $contributors->sum($actualFor);
@endphp
<section class="mb-6 rounded-lg border bg-blue-50 p-4"><h3 class="font-bold">Shared target: {{ $totalActual }} / {{ $target->target_value }} {{ $target->unit_of_measure }}</h3>
<p>{{ $totalActual >= $target->target_value ? 'Reported complete' : 'In progress' }}</p>
@foreach($target->offices as $office)
    <p class="mt-2 font-semibold">{{ $office->name }}: {{ $contributors->where('office_id', $office->id)->sum($actualFor) }} / {{ $office->pivot->allocated_target_value }}</p>
    @foreach($contributors->where('office_id', $office->id) as $person)<p class="ml-4 text-sm">{{ $person->name }}: {{ $actualFor($person) }} / {{ $person->pivot->allocated_target_value }}</p>@endforeach
@endforeach
<p class="mt-3 text-xs">Supervisor ratings use each assignee's own contribution. Shared completion does not transfer credit to another assignee.</p></section>
@endhasanyrole
<x-target-hierarchy :target="$target" />
<x-office-ai-briefing :target="$target" />
@if($target->description)<div class="mb-5"><h3 class="text-sm font-bold">Source passage</h3><p class="mt-2 whitespace-pre-line text-sm text-gray-600">{{ $target->description }}</p></div>@endif
<dl class="grid gap-6 sm:grid-cols-2">
<div><dt class="text-xs font-bold uppercase text-gray-500">Total Target</dt><dd class="mt-1 text-2xl font-bold text-spms-navy">{{ number_format($target->target_value, 2) }} {{ $target->unit_of_measure }}</dd></div>
<div><dt class="text-xs font-bold uppercase text-gray-500">Weight / Priority</dt><dd class="mt-1 font-semibold">{{ $target->weight }}% · {{ ucfirst($target->priority) }}</dd></div>
<div><dt class="text-xs font-bold uppercase text-gray-500">Period</dt><dd class="mt-1 font-semibold">{{ $target->evaluationCycle?->label ?? 'Not specified' }}</dd></div>
<div><dt class="text-xs font-bold uppercase text-gray-500">Schedule</dt><dd class="mt-1 font-semibold">{{ $target->start_date?->format('M d, Y') ?? 'Immediately' }} – {{ $target->deadline->format('M d, Y') }}</dd></div>
<div class="sm:col-span-2"><dt class="text-xs font-bold uppercase text-gray-500">Success Indicator</dt><dd class="mt-1 whitespace-pre-line text-sm text-gray-700">{{ $target->success_indicator }}</dd></div>
<div class="sm:col-span-2"><dt class="text-xs font-bold uppercase text-gray-500">Office Allocations</dt><dd class="mt-2 grid gap-2 sm:grid-cols-2">@foreach($target->offices as $office)<div class="flex items-center justify-between gap-3 rounded-lg bg-blue-50 px-3 py-2 text-sm"><span class="font-semibold text-spms-ink">{{ $office->name }}</span><span class="whitespace-nowrap font-bold text-spms-navy">{{ $office->pivot->allocated_target_value !== null ? number_format($office->pivot->allocated_target_value, 2).' '.$target->unit_of_measure : 'Legacy assignment' }}</span></div>@endforeach</dd></div>
<div class="sm:col-span-2"><dt class="text-xs font-bold uppercase text-gray-500">Instructions</dt><dd class="mt-1 whitespace-pre-line text-sm text-gray-600">{{ $target->instructions ?: 'No additional instructions.' }}</dd></div>
</dl><div class="mt-8"><a href="{{ route('office-targets.index') }}" class="rounded-lg border border-gray-300 px-5 py-3 text-sm font-semibold">Back to Office Targets</a></div></div></div></div>
<div class="mx-auto max-w-4xl px-4 pb-8 sm:px-6 lg:px-8"><x-target-employee-assignment :target="$target" /></div>
<div class="mx-auto max-w-4xl px-4 pb-8 sm:px-6 lg:px-8"><x-target-movs :target="$target" /></div>
<div class="mx-auto max-w-4xl px-4 pb-8 sm:px-6 lg:px-8"><x-target-report-action :target="$target" /></div>
<div class="mx-auto max-w-4xl px-4 pb-8 sm:px-6 lg:px-8"><x-workflow-audit :subject="$target" /></div>
</x-app-layout>
