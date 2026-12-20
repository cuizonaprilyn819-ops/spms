<?php

namespace App\Services;

use App\Models\{Ipcr, Mov, PlanningOutput, TargetMov};
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

class ReportEvidence
{
    /** A planning page can share its already fetched lines. Submission always reads fresh evidence. */
    public function issues(Model $report, ?Collection $displayLines = null): array
    {
        if ($report->commitmentPlan?->state === 'approved' && $report->commitmentPlan->openAmendment()) {
            return ['Resolve or withdraw the open amendment before submitting the final report. You may continue recording work.'];
        }
        if ($issues = app(ReportCorrection::class)->issues($report)) return $issues;
        if (($report instanceof \App\Models\Upcr || $report instanceof \App\Models\Dpcr) && ! $report->commitmentPlan
            && app(PcrTargetMatrix::class)->legacyTargets($report)->isNotEmpty()) {
            $organization = app(OrganizationalPcrReview::class);
            $sources = $organization->sources($report, useSnapshot: false);
            $revision = $organization->context($report)['organizational_review']['revision_ipcr_id'] ?? null;
            if ($revision && ! $sources->contains('id', $revision)) return ['Wait until the corrected child report has been rated and approved.'];
            return $sources->isNotEmpty() ? [] : ['An approved child report with a rated accomplishment is needed before submission.'];
        }
        if ($report instanceof Ipcr && $report->office_target_id) {
            $review = app(TargetMovReview::class);
            if ($review->required($report->officeTarget)) {
                $file = $review->submittedFile($report, requireCompletion: true);
                if (! $file) return ['Upload MOV and mark the target complete before submitting this IPCR to your office head.'];
                $issue = $review->completionIssue($file);

                return $issue ? [$issue] : [];
            }
            $files = TargetMov::with('analysis')->where('office_target_id', $report->office_target_id)->where('user_id', $report->employee_id)->get();
            return $this->check(ReportCorrection::revisedFiles($report, $files), 'Your assigned target');
        }
        $display = $report->commitmentPlan ? $displayLines?->keyBy('target.id') : null;
        $targets = $display?->pluck('target') ?? ($report->commitmentPlan ? $report->commitmentPlan->targets()->get() : $report->performanceTargets()->get());
        if ($targets->isEmpty()) return ['Add the report targets and upload MOV before submitting for review.'];
        if ($report->commitmentPlan?->isPlannerAssigned() && ! $report->commitmentPlan->agreed_at) {
            return ['Accept your assigned targets before submitting this report.'];
        }
        $issues = [];
        $rollup = $report->commitmentPlan?->isPlannerAssigned() && !($report instanceof Ipcr);
        if ($rollup) {
            $summaries = $display?->map(fn ($line) => $line['summary']) ?? app(CommitmentPlanning::class)->summaries($targets);
        } elseif ($display !== null && !$targets->contains('contributes_only', true)) {
            // A page also includes descendant and superseded MOV. Only current,
            // directly submitted files qualify for this specific report.
            $byTarget = $display->map(fn ($line) => $line['summary']['outputs']
                ->where('performance_target_id', $line['target']->id)
                ->when($report instanceof Ipcr, fn ($files) => $files->where('submitted_by', $report->employee_id)));
        } else {
            $query = $report->commitmentPlan ? PlanningOutput::query() : Mov::query();
            if ($report instanceof Ipcr) {
                $query->where($report->commitmentPlan ? 'submitted_by' : 'uploaded_by', $report->employee_id);
            }
            if ($report instanceof \App\Models\Opcr && !$report->commitmentPlan && $report->internalReviewOnly()) {
                $query->where('uploaded_by', $report->prepared_by);
            }
            $byTarget = $query->with('analysis')->whereIn('performance_target_id', $targets->pluck('id'))
                ->orderBy('id')->get()->groupBy('performance_target_id');
        }
        foreach ($targets as $target) {
            if ($rollup) {
                $outputs = $summaries[$target->id]['outputs'];
                if ($outputs->isEmpty() || $outputs->whereNull('validated_at')->isNotEmpty()) {
                    $issues[] = $target->target.': validate the supporting output on the responsible plan first.';
                }
                continue;
            }
            $files = ReportCorrection::revisedFiles($report, $byTarget->get($target->id, collect()));
            if ($report->commitmentPlan?->isPlannerAssigned() && $report instanceof Ipcr && $target->measurement === 'count') {
                $files = $files->first()?->submission_mode === 'cumulative' ? $files->sortByDesc('id')->take(1) : $files;
                if ($files->contains(fn ($file) => ! $file->analysis?->isReady() || ! ($file->analysis->findings['reported_quantity_supported'] ?? false)
                    || ! is_numeric($file->analysis->findings['verified_completed_value'] ?? null)
                    || $file->analysis->findings['verified_completed_value'] < $file->quantity)) {
                    $issues[] = $target->target.': AI must verify the complete reported quantity, including any claimed extra outputs.';
                    continue;
                }
            }
            $issues = [...$issues, ...$this->check($files, $target->target ?? $target->title ?? 'Target #'.$target->id)];
        }
        return $issues;
    }

    private function check($files, string $label): array
    {
        $files = $files->filter(function ($file) {
            $disk = $file instanceof Mov ? 'public' : 'local';
            $path = $file instanceof Mov ? $file->file_path : ($file instanceof PlanningOutput ? ($file->evidence['path'] ?? null) : $file->path);
            return $path && Storage::disk($disk)->exists($path) && Storage::disk($disk)->size($path) > 0;
        });
        if ($files->isEmpty()) return [$label.': upload MOV before submitting for review.'];
        if ($files->contains(function ($file) use ($files) {
            $analysis = $file->analysis;
            if (! $analysis?->isReady() || ! empty($analysis->findings['followup_questions']) || ($analysis->findings['supported'] ?? false) !== true || ($analysis->findings['satisfies_target'] ?? false) !== true) return false;
            $context = $file->submission_context ?? null;
            if (! ($context['batch_id'] ?? null)) return true;
            $ids = $analysis->findings['batch_evidence_ids'] ?? [];
            if (! $ids || ($analysis->findings['batch_id'] ?? null) !== $context['batch_id']) return false;
            foreach ($ids as $id) {
                $member = $files->firstWhere('id', $id);
                if (! $member || ! $member->analysis?->isReady() || ($member->submission_context['batch_id'] ?? null) !== $context['batch_id']) return false;
            }
            try {
                return app(MovQuestions::class)->snapshot($file instanceof Mov ? $file->uploadedBy : $file->employee, $context['target_snapshot']['target_ref']) === $context['target_snapshot'];
            } catch (\Throwable) {
                return false;
            }
        })) return [];
        return [$label.': MOV must complete AI analysis and satisfy the target. Review the findings, upload sufficient evidence, or retry analysis.'];
    }

    public function ensureReady(Model $report): void
    {
        if ($issues = $this->issues($report)) throw ValidationException::withMessages(['mov' => $issues]);
    }
}
