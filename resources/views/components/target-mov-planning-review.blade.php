@props(['file', 'latest', 'canDecide'])
@php($decision = $file->planningReview)
@if($decision || $latest)
    <section class="mt-4 rounded-lg border border-gray-200 p-4 text-sm">
        <h3 class="font-semibold text-spms-ink">Planning Officer review</h3>
        @if($decision?->action === \App\Services\TargetMovReview::APPROVED)
            <p class="mt-2 text-green-800">MOV approved for rating.</p>
        @elseif($decision)
            <p class="mt-2 font-semibold text-amber-800">Returned for revision</p>
            <p class="mt-1 whitespace-pre-line">{{ $decision->after['reason'] }}</p>
            @if($latest && $file->user_id === auth()->id())
                <a class="mt-2 inline-block font-semibold underline" href="{{ route('movs.create', ['office_target_id' => $file->office_target_id]) }}">Upload revised MOV</a>
            @endif
        @else
            <p class="mt-2 text-slate-600">Awaiting Planning Officer approval.</p>
            @if($canDecide)
                <form method="POST" action="{{ route('target-movs.review', $file) }}" class="mt-3">
                    @csrf @method('PATCH')
                    <button name="decision" value="approved" class="rounded-lg bg-spms-navy px-4 py-2 font-semibold text-white">Approve MOV</button>
                </form>
                <details class="mt-3" @if($errors->has('mov_review_reason')) open @endif>
                    <summary class="cursor-pointer font-semibold text-amber-800">Return for revision</summary>
                    <form method="POST" action="{{ route('target-movs.review', $file) }}" class="mt-3 space-y-2">
                        @csrf @method('PATCH')
                        <label for="mov-review-reason-{{ $file->id }}" class="block font-semibold">Reason for return</label>
                        <textarea id="mov-review-reason-{{ $file->id }}" name="mov_review_reason" required maxlength="5000" rows="3" class="block w-full rounded-lg border-gray-300">{{ old('mov_review_reason') }}</textarea>
                        <button name="decision" value="returned" class="rounded-lg border px-4 py-2 font-semibold">Return MOV</button>
                    </form>
                </details>
            @endif
        @endif
    </section>
@endif
