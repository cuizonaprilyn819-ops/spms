@props(['target'])
@php
    $user = Auth::user();
    $canSubmit = $target->assignedEmployees()->whereKey($user->id)->exists() && $target->offices()->whereKey($user->office_id)->exists();
    $managed = app(\App\Services\TargetHierarchy::class)->managedOfficeIds($user);
    $movReview = app(\App\Services\TargetMovReview::class);
    $uploadIssue = $canSubmit ? $movReview->uploadIssue($target->id, $user->id) : null;
    $uploadsLocked = $uploadIssue !== null;
    $requiresMovReview = $movReview->required($target);
    $planningOffices = $requiresMovReview && $user->hasRole('Planning Officer')
        ? $target->offices->filter(fn ($office) => $movReview->canReviewOffice($user, $office))->modelKeys()
        : [];
    $reviewOffices = array_unique([...$managed, ...$planningOffices]);
    $canReview = $target->offices->whereIn('id', $reviewOffices)->isNotEmpty();
    $isDirector = $user->hasAnyRole(['Campus Director', 'Planning Officer']) && (int) $target->created_by === (int) $user->id;
@endphp
@if($canSubmit || $canReview || $isDirector)
@php
    $submissions = app(\App\Services\TargetMovSubmissions::class)->forTarget($target, $user, $isDirector, $canReview, $reviewOffices);
    $submitterIds = $submissions->getCollection()->pluck('file.user_id')->push($user->id)->unique();
    $reports = $requiresMovReview ? \App\Models\Ipcr::where('office_target_id', $target->id)
        ->whereIn('employee_id', $submitterIds)->get()->keyBy('employee_id') : collect();
    $assignments = $requiresMovReview ? $target->assignedEmployees()->whereKey($submitterIds)->get()->keyBy('id') : collect();
    $ownReport = $reports->get($user->id);
