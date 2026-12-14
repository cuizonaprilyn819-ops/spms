@foreach($branches->groupBy(fn ($branch) => json_encode($branch['path'][$depth] ?? null, JSON_THROW_ON_ERROR)) as $key => $items)
    @php($node = $items->first()['path'][$depth] ?? null)
    @if($node)
        <details class="mt-4 rounded-lg border border-gray-200 p-4">
            <summary class="cursor-pointer break-words font-semibold"><span class="sr-only">{{ $node['label'] }} </span>{{ $node['value'] }}</summary>
            @include('target-documents.target-branches', ['branches' => $items, 'depth' => $depth + 1])
        </details>
    @else
        @foreach($items as $branch)
            @php($draft = $branch['draft'])
            <article class="mt-4 border-t pt-4">
                <h3 class="font-bold">{{ $draft->proposal['title'] }}</h3>
                <p class="mt-2 text-sm">{{ $draft->proposal['success_indicator'] }}</p>
                <p class="mt-2 text-sm font-semibold">Weight: {{ isset($draft->proposal['weight']) ? number_format($draft->proposal['weight'], 2).'%' : 'Needs review' }} · Measure: {{ $draft->proposal['target_value'] ?? 'Quantity needs review' }} {{ $draft->proposal['unit_of_measure'] ?? 'Unit needs review' }}</p>
                @if($draft->proposal['weight_reason'] ?? null)<p class="mt-1 text-xs text-gray-600">Weight basis: {{ $draft->proposal['weight_reason'] }}</p>@endif
                <blockquote class="mt-3 border-l-4 pl-4 text-sm">{{ $draft->proposal['source_excerpt'] }}</blockquote>
                <a href="{{ route('target-drafts.review', $draft) }}" class="mt-3 inline-block rounded-lg border px-4 py-2 font-semibold">{{ $draft->office_target_id ? 'View assignment' : ($draft->performance_target_id ? 'View imported target' : 'Review target') }}</a>
            </article>
        @endforeach
    @endif
@endforeach
