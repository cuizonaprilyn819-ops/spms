@props(['text'])

<div {{ $attributes->class('max-w-prose space-y-2 break-words text-sm leading-relaxed') }}>
    @foreach(preg_split('/\R\h*\R/u', trim($text), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $paragraph)
        @php($sentences = mb_strlen($paragraph) > 280 ? (preg_split('/(?<=[.!?])\h+(?=[\p{Lu}\p{N}])/u', $paragraph) ?: [$paragraph]) : [$paragraph])
        @foreach(array_chunk($sentences, 2) as $lines)
            <p class="whitespace-pre-line">{{ implode(' ', $lines) }}</p>
        @endforeach
    @endforeach
</div>
