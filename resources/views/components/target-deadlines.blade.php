@props(['form' => null])
@php
    $warnings = app(\App\Services\TargetDeadlines::class)->forPage(auth()->user());
    if ($form) {
        $warnings = $warnings->where('type', strtoupper(class_basename($form)))->where('report_id', $form->id)->values();
    }
@endphp
@if($warnings->isNotEmpty())
    <section class="target-deadlines" aria-label="Target deadlines" data-action-plain>
        <header>
            <svg aria-hidden="true" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round">
                <circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/>
            </svg>
            <h2>Targets to submit for approval ({{ $warnings->count() }})</h2>
        </header>
        @foreach([$warnings->take(3), $warnings->slice(3)] as $group)
            @continue($group->isEmpty())
            @if($loop->last)
                <details><summary>Show {{ $group->count() }} more</summary>
            @endif
            <ul>
                @foreach($group as $item)
                    <li>
                        <div>
                            <span class="target-deadline-tag" data-tone="{{ $item['days'] <= 0 ? 'danger' : 'warning' }}">{{ $item['label'] }}</span>
                            <time datetime="{{ $item['date'] }}">{{ $item['due'] }}</time>
                        </div>
                        <div>
                            <strong>{{ $item['title'] }}</strong>
                            <p>{{ $item['type'] }} {{ $item['phase'] }} · {{ $item['state'] }}</p>
                        </div>
                        @unless($form)
                            <a href="{{ $item['url'] }}" aria-label="{{ $item['action'] }} for {{ $item['title'] }}">{{ $item['action'] }} <span aria-hidden="true">→</span></a>
                        @endunless
                    </li>
                @endforeach
            </ul>
            @if($loop->last)
                </details>
            @endif
        @endforeach
    </section>
@endif
