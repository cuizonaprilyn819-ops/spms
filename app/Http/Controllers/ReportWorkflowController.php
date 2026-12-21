<?php

namespace App\Http\Controllers;

use App\Services\ReportCorrection;

use App\Models\Dpcr;
use App\Models\Ipcr;
use App\Models\Office;
use App\Models\Opcr;
use App\Models\Upcr;
use App\Models\User;
use App\Notifications\ReportWorkflowNotification;
use App\Services\CommitmentPlanning;
use App\Services\IpcrRatingAi;
use App\Services\PcrCompliance;
use App\Services\PlanningOrganization;
use App\Services\TargetConflictReview;
use App\Services\TargetMovReview;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class ReportWorkflowController extends Controller
{
    private const MODELS = ['opcr' => Opcr::class, 'dpcr' => Dpcr::class, 'upcr' => Upcr::class, 'ipcr' => Ipcr::class];

    public function edit(Request $request, string $type, int $report): View
    {
        $form = $this->report($type, $report);
        $this->authorizePreparingOffice($request, $form);
        ReportCorrection::restrictEdit($form);
        abort_unless($form->isEditableBy($request->user()->id), 403);

        $targetContext = app(\App\Services\ReportTargetContext::class)->display($form);
        return view('reports.edit', compact('form', 'type', 'targetContext'));
    }

    public function update(Request $request, string $type, int $report): RedirectResponse
    {
        $form = $this->report($type, $report);
        $this->authorizePreparingOffice($request, $form);
        ReportCorrection::restrictEdit($form);
        abort_if($form->commitmentPlan, 422, 'Edit commitments through Commitment Planning; approved revisions are preserved.');
        abort_unless($form->isEditableBy($request->user()->id), 403);
        $data = $request->validate([
            'title' => [$form instanceof Upcr ? 'exclude' : 'required', 'string', 'max:255'],
            'strategic_program' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'program_outcome' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'success_indicators' => ['nullable', 'string', 'max:5000'],
            'targets' => ['nullable', 'string', 'max:5000'],
        ]);
        DB::transaction(function () use ($form, $data, $request) {
            $locked = $form->newQuery()->whereKey($form->id)->lockForUpdate()->firstOrFail();
            ReportCorrection::restrictEdit($locked);
            abort_unless($locked->isEditableBy($request->user()->id), 403);
            $context = app(\App\Services\ReportTargetContext::class)->display($locked);
            $source = app(\App\Services\ReportTargetContext::class)->source($locked);
            foreach (['strategic_program', 'program_outcome'] as $field) if (array_key_exists($field, $data)) $context[$field] = $data[$field];
            $before = $locked->toArray();
            $locked->fill(collect($data)->except(['strategic_program', 'program_outcome'])->all());
            $locked->forceFill(['target_context' => json_encode([...$context, 'source' => $source], JSON_THROW_ON_ERROR)])->save();
            \App\Models\WorkflowAudit::record($locked, 'Report target wording reviewed and edited', $before, $locked->toArray());
        });

        return back()->with('status', strtoupper($type).' changes saved.');
    }

    public function paraphrase(Request $request, string $type, int $report, \App\Services\TargetDocumentAi $ai): RedirectResponse
    {
        $form = $this->report($type, $report);
        $this->authorizePreparingOffice($request, $form);
        ReportCorrection::restrictEdit($form);
        abort_if($form->commitmentPlan, 422, 'Edit commitments through Commitment Planning.');
        abort_unless($form->isEditableBy($request->user()->id), 403);
        $source = app(\App\Services\ReportTargetContext::class)->source($form);
        // Manual reports may supply missing source labels through the edit form first.
        $context = app(\App\Services\ReportTargetContext::class)->display($form);
        foreach (['strategic_program', 'program_outcome'] as $field) if (! trim($source[$field] ?? '')) $source[$field] = $context[$field] ?? null;
        try {
            if ($form instanceof Upcr || $form instanceof Dpcr) {
                $source = app(\App\Services\OrganizationalPcrReview::class)->draftSource($form, app(\App\Services\PcrTargetMatrix::class)->legacyTargets($form)) + $source;
                if (! filled($source['success_indicators'])) $source['success_indicators'] = $form->success_indicators;
            }
            $wording = $ai->reportWording($source, officeSummary: $form instanceof Upcr || $form instanceof Dpcr);
            DB::transaction(function () use ($form, $source, $wording, $request) {
                $locked = $form->newQuery()->whereKey($form->id)->lockForUpdate()->firstOrFail();
                ReportCorrection::restrictEdit($locked);
                abort_unless($locked->isEditableBy($request->user()->id), 403);
                abort_if($locked->updated_at->ne($form->updated_at), 409, 'The report changed during AI preparation. Reload and retry.');
                $before = $locked->toArray();
                $saved = json_decode($locked->getRawOriginal('target_context') ?? 'null', true) ?? [];
                $locked->forceFill(['success_indicators' => $wording['success_indicators'], 'targets' => $locked instanceof Ipcr ? $wording['success_indicators'] : $locked->targets, 'target_context' => json_encode([...$saved, ...$wording, 'source' => $source, 'paraphrased_at' => now()->toIso8601String()], JSON_THROW_ON_ERROR)])->save();
                \App\Models\WorkflowAudit::record($locked, 'AI report wording prepared for review', $before, $locked->toArray());
            });
        } catch (\RuntimeException $exception) {
            return back()->withErrors(['paraphrase' => $exception->getMessage()]);
        }
        return back()->with('status', 'Program, outcome and success indicator paraphrased. Review all wording against the original source before submission.');
    }

    public function wording(Request $request, string $type, int $report, ReportCorrection $corrections): RedirectResponse
    {
        $form = $this->report($type, $report);
        DB::transaction(function () use ($form, $request, $corrections) {
            $current = $form->newQuery()->lockForUpdate()->findOrFail($form->id);
            $this->authorizePreparingOffice($request, $current);
            abort_unless($current->isEditableBy($request->user()->id), 403);
            if ($plan = $current->commitmentPlan) {
                $organization = app(PlanningOrganization::class);
                abort_unless($organization->canView($request->user(), $plan) && $organization->canPrepare($request->user(), $plan), 403);
                abort_unless($plan->cycle->isOpen() && $plan->state === 'approved', 422);
            }
            $corrections->save($current, $request->all());
        });

        return back()->with('status', 'Changes saved. Review the statement and click Resubmit.');
    }

    public function submit(Request $request, string $type, int $report): RedirectResponse
    {
        $form = $this->report($type, $report);
        $this->authorizePreparingOffice($request, $form);
        if ($plan = $form->commitmentPlan) {
            abort_unless(app(PlanningOrganization::class)->canView($request->user(), $plan), 403);
            abort_unless(app(PlanningOrganization::class)->canPrepare($request->user(), $plan), 403);
            abort_unless($plan->state === 'approved' && ! $plan->targets()->where('needs_reconciliation', true)->exists(), 422, 'Approve and reconcile commitments before submitting the performance report.');
        }
        abort_unless($form->isEditableBy($request->user()->id), 403);
        if ($form instanceof Opcr && !$form->commitmentPlan && $form->internalReviewOnly() && !$form->internalReviewer()) {
            throw \Illuminate\Validation\ValidationException::withMessages(['mov' => 'Assign a separate Planning Officer as the campus reviewer before sending this report.']);
        }
        $from = $form->status;
        $to = $from === $form::STATUS_RETURNED ? $form::STATUS_RESUBMITTED : $form::STATUS_SUBMITTED;
        // Commit the submission and its in-app notices together, including on resubmission.
        $reviewer = DB::transaction(function () use ($form, $to, $from, $request, $type) {
            $this->transition($form, $to, $request->user()->id, null, [
                'resubmission_count' => $from === $form::STATUS_RETURNED ? $form->resubmission_count + 1 : $form->resubmission_count,
            ]);
            if ($form->status === Opcr::STATUS_FINALIZED) {
                return null;
            }
            $form->unsetRelation('commitmentPlan');
            $reviewers = $this->reviewers($form);
            $assigned = $form->commitmentPlan?->isPlannerAssigned();
            if ($assigned && $reviewers->isEmpty()) {
                throw \Illuminate\Validation\ValidationException::withMessages(['reviewer' => 'A separate reviewer is required. Ask your office to check the assigned reviewer.']);
            }
            $reviewers->each->notify(new ReportWorkflowNotification(strtoupper($type), $form, $to));

            return $assigned ? $reviewers->first()->name : null;
        });
        if ($form->status === Opcr::STATUS_FINALIZED) {
            return back()->with('status', 'OPCR finalized after internal review.');
        }
        if (config('spms.target_assistance.enabled') && ! $form->commitmentPlan) {
            DB::afterCommit(fn () => app(TargetConflictReview::class)->scan($form->fresh(), $request->user(), true, true));
        }

        return back()->with('status', strtoupper($type).' '.$to.' for review.'.($reviewer ? ' We notified '.$reviewer.'.' : ''));
    }

    public function returnForCorrection(Request $request, string $type, int $report): RedirectResponse
    {
        $form = $this->report($type, $report);
        $review = app(\App\Services\TargetMovReview::class);
        if ($form instanceof Ipcr && $review->required($form->officeTarget)) {
            abort_unless(! $request->user()->hasRole('Planning Officer')
                && ($review->canRate($request->user(), $form) || $review->canApproveHeadReport($request->user(), $form)), 403);
        } else {
            $this->authorizeReviewer($request, $form);
        }
        abort_unless(in_array($form->status, [$form::STATUS_SUBMITTED, $form::STATUS_RESUBMITTED], true), 422);
        $organization = app(\App\Services\OrganizationalPcrReview::class);
        $organizational = ($form instanceof Dpcr || $form instanceof Upcr) && isset($organization->context($form)['organizational_review']);
        if ($organizational) abort_unless($organization->canReview($form, $request->user()), 403);
        $data = $request->validate([
            'remarks' => ['required', 'string', 'max:5000'],
            'correction_type' => ['required', 'in:wording,mov,both'],
            'revision_ipcr_id' => ['nullable', 'integer', 'min:1'],
        ]);
        $reason = $data['correction_type'];
        abort_if(isset($data['revision_ipcr_id']) && !$organizational, 422);
        if (isset($data['revision_ipcr_id']) && $reason === 'wording') {
            throw \Illuminate\Validation\ValidationException::withMessages(['revision_ipcr_id' => 'Leave the MOV selection blank for wording changes only.']);
        }
        if ($organizational && in_array($reason, ['mov','both'], true) && !isset($data['revision_ipcr_id'])) {
            throw \Illuminate\Validation\ValidationException::withMessages(['revision_ipcr_id' => 'Choose the employee MOV that needs revision.']);
        }
        $data['remarks'] = ReportCorrection::REASONS[$reason].' — '.$data['remarks'];
        $this->transition($form, $form::STATUS_RETURNED, $request->user()->id, $data['remarks'], ['returned_at' => now(), '_correction_type' => $reason, '_revision_ipcr_id' => $data['revision_ipcr_id'] ?? null]);
        $form->preparedBy?->notify(new ReportWorkflowNotification(strtoupper($type), $form, 'returned for correction', $data['remarks']));

        return back()->with('status', strtoupper($type).' returned to the employee for correction.');
    }

    /** Pre-planning campus reports have no commitment lines. Review their own targets together. */
    public function reviewCampus(Request $request, Opcr $opcr): RedirectResponse
    {
        DB::transaction(function () use ($request, $opcr) {
            $form = Opcr::whereKey($opcr->id)->lockForUpdate()->firstOrFail();
            abort_unless(!$form->commitmentPlan && $form->internalReviewOnly()
                && $form->internalReviewer()?->is($request->user()), 403);
            abort_unless($form->evaluationCycle->isOpen() && in_array($form->status, ['submitted', 'resubmitted'], true), 422);
            app(\App\Services\ReportEvidence::class)->ensureReady($form);
            $targets = $form->performanceTargets()->whereNull('commitment_plan_id')->lockForUpdate()->get();
            abort_if($targets->isEmpty() || $targets->contains('needs_reconciliation', true), 422);
            $scores = $request->validate([
                'target_ratings' => ['required', 'array:'.$targets->pluck('id')->implode(','), 'size:'.$targets->count()],
                'target_ratings.*' => ['required', 'array:q,e,t,remarks'],
                'target_ratings.*.q' => ['required', 'numeric', 'min:0', 'max:5'],
                'target_ratings.*.e' => ['required', 'numeric', 'min:0', 'max:5'],
                'target_ratings.*.t' => ['required', 'numeric', 'min:0', 'max:5'],
                'target_ratings.*.remarks' => ['nullable', 'string', 'max:5000'],
            ])['target_ratings'];
            foreach ($targets as $target) {
                abort_if($target->evaluations()->exists(), 422, 'An existing score must be reconciled before this review.');
                $score = $scores[$target->id];
                $average = \App\Models\Evaluation::computeAverage($score['q'], $score['e'], $score['t']);
                $target->evaluations()->create([
                    'employee_id' => $form->prepared_by, 'rated_by' => $request->user()->id,
                    'quality_rating' => $score['q'], 'efficiency_rating' => $score['e'], 'timeliness_rating' => $score['t'],
                    'remarks' => $score['remarks'] ?? null, 'rating' => $average,
                    'computed_rating' => \App\Models\Evaluation::computeRating($average, $target->weight),
                    'adjectival_rating' => \App\Models\Evaluation::adjectivalRating($average),
                ]);
            }
            app(\App\Services\PcrDecisions::class)->recordCampusCompletion($form, $request->user()->id);
        });

        return back()->with('status', 'Review and ratings saved. Campus OPCR finalized.');
    }

    public function approve(Request $request, string $type, int $report): RedirectResponse
    {
        $form = $this->report($type, $report);
        abort_if($form instanceof Opcr && $form->internalReviewOnly(), 403, 'Campus OPCRs finalize automatically after internal review.');
        abort_if($request->user()->hasRole('Planning Officer') && !$form->commitmentPlan?->isAssignedReviewer($request->user()), 403, 'Only the designated reviewer may approve this report.');
        $movReview = app(\App\Services\TargetMovReview::class);
        $headApprovalOnly = $form instanceof Ipcr && $movReview->canApproveHeadReport($request->user(), $form);
        if ($form instanceof Ipcr && $movReview->required($form->officeTarget)) {
            abort_unless($headApprovalOnly || $movReview->canRate($request->user(), $form), 403, 'Only the responsible office head can rate this IPCR.');
        } else {
            $this->authorizeReviewer($request, $form);
        }
        abort_unless(in_array($form->status, [$form::STATUS_SUBMITTED, $form::STATUS_RESUBMITTED], true), 422);
        $ratings = [];
        $organization = app(\App\Services\OrganizationalPcrReview::class);
        if (($form instanceof Dpcr || $form instanceof Upcr) && isset($organization->context($form)['organizational_review'])) {
            abort_unless($organization->canReview($form, $request->user()), 403);
            $targets = $organization->sources($form)->pluck('office_target_id')->unique()->values();
            abort_if($targets->isEmpty(), 422, 'The child reports need to be submitted again before rating.');
            $input = $request->validate(['target_ratings' => ['required', 'array:'.$targets->implode(',')],
                'target_ratings.*.q' => ['required', 'numeric', 'min:0', 'max:5'], 'target_ratings.*.e' => ['required', 'numeric', 'min:0', 'max:5'],
                'target_ratings.*.t' => ['required', 'numeric', 'min:0', 'max:5'], 'target_ratings.*.remarks' => ['nullable', 'string', 'max:5000']]);
            abort_unless($targets->diff(array_keys($input['target_ratings']))->isEmpty(), 422, 'Rate every target with an approved child accomplishment.');
            $ratings['_organizational_ratings'] = collect($input['target_ratings'])->map(fn ($rating) => [
                ...$rating, 'average' => round(($rating['q'] + $rating['e'] + $rating['t']) / 3, 2),
            ])->all();
        }
        $pcrCycle = app(PcrCompliance::class)->cycle($form);
        if (!$form->commitmentPlan && ! $headApprovalOnly && $form instanceof Ipcr && ($form->office_target_id || $pcrCycle?->pcr_submission_due_at)) {
            abort_if($request->user()->hasRole('Campus Director'), 403, 'Rate office heads through Evaluations after approval.');
            abort_if((int) $form->employee_id === (int) $request->user()->id, 403, 'You cannot rate your own IPCR.');
            $ratings = $request->validate([
                'quality_rating' => ['required', 'numeric', 'min:0', 'max:5'],
                'efficiency_rating' => ['required', 'numeric', 'min:0', 'max:5'],
                'timeliness_rating' => ['required', 'numeric', 'min:0', 'max:5'],
                'rating_remarks' => ['nullable', 'string', 'max:5000'],
            ]);
            $assignment = DB::table('office_target_employee')->where('office_target_id', $form->office_target_id)->where('user_id', $form->employee_id)->first();
            $actual = $assignment ? (float) ($assignment->completed_value ?? ($assignment->completed_at ? $assignment->allocated_target_value : 0)) : 0;
            if ($form->office_target_id && $actual <= 0) {
                $ratings['quality_rating'] = $ratings['efficiency_rating'] = $ratings['timeliness_rating'] = 0;
            }
            $ratings['average_rating'] = round(((float) $ratings['quality_rating'] + (float) $ratings['efficiency_rating'] + (float) $ratings['timeliness_rating']) / 3, 2);
        }
        $this->transition($form, $form::STATUS_APPROVED, $request->user()->id, null, ['approved_by' => $request->user()->id, 'approved_at' => now(), ...$ratings]);
        $form->preparedBy?->notify(new ReportWorkflowNotification(strtoupper($type), $form, 'approved'));
        if ($form instanceof Ipcr && (int) $form->employee_id !== (int) $form->prepared_by) {
            $form->employee?->notify(new ReportWorkflowNotification('IPCR', $form, 'approved'));
        }
        if ($form instanceof Ipcr && $form->office_target_id && $movReview->canRate($request->user(), $form)) {
            $campus = $form->responsibleOffice()?->campus;
            if ($campus !== null) {
                User::role('Campus Director')
                    ->whereNotIn('id', array_filter([$request->user()->id, $form->employee_id, $form->prepared_by]))
                    ->whereHas('office', fn ($office) => $office->where('campus', $campus))
                    ->get()->each->notify(new ReportWorkflowNotification('IPCR', $form, 'approved'));
            }
        }
        if ($form instanceof Ipcr && $movReview->required($form->officeTarget) && ($file = $movReview->submittedFile($form))) {
            User::role('Planning Officer')->whereKeyNot($file->user_id)->get()
                ->filter(fn ($officer) => $file->employee?->office && $movReview->canReviewOffice($officer, $file->employee->office))
                ->each->notify(new \App\Notifications\TargetMovReviewNotification($file));
        }
        if ($form instanceof Dpcr || $form instanceof Upcr) {
            $office = $form->commitmentPlan?->office ?? Office::find($this->officeId($form));
            if ($office) {
                User::role('Planning Officer')->whereKeyNot($request->user()->id)->get()
                    ->filter(fn ($planner) => app(PlanningOrganization::class)->hasGrant($planner, $office))
                    ->each->notify(new ReportWorkflowNotification(strtoupper($type), $form, 'ready for Planning Officer review'));
            }
        }

        return back()->with('status', strtoupper($type).' approved successfully.');
    }

    public function suggestRatings(Request $request, Ipcr $report, TargetMovReview $review, IpcrRatingAi $ai): JsonResponse
    {
        $user = $request->user();
        abort_unless(! $user->hasRole('Planning Officer') && $review->required($report->officeTarget) && $review->canRate($user, $report), 403);
        abort_unless(in_array($report->status, [Ipcr::STATUS_SUBMITTED, Ipcr::STATUS_RESUBMITTED], true), 422);
        $file = $review->submittedFile($report, requireCompletion: true);
        abort_unless($file, 422, 'Upload MOV and mark the target complete before requesting ratings.');

        $assignment = $report->officeTarget->assignedEmployees()->whereKey($report->employee_id)->first()?->pivot;
        $completed = (float) ($assignment?->completed_value ?? ($assignment?->completed_at ? $assignment->allocated_target_value : 0));
        abort_unless($completed > 0, 422, 'The assignment has no recorded completion. SPMS applies zero when the rating is saved.');

        try {
            $suggestion = $ai->suggest($file, $completed);
        } catch (ConnectionException) {
            abort(503, 'AI could not prepare ratings. You can retry or enter ratings manually.');
        } catch (\RuntimeException $exception) {
            abort(422, $exception->getMessage());
        }

        $current = $report->fresh();
        abort_unless($current && $report->updated_at->eq($current->updated_at)
            && $review->canRate($user, $current) && $review->submittedFile($current, requireCompletion: true)?->id === $file->id, 409,
            'The report or submitted MOV changed. Reload the report before requesting ratings.');

        return response()->json($suggestion)->header('Cache-Control', 'no-store, private');
    }

    private function report(string $type, int $id): Model
    {
        abort_unless(isset(self::MODELS[$type]), 404);

        return self::MODELS[$type]::with(['preparedBy', 'statusHistories.actor'])->findOrFail($id);
    }

    private function transition(Model $form, string $to, int $actor, ?string $remarks, array $extra = []): void
    {
        DB::transaction(function () use ($form, $to, $actor, $remarks, $extra): void {
            $movReview = app(\App\Services\TargetMovReview::class);
            $reviewTarget = in_array($to, ['submitted', 'resubmitted', 'approved', 'returned'], true) && $form instanceof Ipcr && $form->office_target_id
                ? \App\Models\OfficeTarget::whereKey($form->office_target_id)->lockForUpdate()->firstOrFail() : null;
            $campus = $form instanceof Opcr && $form->commitmentPlan && $form->internalReviewOnly();
            if ($form->commitmentPlan) app(CommitmentPlanning::class)->lockRoot($form->commitmentPlan);
            $current = $form->newQuery()->whereKey($form->id)->lockForUpdate()->firstOrFail();
            if (in_array($to, ['submitted', 'resubmitted'])) {
                abort_unless($current->isEditableBy($actor), 403);
                abort_unless($current->status === $form->status, 409, 'Refresh the report before submitting.');
                app(\App\Services\ReportEvidence::class)->ensureReady($current);
                $extra['submitted_at'] = $current->submitted_at ?? now();
            } elseif (in_array($to, ['approved', 'returned'])) {
                abort_unless(in_array($current->status, ['submitted', 'resubmitted']), 422);
                abort_unless($current->resubmission_count === $form->resubmission_count, 409, 'Review the latest submission first.');
                if ($to === 'approved' && ($plan = $current->commitmentPlan)) {
                    $targets = $plan->targets()->with('evaluations')->get();
                    $summaries = app(CommitmentPlanning::class)->summaries($targets);
                    abort_if($targets->isEmpty() || !$plan->cycle->isOpen() || $plan->state !== 'approved', 422);
                    if ($plan->isPlannerAssigned()) app(\App\Services\ReportEvidence::class)->ensureReady($current);
                    foreach ($targets as $target) {
                        $scores = $target->evaluations->where('employee_id', $plan->responsibleUserId())->whereNotNull('rating');
                        abort_if($target->needs_reconciliation || $summaries[$target->id]['outputs']->whereNull('validated_at')->isNotEmpty()
                            || $scores->isEmpty(), 422, 'Validate supporting outputs and record reviewer ratings before final approval.');
                    }
                }
            }
            $revision = $extra['_revision_ipcr_id'] ?? null;
            $reason = $extra['_correction_type'] ?? null;
            unset($extra['_correction_type']);
            if ($to === 'returned' && $reason) {
                app(ReportCorrection::class)->start($current, $reason, $remarks, $revision);
            }
            $organizationalRatings = $extra['_organizational_ratings'] ?? null;
            unset($extra['_revision_ipcr_id'], $extra['_organizational_ratings']);
            if (($current instanceof Dpcr || $current instanceof Upcr) && ! $current->commitmentPlan) {
                $organization = app(\App\Services\OrganizationalPcrReview::class);
                $context = $organization->context($current);
                if (in_array($to, ['submitted', 'resubmitted'], true) && app(\App\Services\PcrTargetMatrix::class)->legacyTargets($current)->isNotEmpty()) {
                    $context['organizational_review'] = ['source_ipcr_ids' => $organization->sources($current, useSnapshot: false)->modelKeys()];
                    $current->forceFill(['target_context' => json_encode($context, JSON_THROW_ON_ERROR)])->save();
                }
                if ($revision) {
                    $organization->reopenMov($current, $revision, $actor, $remarks);
                    $context['organizational_review']['revision_ipcr_id'] = $revision;
                    $current->forceFill(['target_context' => json_encode($context, JSON_THROW_ON_ERROR)])->save();
                }
                if ($organizationalRatings !== null) {
                    $targets = $organization->sources($current)->pluck('office_target_id')->unique();
                    $ratedTargetIds = collect(array_keys($organizationalRatings));
                    abort_unless($targets->diff($ratedTargetIds)->isEmpty() && $ratedTargetIds->diff($targets)->isEmpty(), 422, 'The child reports changed. Reopen the review to refresh the target list.');
                    $context['organizational_review']['ratings'] = $organizationalRatings;
                    $current->forceFill(['target_context' => json_encode($context, JSON_THROW_ON_ERROR)])->save();
                }
            }
            if ($movReview->required($reviewTarget) && $to === 'returned' && $reason !== 'wording') {
                $context = json_decode($current->getRawOriginal('target_context') ?? 'null', true) ?? [];
                $officeId = $current->responsibleOffice()?->id;
                if (! isset($context['submitted_mov_id']) && $officeId) {
                    $context['submitted_mov_id'] = $movReview->latest($reviewTarget->id, $current->employee_id, $officeId)?->id;
                    $current->forceFill(['target_context' => json_encode($context, JSON_THROW_ON_ERROR)])->save();
                }
                DB::table('office_target_employee')->where('office_target_id', $reviewTarget->id)
                    ->where('user_id', $current->employee_id)->update(['completed_at' => null, 'updated_at' => now()]);
            } elseif ($movReview->required($reviewTarget) && $to !== 'returned') {
                $submittedMov = $movReview->submittedFile($current, requireCompletion: true);
                abort_unless($submittedMov, 422, 'Upload MOV and mark the target complete before sending this IPCR for approval.');
                if ($to !== 'approved') {
                    $context = json_decode($current->getRawOriginal('target_context') ?? 'null', true) ?? [];
                    $context['submitted_mov_id'] = $submittedMov->id;
                    $context['submitted_accomplishment'] = ReportCorrection::fields($current, 'office-'.$reviewTarget->id)['statement']
                        ?? ($submittedMov->analysis?->isReady() ? $submittedMov->analysis->statement : $submittedMov->accomplishment);
                    $context['submitted_evidence_remarks'] = $submittedMov->analysis?->evidenceRemarks() ?? '';
                    $current->forceFill(['target_context' => json_encode($context, JSON_THROW_ON_ERROR)])->save();
                }
            }
            $from = $current->status;
            $form->setRawAttributes($current->getAttributes(), true);
            $form->update(['status' => $to, ...$extra]);
            if ($to === 'returned' && ($campus || $current->commitmentPlan?->isPlannerAssigned())) {
                $current->commitmentPlan->events()->create([
                    'actor_id' => $actor, 'action' => \App\Services\PcrDecisions::RETURNED, 'data' => [],
                ]);
            }
            if (in_array($to, ['submitted', 'resubmitted'])) {
                app(PcrCompliance::class)->recordSubmission($form);
            }
            $form->statusHistories()->create(['from_status' => $from, 'to_status' => $to, 'remarks' => $remarks, 'acted_by' => $actor]);
            if ($campus && in_array($to, ['submitted', 'resubmitted'], true)) {
                $form->unsetRelation('commitmentPlan');
                app(\App\Services\PcrDecisions::class)->finalizeCampus($form);
            }
        });
    }

    private function authorizeReviewer(Request $request, Model $form): void
    {
        $user = $request->user();
        if ($form instanceof Opcr && $form->internalReviewOnly() && !$form->commitmentPlan?->isPlannerAssigned()) {
            abort_unless($form->internalReviewer()?->is($user) && $form->prepared_by !== $user->id
                && $form->office?->head_id !== $user->id, 403);
            return;
        }
        if ($form->commitmentPlan?->isPlannerAssigned()) {
            $plan = $form->commitmentPlan;
            abort_unless($plan->isAssignedReviewer($user) && $form->prepared_by !== $user->id && $form->employee_id !== $user->id, 403);
            abort_unless($plan->state === 'approved' && !$plan->targets()->where('needs_reconciliation', true)->exists(), 422);
            return;
        }
        abort_if($user->hasRole('Planning Officer'), 403, 'Planning Officers review reports after office-head approval.');
        if ($user->hasRole('Campus Director')) {
            $office = $form->commitmentPlan?->office ?? Office::find($this->officeId($form));
            abort_unless(app(\App\Services\TargetHierarchy::class)->isParentOfficeHead($user, $office), 403);
        }
        abort_if((int) $form->prepared_by === $user->id || (int) $form->employee_id === $user->id, 403, 'You cannot review your own report.');
        if ($plan = $form->commitmentPlan) {
            abort_unless(app(PlanningOrganization::class)->canView($user, $plan), 403);
            $officeHead = app(\App\Services\TargetMovReview::class)->isResponsibleHead($user, $plan->office, (int) $plan->prepared_by);
            if ($user->secondaryOfficeAppointment) {
                $reviewOffice = $officeHead ? $plan->office_id : $plan->office->parent_office_id;
                abort_unless((int) $user->office_id === (int) $reviewOffice, 403);
            }
            abort_unless(($officeHead || $plan->reviewer_id === $user->id) && $plan->prepared_by !== $user->id && $plan->employee_id !== $user->id, 403);
            abort_unless($plan->state === 'approved' && ! $plan->targets()->where('needs_reconciliation', true)->exists(), 422, 'Commitments need approval or reconciliation.');

            return;
        }
        abort_unless($user->hasAnyRole(['Administrator', 'HR Head', 'Campus Director', 'Supervisor', 'Division Head', 'Unit Head']), 403);
        if ($user->hasAnyRole(['Supervisor', 'Division Head', 'Unit Head'])) {
            $office = Office::find($this->officeId($form));
            $reviewOfficeId = $this->reviewOfficeId($form, $office);
            abort_unless($user->office_id && (int) $user->office_id === (int) $reviewOfficeId, 403);
            $headId = Office::find($reviewOfficeId)?->head_id;
            abort_if($headId && (int) $headId !== $user->id, 403);
        }
    }

    private function reviewers(Model $form)
    {
        if ($form instanceof Opcr && $form->internalReviewOnly()) {
            return User::whereKey($form->internalReviewer()?->id)->whereKeyNot($form->prepared_by)->get();
        }
        if ($form->commitmentPlan?->isPlannerAssigned()) {
            return User::whereKey($form->commitmentPlan->reviewer_id)->whereKeyNot($form->prepared_by)->get();
        }
        $office = Office::find($this->officeId($form));
        $officeId = $this->reviewOfficeId($form, $office);
        $reportingOfficeIds = $office ? app(PlanningOrganization::class)->ancestors($office) : [];
        $reportingHeadIds = \App\Models\Office::whereIn('id', $reportingOfficeIds)->whereNotNull('head_id')->pluck('head_id')->all();
        $assignedReviewerId = $form->commitmentPlan?->reviewer_id;

        return User::query()->whereNotIn('id', array_filter([$form->prepared_by, $form->employee_id]))->where(function ($query) use ($form, $officeId, $reportingOfficeIds, $reportingHeadIds, $assignedReviewerId): void {
            if ($officeId) {
                $query->where(fn ($q) => $q->withRoleAtOffice($officeId, ['Supervisor', 'Division Head', 'Unit Head']));
            }
            if ($officeId && ($form instanceof Dpcr || $form instanceof Upcr || ($form instanceof Ipcr && $form->office_target_id))) {
                $query->orWhereIn('users.id', Office::whereKey($officeId)->select('head_id'));
            }
            $query->orWhere(fn ($q) => $q->whereHas('roles', fn ($r) => $r->where('name', 'Campus Director'))
                ->where(fn ($offices) => $offices->whereIn('office_id', $reportingOfficeIds)->orWhereIn('id', $reportingHeadIds)));
            $query->orWhereHas('roles', fn ($r) => $r->where('name', 'HR Head'));
            if ($assignedReviewerId) $query->orWhere('users.id', $assignedReviewerId);
        })->get()->filter(fn ($person) => ! $person->hasRole('Planning Officer')
            && (! $form->commitmentPlan || app(PlanningOrganization::class)->canView($person, $form->commitmentPlan)));
    }

    private function officeId(Model $form): ?int
    {
        return $form instanceof Opcr ? $form->office_id : $form->responsibleOffice()?->id;
    }

    private function authorizePreparingOffice(Request $request, Model $form): void
    {
        $user = $request->user();
        abort_if($user->secondaryOfficeAppointment && (int) $user->office_id !== (int) $this->officeId($form), 403, 'Switch to the office recorded on this report.');
    }

    private function reviewOfficeId(Model $form, ?Office $office): ?int
    {
        if ($form instanceof Upcr || $form instanceof Dpcr
            || ($office && (int) $office->head_id === (int) $form->prepared_by)) {
            return $office?->parent_office_id;
        }

        return $office?->id;
    }
}
