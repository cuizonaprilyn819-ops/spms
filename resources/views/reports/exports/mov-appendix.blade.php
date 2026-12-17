@if ($form['mov_appendix'])
    <h2>MEANS OF VERIFICATION (MOV)</h2>
    @foreach ($form['mov_appendix'] as $evidence)
        <p><strong>{{ $evidence['reference'] }}</strong>
            <a href="{{ $evidence['url'] }}">{{ $evidence['name'] }}</a>
            @if($evidence['target_title'] ?? null)<br>{{ $evidence['target_title'] }}@endif
            @if (filled($evidence['description']))<br>{{ $evidence['description'] }}@endif
        </p>
        @if(($showMovPreviews ?? false) && isset($evidence['preview_url']) && in_array(strtolower(pathinfo($evidence['name'], PATHINFO_EXTENSION)), ['jpg', 'jpeg', 'png', 'webp'], true))
            <img loading="lazy" src="{{ $evidence['preview_url'] }}" alt="{{ $evidence['name'] }}" class="my-2 max-h-48 max-w-full rounded object-contain">
        @endif
    @endforeach
@endif
