@props(['target'])
@php
    $user = Auth::user();
    $inAssignedOffice = $user->office_id && $target->offices()->whereKey($user->office_id)->exists();
    $hasAcceptedAssignment = $inAssignedOffice
        && $target->assignedEmployees()->whereKey($user->id)->wherePivotNotNull('accepted_at')->exists();
    $reportTypes = [];
    if ($inAssignedOffice) {
        $reportTypes = array_filter(
            ['opcr' => 'Office (OPCR)', 'dpcr' => 'Division (DPCR)', 'upcr' => 'Unit (UPCR)'],
            $user->canPrepareOrganizationalReport(...),
            ARRAY_FILTER_USE_KEY
        );
    }
@endphp
@if($hasAcceptedAssignment || $reportTypes)
<section aria-labelledby="target-report-heading" class="mt-6 rounded-lg border border-gray-200 bg-white p-6 shadow-sm" data-action-plain>
    <h2 id="target-report-heading" class="text-lg font-bold text-spms-ink">Report</h2>
    <details class="mt-3">
        <summary class="cursor-pointer font-semibold text-spms-navy">Choose a report type</summary>
        <ul class="mt-3 flex flex-wrap gap-2">
            @foreach($reportTypes as $type => $label)
                <li><a href="{{ route($type.'s.create') }}" class="spms-button spms-button-secondary">{{ $label }}</a></li>
            @endforeach
            @if($hasAcceptedAssignment)
                <li><a href="{{ route('ipcrs.create', ['office_target_id' => $target->id]) }}" class="spms-button spms-button-secondary">Individual (IPCR)</a></li>
            @endif
        </ul>
    </details>
</section>
@endif
