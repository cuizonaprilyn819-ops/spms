@php($workspace = app(\App\Services\RoleWorkspace::class)->forUser(auth()->user()))
<section class="space-y-6" aria-labelledby="role-process-title" data-role-process>
    <div class="rounded-xl border border-slate-200 bg-white p-5 sm:p-6">
        <p class="text-sm font-semibold text-spms-navy">{{ $workspace['role'] === 'Administrator' ? 'Admin' : $workspace['role'] }} workspace</p>
        <h1 id="role-process-title" class="mt-1 text-2xl font-bold text-spms-ink">Your process, step by step</h1>
        <p class="mt-2 text-sm text-slate-600">{{ $workspace['purpose'] }}</p>
        @if(auth()->user()->is_demo)<p class="mt-3 text-sm text-slate-600">Testing: complete the steps for your role. Switch accounts to test the next person's part of the process.</p>@endif
        <ol class="mt-5 grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
            @foreach($workspace['steps'] as $step)
                <li class="rounded-lg border border-slate-200 p-4">
                    <span class="inline-flex h-7 w-7 items-center justify-center rounded-full bg-spms-tint text-sm font-bold text-spms-navy" aria-hidden="true">{{ $loop->iteration }}</span>
                    <h2 class="mt-3 font-semibold text-spms-ink"><a class="underline decoration-blue-200 underline-offset-4" href="{{ $step['url'] }}">{{ $step['title'] }}</a></h2>
                    <p class="mt-2 text-sm text-slate-600">{{ $step['text'] }}</p>
                </li>
            @endforeach
        </ol>
    </div>
    @unless(auth()->user()->hasRole('Administrator'))
        <section class="rounded-xl border border-slate-200 bg-white p-5" aria-labelledby="personal-process-title">
            <h2 id="personal-process-title" class="text-lg font-bold">My assigned work — next action</h2>
            @if($workspace['plan'])
                @php($personalPlan = $workspace['plan'])
                <p class="mt-2 text-sm text-slate-600">{{ $personalPlan->cycle->label }} · Reviewer: {{ $personalPlan->reviewer?->name ?? 'Not configured' }}</p>
                @if($personalPlan->state !== 'approved')
                    <p class="mt-3 text-sm">Your commitments are {{ $personalPlan->state }}. The preparer must complete approval before you can record accomplishments. For document assignments, the Planning Officer approves them on the source document.</p>
                @elseif($personalPlan->isPlannerAssigned() && !$personalPlan->agreed_at)
                    <p class="mt-3 text-sm">Your targets are approved. Open them and click Accept assigned targets. You can then record accomplishment and upload MOV.</p>
                @elseif($personalPlan->report && !in_array($personalPlan->report->status, ['draft', 'returned']))
                    <p class="mt-3 text-sm">Performance report status: {{ ucfirst($personalPlan->report->status) }}. Open your report to follow the final review.</p>
                @else
                    <p class="mt-3 text-sm">Open each target to enter your actual accomplished quantity and upload MOV, or review its AI findings. The Prepare IPCR action becomes available when the required evidence checks pass.</p>
                @endif
                <a class="spms-button mt-4 inline-flex" href="{{ $workspace['personal'] }}">Open my assigned targets</a>
            @else
                <p class="mt-3 text-sm text-slate-600">No personal IPCR plan is available in an open evaluation period. Ask the Planning Officer to assign your targets; use My reports for existing records.</p>
            @endif
        </section>
    @endunless
    <section aria-labelledby="role-functions-title">
        <h2 id="role-functions-title" class="text-lg font-bold text-spms-ink">What you can do</h2>
        <div class="mt-3 grid gap-3 sm:grid-cols-2">
            @foreach($workspace['functions'] as $function)
                <a class="block rounded-lg border border-slate-200 bg-white p-4 hover:bg-spms-tint focus:outline-none focus:ring-2 focus:ring-spms-sky" href="{{ $function['url'] }}"><span class="font-semibold text-spms-navy">{{ $function['title'] }} →</span><span class="mt-1 block text-sm text-slate-600">{{ $function['text'] }}</span></a>
            @endforeach
        </div>
    </section>
    @if($workspace['reviews']->isNotEmpty())
        <section class="rounded-xl border border-slate-200 bg-white p-5" aria-labelledby="role-reviews-title">
            <h2 id="role-reviews-title" class="text-lg font-bold">Reviews assigned to me</h2>
            <p class="mt-2 text-sm text-slate-600">Open a plan to see the actions currently available. Approved commitments still need accomplishment, evidence validation and final performance review; AI does not give final approval.</p>
            <ul class="mt-3 space-y-3">
                @foreach($workspace['reviews'] as $review)
                    <li><a class="text-sm font-semibold text-blue-800 underline" href="{{ route('planning.show', $review) }}">{{ $review->level_label }} · {{ $review->employee?->name ?? $review->office->name }} · {{ $review->cycle->label }}</a></li>
                @endforeach
            </ul>
        </section>
    @endif
</section>
