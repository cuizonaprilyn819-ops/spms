@props(['proposal'])
@php($hierarchy = $proposal['goal_hierarchy'] ?? [])
@php($path = array_filter([$hierarchy['category'] ?? null, $hierarchy['goal_title'] ?? null, $hierarchy['objective'] ?? null, $proposal['program'] ?? null, $proposal['program_outcome'] ?? null]))
@if($path)
    <p class="mt-1 break-words text-sm text-slate-600">{{ implode(' → ', $path) }}</p>
@endif
