@if ($form['mov_appendix'])
    <h2>MEANS OF VERIFICATION (MOV)</h2>
    @foreach ($form['mov_appendix'] as $evidence)
        <p><strong>{{ $evidence['reference'] }}</strong>
            <a href="{{ $evidence['url'] }}">{{ $evidence['name'] }}</a>
            @if (filled($evidence['description']))<br>{{ $evidence['description'] }}@endif
        </p>
    @endforeach
@endif
