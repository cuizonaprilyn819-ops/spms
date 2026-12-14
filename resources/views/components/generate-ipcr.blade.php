@props(['options' => null])
@php($choices = $options ?? app(\App\Services\FacultyIpcr::class)->choices(auth()->user()))
@if($choices)
<section id="generate-ipcr" class="planning-card mb-5 space-y-4">
    <h2>My IPCR from unit commitments</h2>
    @foreach($choices as $choice)
        @php($period = $choice['cycle'])
        <div class="space-y-2 border-t border-slate-200 pt-4 text-sm">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <h3>{{ $period->label }} · {{ auth()->user()->office?->name }}</h3>
                @if($choice['existing'])
                    <a class="font-semibold text-blue-800 underline" href="{{ route('planning.show',$choice['existing']) }}">Open my IPCR</a>
                @endif
            </div>
            @if($choice['message'])<p>{{ $choice['message'] }}</p>@endif
            @foreach($choice['blocked'] as $warning)
                <p class="text-amber-800">{{ $warning }}</p>
            @endforeach
            @if($choice['lines'])
                @php($unitPlan = $choice['upcr'])
                <p>DPCR #{{ $unitPlan->parent_id }} ({{ $unitPlan->parent->state }}) → UPCR #{{ $unitPlan->id }} ({{ $unitPlan->state }}) → My draft</p>
                <p>{{ count($choice['lines']) }} eligible {{ Str::plural('target', count($choice['lines'])) }}. Review before submission. Drafts do not reserve shares.</p>
                <form class="planning-form" method="post" action="{{ route('planning.generate-ipcr',$period) }}">
                    @csrf
                    <input type="hidden" name="token" value="{{ $choice['token'] }}">
                    @foreach($choice['lines'] as $id => $item)
                        @php($source = $item['source'])
                        <fieldset class="rounded-lg border border-slate-200 bg-slate-50 p-4 space-y-2">
                            <h3>{{ $source->target }}</h3>
                            <p>UPCR target #{{ $id }} · {{ $source->success_indicator }}</p>
                            <p>{{ $source->deadline?->format('M j, Y') }} · Weight {{ (float)$source->weight }}% · {{ $item['basis'] }}</p>
                            @if($item['quantity'] === null)
                                <label>My share in {{ $source->unit }} (up to {{ $item['max'] }})
                                    <input type="number" name="shares[{{ $id }}]" min="{{ $source->whole_numbers ? 1 : 0.01 }}" max="{{ $item['max'] }}" step="{{ $source->whole_numbers ? 1 : 0.01 }}" value="{{ old('shares.'.$id) }}" required>
                                </label>
                                <label>Basis for my share<input name="reasons[{{ $id }}]" maxlength="2000" required value="{{ old('reasons.'.$id) }}"></label>
                            @elseif($source->measurement === 'shared')
                                @if($item['contributor'])
                                    <p>Contributor only · No additional output counted</p>
                                @else
                                    <label>My role<select name="shared[{{ $id }}]" required>
                                        <option value="">Choose a role</option>
                                        <option value="owner">Owner of the shared output</option>
                                        <option value="contributor">Contributor only</option>
                                    </select></label>
                                @endif
                            @else
                                <p class="font-semibold text-spms-navy">My share · {{ $item['quantity'] }} {{ $source->unit }}</p>
                            @endif
                        </fieldset>
                    @endforeach
                    @if(config('spms.ai.enabled') && config('spms.ai.api_key'))
                        <label><input type="checkbox" name="with_ai" value="1"> Send my recorded duties and generated targets with blank actions to OpenAI ({{ config('spms.ai.model') }}) for optional wording suggestions. I’ll review them before saving.</label>
                    @endif
                    <button>{{ $choice['existing'] ? 'Add missing UPCR targets' : 'Generate My IPCR' }}</button>
                </form>
            @endif
        </div>
    @endforeach
</section>
@endif
