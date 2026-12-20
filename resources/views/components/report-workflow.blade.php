@props(['report', 'type', 'displayLines' => null])
@php
    $correction = \App\Services\ReportCorrection::current($report);
    $campusReview = $report instanceof \App\Models\Opcr && $report->internalReviewOnly();
    $reportContext = app(\App\Services\ReportTargetContext::class)->display($report);
    $pcrCycle = app(\App\Services\PcrCompliance::class)->cycle($report);
    $reviewable = in_array($report->status, [$report::STATUS_SUBMITTED, $report::STATUS_RESUBMITTED], true);
    $canReview = $reviewable && ! Auth::user()->hasRole('Planning Officer') && Auth::user()->hasAnyRole(['Administrator', 'HR Head', 'Campus Director', 'Supervisor', 'Division Head', 'Unit Head']) && (int) $report->prepared_by !== (int) Auth::id() && (int) $report->employee_id !== (int) Auth::id();
    $movReview = app(\App\Services\TargetMovReview::class);
    $requiresMovReview = $report instanceof \App\Models\Ipcr && $movReview->required($report->officeTarget);
    $headApprovalOnly = $reviewable && $report instanceof \App\Models\Ipcr && $movReview->canApproveHeadReport(Auth::user(), $report);
    if ($canReview && Auth::user()->hasRole('Campus Director')) {
        $reportOffice = $report->commitmentPlan?->office ?? ($type === 'opcr' ? $report->office : $report->responsibleOffice());
        $canReview = app(\App\Services\TargetHierarchy::class)->isParentOfficeHead(Auth::user(), $reportOffice);
    }
    if ($report instanceof \App\Models\Ipcr && Auth::user()->hasRole('Campus Director') && ($report->office_target_id || $pcrCycle?->pcr_submission_due_at)) {
        $canReview = $headApprovalOnly;
    }
    $responsibleHead = $requiresMovReview && !$report->isApproved() && ! Auth::user()->hasRole('Planning Officer') && $movReview->canRate(Auth::user(), $report);
    $ratingMov = $responsibleHead || ($requiresMovReview && $headApprovalOnly) ? $movReview->submittedFile($report, requireCompletion: true) : null;
    $readyToRate = $ratingMov !== null;
    $organization = app(\App\Services\OrganizationalPcrReview::class);
    $organizationalReview = ($report instanceof \App\Models\Dpcr || $report instanceof \App\Models\Upcr)
        && isset($organization->context($report)['organizational_review']);
    $canReviewOrganization = $organizationalReview && $reviewable && $organization->canReview($report, Auth::user());
    if ($report->commitmentPlan?->isPlannerAssigned()) {
        $canReview = $reviewable && $report->commitmentPlan->isAssignedReviewer(Auth::user()) && $report->prepared_by !== Auth::id();
    }
    if ($campusReview && !$report->commitmentPlan?->isPlannerAssigned()) {
        $canReview = $reviewable && $report->internalReviewer()?->id === Auth::id()
            && $report->prepared_by !== Auth::id() && $report->office?->head_id !== Auth::id();
    }
    $directCampusReview = $campusReview && $canReview && !$report->commitmentPlan;
    $reviewSources = $canReviewOrganization ? $organization->sources($report) : collect();
    $ratingTargets = $directCampusReview ? $report->performanceTargets()->with('movs')->get() : $reviewSources->unique('office_target_id')->pluck('officeTarget');
@endphp
@if($report->isEditableBy(auth()->id()))
    <x-target-deadlines :form="$report" />
@endif
@if(!empty(array_filter($reportContext['goal_hierarchy'] ?? [])) || ($reportContext['strategic_program'] ?? null) || ($reportContext['program_outcome'] ?? null))
<section class="mb-4 space-y-3 rounded-lg border bg-white p-4 text-sm">
@foreach(['category' => 'Goal category', 'goal_title' => 'Strategic goal', 'objective' => 'Objective'] as $field => $label)
    @if(filled($reportContext['goal_hierarchy'][$field] ?? null))<div><h3 class="font-bold">{{ $label }}</h3><p class="mt-1 whitespace-pre-line">{{ $reportContext['goal_hierarchy'][$field] }}</p></div>@endif
