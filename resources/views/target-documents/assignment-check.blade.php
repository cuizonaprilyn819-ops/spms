<div class="spms-alert my-3" role="status" data-tone="info"
     x-data="assignmentStatus(@js($assignmentCheck ? route('target-conflicts.assignment-status', $assignmentCheck) : null))"
     :data-tone="tone">
    <div>
        <strong>Last assignment saved.</strong>
        <span x-text="message">{{ !$assignmentCheck || $assignmentCheck->status === 'failed' ? 'The AI check was unavailable. Review the target manually.' : 'Checking for possible conflicts…' }}</span>
        <template x-for="finding in findings">
            <p class="mt-2"><strong x-text="finding.title"></strong> <span x-text="finding.recommendation"></span></p>
        </template>
        @if($assignmentCheck)
            <a class="font-semibold underline" href="{{ route('target-conflicts.show', $assignmentCheck) }}">View check</a>
        @endif
    </div>
</div>
