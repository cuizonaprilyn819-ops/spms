@props(['compact' => false])
@php
    $viewer = auth()->user();
    if (! \App\Services\PeriodClose::ready()) return;
    $balances = \App\Models\PeriodTargetBalance::listing($viewer);
    $count = $compact ? $balances->count() : 0;
    $items = $compact ? collect() : $balances->get();
    $planningOffices = $items->isNotEmpty() && $viewer->hasRole('Planning Officer')
        ? app(\App\Services\PlanningOrganization::class)->ownedOfficeIds($viewer) : [];
@endphp
@if($compact && $count)
    <p class="spms-alert my-4" data-tone="info">
        <strong>Unfinished targets from the previous period ({{ $count }})</strong>
        <a class="ml-2 font-semibold underline" href="{{ route('planning.index') }}#remaining-targets">View remaining work</a>
    </p>
@elseif($items->isNotEmpty())
    <section id="remaining-targets" class="planning-card scroll-mt-28" data-action-plain>
        <h2 class="text-lg font-bold">Unfinished targets from the previous period ({{ $items->count() }})</h2>
        <p class="mt-1 text-sm">Review the remaining work before assigning it in {{ $items->first()->nextCycle->label }}. It does not count toward the new PCR until assigned. Previous ratings stay unchanged.</p>
        @foreach($items as $item)
            @php($details = $item->details)
            <article class="mt-4 flex flex-wrap items-center justify-between gap-3 border-t pt-4">
                <div class="min-w-0 break-words">
                    <p class="text-xs text-slate-600">{{ $item->cycle->label }} · {{ $details['person'] ?? $details['office'] ?? 'Previous assignment' }}</p>
                    <h3 class="font-semibold">{{ $details['title'] }}</h3>
                    <p class="mt-1 text-sm">
                        @if($details['required'] === null)
                            Check the previous assignment and set the remaining amount.
                        @elseif($details['kind'] === 'rate')
                            Reported {{ $details['reported'] }}% · Standard {{ $details['required'] }}% · Review the new workload.
                        @else
                            Reported {{ $details['reported'] }} of {{ $details['required'] }} {{ $details['unit'] }} ·
                            <strong>{{ $details['remaining'] }} {{ $details['unit'] }} remaining</strong>
                        @endif
                    </p>
                    <p class="mt-1 text-xs text-slate-600">Previous weight {{ $details['weight'] }}%
                        @if($details['weight_remaining'] !== null)
                            · Reported work covers {{ $details['weight_done'] }} percentage points
                            · Suggested weight for remaining work {{ $details['weight_remaining'] }}%
                            <span class="block">These estimates help with planning. Your approved rating stays unchanged.</span>
                        @endif
                    </p>
                </div>
                @if($viewer->hasRole('Administrator') || (in_array($item->office_id, $planningOffices, true) && (!$item->draft_id || $item->draft?->document?->created_by === $viewer->id)))
                    <form method="POST" action="{{ route('planning.carry-forward', $item) }}">@csrf
                        <button class="spms-button spms-button-secondary" type="submit">{{ $item->draft_id ? 'Continue review' : 'Review remaining work' }}</button>
                    </form>
                @else
                    <span class="spms-badge" data-tone="warning">Awaiting planning review</span>
                @endif
            </article>
        @endforeach
    </section>
@endif
