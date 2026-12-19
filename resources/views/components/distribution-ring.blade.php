@props(['values', 'caption', 'colors' => []])

@php
    $total = array_sum($values);
    $offset = 0;
@endphp
<div class="ao-report">
    <div class="ao-ring" aria-hidden="true">
        <svg viewBox="0 0 120 120" fill="none" stroke-width="15">
            <circle cx="60" cy="60" r="51" stroke="#edf1f7"/>
            @if($total)
                @foreach($values as $value)
                    @php
                        $share = $value * 100 / $total;
                    @endphp
                    @if($value)
                        <circle cx="60" cy="60" r="51" pathLength="100" stroke="currentColor"
                            class="ao-color-{{ $colors[$loop->index] ?? $loop->index }}" stroke-dasharray="{{ $share }} 100" stroke-dashoffset="{{ -$offset }}"/>
                    @endif
                    @php
                        $offset += $share;
                    @endphp
                @endforeach
            @endif
        </svg>
        <span><strong>{{ number_format($total) }}</strong>{{ $caption }}</span>
    </div>
    <ul aria-label="{{ number_format($total) }} {{ $caption }}">
        @foreach($values as $label => $value)
            <li>
                <i aria-hidden="true" class="ao-color-{{ $colors[$loop->index] ?? $loop->index }}"></i>
                <span>{{ $label }}</span>
                <strong>{{ number_format($value) }}</strong>
                <span>{{ $total ? number_format(100 * $value / $total, 1).'%' : '—' }}</span>
            </li>
        @endforeach
    </ul>
</div>
