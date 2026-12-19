@props(['officeTargets', 'showPeriod' => false])
<div class="mt-4 divide-y divide-gray-200">
    @forelse($officeTargets as $officeTarget)
        <div class="py-4">
            <a href="{{ route('office-targets.show', $officeTarget) }}" class="font-semibold text-spms-navy underline">{{ $officeTarget->title }}</a>
            <x-target-deadline-badge source="office" :target-id="$officeTarget->id" />
            @if($showPeriod ?? false)
                <p class="mt-1 text-xs text-gray-500">{{ $officeTarget->evaluationCycle?->label }}</p>
            @endif
            <p class="mt-1 text-xs text-gray-500">Created by {{ $officeTarget->createdBy?->name }} · Deadline: {{ $officeTarget->deadline?->format('M d, Y') }} · Weight: {{ $officeTarget->weight }}%</p>
            <p class="mt-2 text-sm text-gray-600">{{ $officeTarget->success_indicator }}</p>
        </div>
    @empty
        <p class="py-4 text-sm text-gray-500">No office targets assigned yet.</p>
    @endforelse
</div>
{{ $officeTargets->links() }}