@endphp
<section id="target-movs" class="mt-6 rounded-lg border border-gray-200 bg-white p-6 shadow-sm" data-action-plain>
    <h2 class="text-lg font-bold text-spms-ink">Means of Verification (MOV)</h2>
    @if(session('mov_status'))<p role="status" class="mt-3 text-sm text-green-700">{{ session('mov_status') }}</p>@endif
    @if($errors->any())<div role="alert" class="mt-4 rounded-lg border border-red-200 bg-red-50 p-3 text-sm text-red-700">@foreach($errors->all() as $error)<p>{{ $error }}</p>@endforeach</div>@endif
    @if($uploadsLocked)
        <p class="mt-3 text-sm text-gray-700">{{ $uploadIssue }}</p>
        @if($ownReport && \App\Services\ReportCorrection::wordingOnly($ownReport))
            <a href="{{ route('ipcrs.show', $ownReport) }}#report-correction" class="spms-button spms-button-secondary mt-2">Correct IPCR wording</a>
        @endif
        @if($ownReport && in_array($ownReport->status, [\App\Models\Ipcr::STATUS_SUBMITTED, \App\Models\Ipcr::STATUS_RESUBMITTED], true))
            <a href="{{ route('ipcrs.show', $ownReport) }}" class="spms-button spms-button-secondary mt-2">View submitted IPCR</a>
        @endif
    @elseif($canSubmit)
    @php
        $assignment = $assignments->get($user->id) ?? $target->assignedEmployees()->whereKey($user->id)->first();
        $latestMov = $assignment->pivot->accepted_at ? $movReview->latest($target->id, $user->id, $user->office_id) : null;
        $returned = $ownReport?->status === \App\Models\Ipcr::STATUS_RETURNED
            || ($requiresMovReview && $latestMov?->planningReview?->action === \App\Services\TargetMovReview::RETURNED);
        $completionIssue = $latestMov && !$assignment->pivot->completed_at ? $movReview->completionIssue($latestMov) : null;
    @endphp
    @unless($assignment->pivot->accepted_at)<form method="POST" action="{{ route('office-targets.accept', $target) }}" class="mt-3">@csrf @method('PATCH')<button class="rounded-lg border px-4 py-2">Accept assignment</button></form>@endunless
    @if($requiresMovReview && $assignment->pivot->accepted_at && !$assignment->pivot->completed_at)
        <a href="{{ $ownReport ? route('ipcrs.show', $ownReport) : route('ipcrs.create', ['office_target_id' => $target->id]) }}" class="spms-button spms-button-secondary mt-3">{{ $ownReport ? 'Open my IPCR draft' : 'Prepare my IPCR draft' }}</a>
    @endif
    @if($assignment->pivot->completed_at)
        @if($requiresMovReview)
            @php($ownSubmitted = $ownReport && in_array($ownReport->status, [$ownReport::STATUS_SUBMITTED, $ownReport::STATUS_RESUBMITTED], true))
            <p class="mt-3 text-sm text-green-700">{{ $ownSubmitted ? 'Target marked complete. Your IPCR is awaiting reviewer approval.' : 'Target marked complete. Submit your IPCR for approval.' }}</p>
            <a href="{{ $ownReport ? route('ipcrs.show', $ownReport) : route('ipcrs.create', ['office_target_id' => $target->id]) }}" class="spms-button spms-button-secondary mt-2">{{ $ownSubmitted ? 'View submitted IPCR' : ($ownReport ? 'Open my IPCR' : 'Prepare my IPCR') }}</a>
        @else
            <p class="mt-3 text-sm text-green-700">You marked this target complete. The evaluator will rate your work afterward.</p>
        @endif
    @elseif($latestMov && !$completionIssue && !config('spms.ai.enabled') && ($latestMov->submission_context['flow'] ?? null) !== 'files-first')
        <form method="POST" action="{{ route('target-movs.complete', $target) }}" class="mt-4">
            @csrf @method('PATCH')
            <x-primary-button>Mark My Target Complete</x-primary-button>
            <p class="mt-2 text-xs text-gray-500">Reports your completion to your supervisor and the assigning Campus Director.</p>
        </form>
    @endif
    @if($returned && $completionIssue)<p class="mt-3 text-sm text-amber-800">{{ $completionIssue }}</p>@endif
    @if($assignment->pivot->accepted_at)
    @if(config('spms.ai.enabled'))
    <a href="{{ route('movs.create', ['office_target_id' => $target->id]) }}" class="mt-4 inline-flex min-h-11 items-center rounded-lg bg-spms-navy px-4 py-2 text-sm font-semibold text-white">{{ $returned ? 'Upload revised MOV' : 'Upload MOV files' }}</a>
    <p class="mt-2 text-xs text-gray-600">Attach files first. AI analyzes the evidence, then asks only for missing details before preparing your report summary.</p>
    @else
    <form method="POST" action="{{ route('target-movs.store', $target) }}" enctype="multipart/form-data" class="mt-4 space-y-3">
        @csrf
        @if($assignment->pivot->allocated_target_value !== null && !$assignment->pivot->completed_at)
        <label for="completed-value" class="block text-sm font-semibold">Total completed so far ({{ $target->unit_of_measure }})</label>
        <input id="completed-value" name="completed_value" type="number" min="0" step="0.01" max="9999999999.99" value="{{ old('completed_value', $assignment->pivot->completed_value ?? 0) }}" required class="block w-full rounded-lg border-gray-300">
        <p class="text-xs text-gray-500">Your allocation: {{ $assignment->pivot->allocated_target_value }}. Enter the cumulative total, not an additional amount. After submitting your MOV, mark the target complete when your work is finished. Evaluation takes place afterward.</p>
        <x-input-error :messages="$errors->get('completed_value')" />
        @endif
        <x-input-label for="accomplishment" value="Accomplishment Details" />
        <textarea id="accomplishment" name="accomplishment" rows="3" required maxlength="5000" class="block w-full rounded-lg border-gray-300" placeholder="Describe the work completed for this target.">{{ old('accomplishment') }}</textarea>
        <x-input-error :messages="$errors->get('accomplishment')" />
        <x-input-label for="mov-file" value="Supporting File" />
        <input id="mov-file" type="file" name="files[]" multiple accept="{{ \App\Support\MovUpload::IMAGE_ACCEPT }}" required class="block w-full text-sm" onchange="this.setCustomValidity(this.files.length > 20 ? 'Select a maximum of 20 images.' : Array.from(this.files).reduce((sum, file) => sum + file.size, 0) > 35 * 1024 * 1024 ? 'Select up to 35 MB per batch.' : ''); this.reportValidity();">
        <p class="text-xs text-gray-500">JPEG, PNG, and WebP images only. Up to 20 images per submission, 10 MB per image and 35 MB total.</p>
        <x-input-error :messages="$errors->get('files')" />
        @foreach ($errors->get('files.*') as $fileErrors)
            <x-input-error :messages="$fileErrors" />
        @endforeach
        <x-primary-button>{{ $returned ? 'Upload revised MOV' : 'Submit MOV' }}</x-primary-button>
    </form>
    @endif
    @endif
    @endif
    <div class="mt-5 space-y-4">
        @forelse($submissions as $submission)
            @php($mov = $submission['file'])
            @php($reviewOffice = $target->offices->find($mov->office_id))
            @php($report = $reports->get($mov->user_id))
            <details class="rounded-lg border border-gray-200 p-4" open>
                <summary class="cursor-pointer text-sm font-semibold text-spms-ink">
                    Latest submission
                    <span class="font-normal text-gray-600">· {{ $mov->employee->name }} · {{ $mov->created_at->format('M d, Y h:i A') }} · {{ $submission['files']->count() }} {{ Str::plural('file', $submission['files']->count()) }}</span>
                </summary>
                @if(($mov->submission_context['flow'] ?? null) !== 'files-first')
                    <p class="mt-2 whitespace-pre-line text-sm">{{ $mov->accomplishment }}</p>
                @endif
                @foreach($submission['files'] as $file)
                    <x-mov-preview :mov="$file" />
                @endforeach
                @if($report?->isApproved() && $report->approved_by && $report->approved_at)
                    <x-target-mov-planning-review :file="$submission['review']" :report="$report" :can-decide="$reviewOffice && $movReview->canDecide($user, $mov, $reviewOffice)" />
                @elseif($requiresMovReview && $movReview->isResponsibleHead($user, $reviewOffice, (int) $mov->user_id))
                    @php($completed = $assignments->get($mov->user_id)?->pivot->completed_at)
                    @php($submitted = $report && in_array($report->status, [$report::STATUS_SUBMITTED, $report::STATUS_RESUBMITTED], true))
                    @if($completed && $submitted && $movReview->canRate($user, $report) && $movReview->hasSubmittedEvidence($report, requireCompletion: true))
                        <a href="{{ route('ipcrs.show', $report) }}#ipcr-rating" class="mt-3 inline-flex min-h-11 items-center rounded-lg bg-spms-navy px-4 py-2 font-semibold text-white">Rate it</a>
                    @elseif(!$completed)
                        <p class="mt-3 text-sm text-amber-800">Waiting for the employee to mark the target complete.</p>
                    @elseif(!$submitted)
                        <p class="mt-3 text-sm text-amber-800">Target marked complete by {{ $mov->employee->name }}. Waiting for IPCR submission.</p>
                    @elseif($movReview->canRate($user, $report))
                        <p class="mt-3 text-sm text-amber-800">IPCR submitted. Rating requires the supporting MOV files to be available.</p>
                    @endif
                @endif
                @if(!$report?->isApproved() && $submission['review']->planningReview?->action === \App\Services\TargetMovReview::RETURNED)
                    <p class="mt-3 text-sm font-semibold text-amber-800">Returned for revision</p>
                    <p class="mt-1 whitespace-pre-line text-sm">{{ $submission['review']->planningReview->after['reason'] ?? '' }}</p>
                @endif
                @if($requiresMovReview && $submission['review']->planningReview)
                    <details class="mt-4">
                        <summary class="cursor-pointer text-sm font-semibold text-spms-navy">AI findings</summary>
                        <x-evidence-analysis :evidence="$submission['review']" :poll="false" :actions="false" />
                    </details>
                @else
                    <x-evidence-analysis :evidence="$submission['review']" :actions="!$uploadsLocked" />
                @endif
            </details>
        @empty
            <p class="text-sm text-gray-500">No MOV submitted yet.</p>
        @endforelse
    </div>
    <div class="mt-4">{{ $submissions->links() }}</div>
</section>
@endif
