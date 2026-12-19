@props(['plan'])
@php($nodes = app(\App\Services\PlanningOrganization::class)->lineage($plan))
<nav class="spms-report-lineage" aria-label="Commitment reporting lineage">
@foreach($nodes as $node)
@unless($loop->first)<span class="spms-lineage-arrow" aria-hidden="true">›</span>@endunless
@php($canOpen=!$loop->last && app(\App\Services\PlanningOrganization::class)->canView(auth()->user(),$node))
@if(!$loop->last && $canOpen)<a href="{{ route('planning.show',$node) }}">@else<span class="spms-lineage-node" @if($loop->last) aria-current="page" @endif>@endif
<strong>{{ $node->level_label }}</strong><span>{{ $node->employee?->name ?? $node->office->name }}</span>
@if(!$loop->last && $canOpen)</a>@else</span>@endif
@endforeach
</nav>
