<div class="my-3 rounded-lg border border-blue-200 bg-blue-50 p-3 text-sm text-blue-950">
    <p class="font-semibold">AI draft · Reviewer verification required</p>
    <div role="status" aria-live="polite">
        <p data-rating-status>
            @switch($status)
                @case('ready')
                    Quality {{ $hint['q'] ?? '—' }} · Efficiency {{ $hint['e'] ?? '—' }} · Timeliness {{ $hint['t'] ?? '—' }}
                    @break
                @case('pending')
                    AI is preparing scores from the validated MOV. The fields will fill in automatically.
                    @break
                @case('failed')
                    AI could not prepare a draft. Retry or enter the ratings yourself.
                    @break
                @case('disabled')
                    AI ratings are unavailable. You can enter the scores and remarks yourself.
                    @break
                @case('evidence')
                    Check the MOV analysis. Each validated output needs supporting evidence for the reported quantity.
                    @break
                @default
                    Validate the supporting outputs to get AI ratings.
            @endswitch
        </p>
        <p data-rating-reason class="mt-1 whitespace-pre-line">{{ $hint['reason'] ?? '' }}</p>
    </div>
    <p class="mt-2">Check the MOV and edit any scores or remarks. A dash means the evidence was insufficient for that score. Only you can confirm the rating.</p>
    <div data-rating-action @if($status !== 'failed') hidden @endif>
        <button type="button" class="mt-2" @click="checkRatings($event.currentTarget.closest('form'))">Retry AI ratings</button>
    </div>
</div>