@endforeach
@if(filled($reportContext['strategic_program'] ?? null))<div><h3 class="font-bold">Strategic Program</h3><p class="mt-1 whitespace-pre-line">{{ $reportContext['strategic_program'] }}</p></div>@endif
@if(filled($reportContext['program_outcome'] ?? null))<div><h3 class="font-bold">Program Outcome</h3><p class="mt-1 whitespace-pre-line">{{ $reportContext['program_outcome'] }}</p></div>@endif
@if($reportContext['paraphrased_at'] ?? null)<p class="text-xs text-gray-500">AI wording prepared for review. Compare with the source before submission.</p>@endif
</section>
@endif
@if($report->commitmentPlan)
    <div class="spms-alert rounded border border-blue-200 bg-blue-50 p-4" data-tone="info"><a class="font-semibold underline" href="{{ route('planning.show',$report->commitmentPlan) }}">Open commitment planning and its revision history</a><p>Commitments {{ $campusReview && $report->commitmentPlan->state === 'approved' ? 'confirmed' : $report->commitmentPlan->state }} · Final performance report {{ $report->status }}</p></div>
@endif
<section class="mt-6 rounded-lg border border-gray-200 bg-white p-5">

    @if($correction)
        @include('reports.correction')
    @endif
    @if($report->isEditableBy(Auth::id()))
        @php($evidenceIssues = app(\App\Services\ReportEvidence::class)->issues($report, $displayLines))
        @if($campusReview && !$report->commitmentPlan && !$report->internalReviewer())
            @php($evidenceIssues[] = 'Assign an independent Planning Officer as campus reviewer.')
        @endif
        @if($evidenceIssues)
        <div class="mb-4 rounded-lg border border-amber-200 bg-amber-50 p-4 text-sm text-amber-900"><h3 class="font-semibold">Before submission</h3><ul class="mt-2 list-disc space-y-1 pl-5">@foreach($evidenceIssues as $issue)<li>{{ $issue }}</li>@endforeach</ul>
        @if($report->commitmentPlan?->openAmendment())
            <a href="#amendment" class="mt-2 inline-block font-semibold underline">Open amendment</a>
        @elseif($correction && $correction['type'] === 'wording')
            <p>Keep the existing MOV. Only the report text needs correction.</p>
        @elseif($requiresMovReview)
            <a class="mt-2 inline-block font-semibold underline" href="{{ route('office-targets.show', $report->office_target_id) }}#target-movs">Open MOV submission</a>
        @elseif($campusReview && $report->commitmentPlan?->isPlannerAssigned())
            <p class="mt-2">The system includes validated evidence from the assigned offices and staff. Check the targets above for pending work.</p>
        @else
            <p class="mt-2">Select each target, answer its questions, and upload the related MOV files together for AI analysis. The combined evidence must demonstrate the full assigned target.</p>
        @endif</div>
        @endif
    @endif
    @if($errors->has('mov'))<p role="alert" class="mb-4 text-sm text-red-700">{{ $errors->first('mov') }}</p>@endif
    <div class="flex flex-col gap-4 border-b border-gray-100 pb-5 sm:flex-row sm:items-start sm:justify-between">
        <div class="min-w-0">
            <p class="text-xs font-bold uppercase tracking-wide text-gray-500">Review status</p>
            <p class="mt-1 text-lg font-bold capitalize text-spms-ink">{{ str_replace('_', ' ', $report->status) }}</p>
            @if($reviewable && $type === 'ipcr' && !$report->commitmentPlan && !$canReview && !$responsibleHead && !$headApprovalOnly && $pcrCycle?->pcr_submission_due_at)
                <p class="mt-2 text-sm text-slate-600">Reviewer ratings pending. Average = (Q + E + T) ÷ 3.</p>
            @endif
            <p class="mt-2 text-xs leading-5 text-gray-500">Last updated {{ $report->updated_at->format('M d, Y h:i A') }}<span class="mx-1">·</span>Resubmissions: {{ $report->resubmission_count }}</p>
        </div>
        <div class="flex flex-wrap items-center gap-2 self-start">
            @if($report->isEditableBy(Auth::id()))
                @unless($report->commitmentPlan || $correction)<a href="{{ route('report-workflow.edit', [$type, $report]) }}" class="inline-flex items-center justify-center rounded-md border border-gray-300 px-4 py-2 text-sm font-semibold">Edit report</a>@endunless
                <form method="POST" action="{{ route('report-workflow.submit', [$type, $report]) }}">@csrf @method('PATCH')
                    <button @disabled(!empty($evidenceIssues)) class="inline-flex items-center justify-center rounded-md bg-spms-navy px-4 py-2 text-sm font-semibold text-white disabled:opacity-50">{{ $report->status === $report::STATUS_RETURNED ? 'Resubmit' : ($campusReview ? 'Send for internal review' : 'Submit for review') }}</button>
                </form>
            @endif

        </div>
    </div>
    @if($organizationalReview ? $canReviewOrganization : ($requiresMovReview ? ($reviewable && ($responsibleHead || $headApprovalOnly)) : $canReview))
    <details id="return-corrections-{{ $type }}-{{ $report->id }}" class="mt-5 rounded-lg border border-amber-200 bg-amber-50 p-4" @if($errors->hasAny(['remarks','correction_type','revision_ipcr_id'])) open @endif>
        <summary class="cursor-pointer text-sm font-semibold text-amber-800">Return for correction</summary>
        <form method="POST" action="{{ route('report-workflow.return', [$type, $report]) }}" class="mt-4 space-y-3">@csrf @method('PATCH')
            <label class="block text-sm font-semibold">Reason for return
                <select name="correction_type" required class="mt-1 block w-full rounded-md border-gray-300">
                    <option value="">Select the correction needed</option>
                    @foreach(\App\Services\ReportCorrection::REASONS as $value => $label)
                        <option value="{{ $value }}" @selected(old('correction_type') === $value)>{{ $label }}</option>
                    @endforeach
                </select>
            </label>
            <x-input-error :messages="$errors->get('correction_type')" />
            <p class="text-sm">For wording only, the employee keeps the existing MOV. Specify the target and the exact change needed.</p>
            <x-input-label for="remarks-{{ $type }}-{{ $report->id }}" value="Required corrections"/>
            <textarea id="remarks-{{ $type }}-{{ $report->id }}" name="remarks" required rows="3" maxlength="5000" class="block w-full rounded-md border-gray-300" placeholder="Explain the missing or incorrect information.">{{ old('remarks') }}</textarea>
            <x-input-error :messages="$errors->get('remarks')" />
            @if($canReviewOrganization && $reviewSources->isNotEmpty())
                <label class="block text-sm font-semibold">MOV to revise
                    <select name="revision_ipcr_id" class="mt-1 block w-full rounded-md border-gray-300">
                        <option value="">Leave blank for wording only</option>
                        @foreach($reviewSources as $source)
                            <option value="{{ $source->id }}">{{ $source->officeTarget->title }} · {{ $source->employee?->name }}</option>
                        @endforeach
                    </select>
                </label>
            @endif
            <x-input-error :messages="$errors->get('revision_ipcr_id')" />
            <button type="submit" class="inline-flex rounded-md bg-amber-600 px-4 py-2 text-sm font-semibold text-white">Confirm return</button>
        </form>
    </details>
    @endif
    @if($responsibleHead && !$readyToRate)
        <p class="mt-4 text-sm text-amber-800">Waiting for the employee to upload MOV and mark the target complete.</p>
    @endif
    @if(isset($ratingMov->submission_context['reported_completed_value']) && ($ratingMov->analysis?->findings['reported_quantity_supported'] ?? null) === false)
        <p class="mt-4 text-sm text-amber-800">
            The MOV does not yet verify the full reported quantity.
            <a class="font-semibold underline" href="{{ route('office-targets.show', $report->office_target_id) }}#target-movs">Review the submitted MOV</a> before rating.
        </p>
    @endif
    @if(($directCampusReview || $canReviewOrganization) && $ratingTargets->isNotEmpty())
        <form method="POST" action="{{ $directCampusReview ? route('opcrs.review', $report) : route('report-workflow.approve', [$type, $report]) }}" class="mt-5 space-y-4">
            @csrf @method('PATCH')
            @foreach($ratingTargets as $ratingTarget)
                <fieldset class="rounded-lg border p-3">
                    <legend class="font-semibold">{{ $directCampusReview ? $ratingTarget->target : $ratingTarget->title }}</legend>
                    @if($directCampusReview)
                        <p>{{ $ratingTarget->success_indicator }}</p>
                        @foreach($ratingTarget->movs->where('uploaded_by', $report->prepared_by) as $file)
                            <a class="block underline" href="{{ route('movs.download', $file) }}">{{ $file->original_name }}</a>
                        @endforeach
                    @endif
                    <div class="grid gap-2 sm:grid-cols-3">
                        @foreach(['q' => 'Quality', 'e' => 'Efficiency', 't' => 'Timeliness'] as $key => $label)
                            <label class="text-sm">{{ $label }}<input name="target_ratings[{{ $ratingTarget->id }}][{{ $key }}]" type="number" min="0" max="5" step="0.01" required class="block w-full rounded-md border-gray-300"></label>
                        @endforeach
                    </div>
                    <label class="mt-2 block text-sm">Remarks<textarea name="target_ratings[{{ $ratingTarget->id }}][remarks]" maxlength="5000" class="block w-full rounded-md border-gray-300"></textarea></label>
                </fieldset>
            @endforeach
            <x-input-error :messages="$errors->get('target_ratings')" />
            <x-primary-button>{{ $directCampusReview ? 'Save review and ratings' : 'Save ratings and approve' }}</x-primary-button>
        </form>
    @elseif(!$campusReview && !$organizationalReview && ($requiresMovReview ? ($reviewable && $readyToRate) : $canReview))
        <form @if($requiresMovReview) id="ipcr-rating" @endif method="POST" action="{{ route('report-workflow.approve', [$type, $report]) }}" class="mt-5 space-y-4">@csrf @method('PATCH')
            @if(!$report->commitmentPlan && !$headApprovalOnly && $type === 'ipcr' && ($report->office_target_id || $pcrCycle?->pcr_submission_due_at))
                <fieldset class="space-y-4"
                    @if($requiresMovReview) x-data="{
                        busy: false, feedback: '', rationale: '',
                        async suggest(button) {
                            this.busy = true;
                            this.feedback = 'Preparing suggested ratings…';
                            this.rationale = '';
                            const form = button.form;
                            try {
                                const response = await fetch(button.dataset.url, {
                                    method: 'POST',
                                    headers: { Accept: 'application/json', 'X-CSRF-TOKEN': form.elements.namedItem('_token').value },
                                });
                                const result = await response.json();
                                if (!response.ok) {
                                    this.feedback = [409, 422, 503].includes(response.status) && result.message
                                        ? result.message : 'AI ratings are unavailable. You can enter ratings manually.';
                                    return;
                                }
                                const scores = Object.entries({ quality_rating: 'Q', efficiency_rating: 'E', timeliness_rating: 'T' });
                                this.feedback = 'AI suggested ' + scores.map(([name, label]) => {
                                    const field = form.elements.namedItem(name);
                                    if (field.value === '' && result[name] !== null) field.value = result[name];
                                    return label + ' ' + (result[name] ?? 'needs review');
                                }).join(' · ');
                                const remarks = form.elements.namedItem('rating_remarks');
                                if (remarks.value.trim() === '') {
                                    remarks.value = result.rationale;
                                } else if (remarks.value !== result.rationale) {
                                    this.rationale = result.rationale;
                                }
                            } catch {
                                this.feedback = 'AI ratings are unavailable. You can enter ratings manually.';
                            } finally {
                                this.busy = false;
                            }
                        },
                    }" @endif>
                    <legend class="text-base font-bold text-spms-ink">Reviewer ratings <span class="text-sm font-normal text-gray-500">(0–5)</span></legend>
                    @if($requiresMovReview)
                        <button type="button" data-url="{{ route('report-workflow.suggest-ratings', $report) }}" @click="suggest($el)" :disabled="busy" class="rounded-md border border-gray-300 px-4 py-2 text-sm font-semibold disabled:opacity-50">Suggest ratings with AI</button>
                        <p class="text-sm text-gray-600">AI uses the target criteria and findings from the submitted MOV. Review and edit the suggested scores and remarks before saving.</p>
                        <div aria-live="polite" class="space-y-1 text-sm text-gray-700"><p x-text="feedback"></p><p x-text="rationale"></p></div>
                    @endif
                    <div class="grid grid-cols-1 gap-4 sm:grid-cols-3">
                        @foreach(['quality_rating' => 'Quality (Q)', 'efficiency_rating' => 'Efficiency (E)', 'timeliness_rating' => 'Timeliness (T)'] as $field => $label)
                            <div>
                                <label for="{{ $field }}-{{ $type }}-{{ $report->id }}" class="block text-sm font-semibold text-gray-700">{{ $label }}</label>
                                <input id="{{ $field }}-{{ $type }}-{{ $report->id }}" name="{{ $field }}" type="number" min="0" max="5" step="0.01" required value="{{ old($field) }}" class="mt-2 block w-full rounded-md border-gray-300">
                                <x-input-error :messages="$errors->get($field)" class="mt-1" />
                            </div>
                        @endforeach
                    </div>
                    <p class="text-xs leading-5 text-gray-500">Average is calculated as (Q + E + T) ÷ 3 when approved.</p>
                    @if($pcrCycle?->pcr_submission_due_at)<p class="text-xs text-blue-800">Consider the PCR submission record below when assessing Timeliness (T).</p>@endif
                    <div>
                        <label for="rating-remarks-{{ $type }}-{{ $report->id }}" class="block text-sm font-semibold text-gray-700">Rating remarks</label>
                        <textarea id="rating-remarks-{{ $type }}-{{ $report->id }}" name="rating_remarks" rows="3" maxlength="5000" class="mt-2 block w-full rounded-md border-gray-300">{{ old('rating_remarks') }}</textarea>
                        <x-input-error :messages="$errors->get('rating_remarks')" class="mt-1" />
                    </div>
                </fieldset>
            @endif
            @if($report->commitmentPlan)
                <p class="text-sm">Validate the MOV and save the reviewer ratings for each target before approving this report.</p>
            @endif
            <div class="flex justify-end border-t border-gray-100 pt-4"><button class="inline-flex items-center justify-center rounded-md bg-spms-green px-5 py-2.5 text-sm font-semibold text-white">{{ $requiresMovReview && !$headApprovalOnly ? 'Save rating and approve IPCR' : 'Approve' }}</button></div>
        </form>
    @endif
    <x-pcr-compliance :report="$report" :type="$type" />
    @if($type === 'ipcr' && $report->average_rating !== null)
        <p class="mt-4 text-sm font-semibold">Reviewer ratings: Q {{ $report->quality_rating }} · E {{ $report->efficiency_rating }} · T {{ $report->timeliness_rating }} · Average {{ number_format($report->average_rating, 2) }}</p>
    @endif
    @if($report->statusHistories->isNotEmpty())
        <div class="mt-5 border-t pt-4"><h3 class="font-bold text-spms-ink">Activity history</h3>
            <ol class="mt-3 space-y-3">@foreach($report->statusHistories as $history)
                <li class="text-sm"><span class="font-semibold capitalize">{{ str_replace('_', ' ', $history->to_status) }}</span> by {{ $history->actor?->name ?? 'Deleted user' }}
                    <span class="text-gray-500">· {{ $history->created_at->format('M d, Y h:i:s A') }}</span>
                    @if($history->remarks)<p class="spms-alert mt-1 rounded bg-amber-50 p-2 text-gray-700" data-tone="warning">{{ $history->remarks }}</p>@endif
                </li>
            @endforeach</ol>
        </div>
    @endif
</section>
