<x-target-review-layout :period="$plan->cycle" :heading="$document ? 'Review target' : 'Set an OPCR target'">
<div class="planning-page mx-auto max-w-5xl space-y-6 p-6">
@include('planning.messages')
<nav class="spms-plan-path" aria-label="Target steps"><span @if(!$draft) aria-current="step" @endif>1. Target and responsibility</span><span @if($draft) aria-current="step" @endif>2. Review calculated total</span><span>3. Confirm draft</span></nav>
@if($preview)
@include('planning.scope-preview')
@endif
@if(!$draft?->performance_target_id)
@include('planning.scope-form')
@endif
<a class="text-blue-700 underline" href="{{ route('planning.show',$plan) }}">Return to OPCR</a>
</div></x-target-review-layout>
