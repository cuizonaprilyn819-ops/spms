@props(['source', 'targetId'])
@foreach(app(\App\Services\TargetDeadlines::class)->forPage(auth()->user())->where('source', $source)->where('id', $targetId) as $warning)
    <div class="mt-1">
        <span class="target-deadline-tag" data-tone="{{ $warning['days'] <= 0 ? 'danger' : 'warning' }}">
            {{ $warning['label'] }} · {{ $warning['type'] }} {{ $warning['phase'] }} · {{ $warning['state'] }}
        </span>
    </div>
@endforeach
