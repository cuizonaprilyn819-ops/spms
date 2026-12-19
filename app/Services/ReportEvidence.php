<?php

namespace App\Services;

use App\Models\{Ipcr, Mov, PlanningOutput, TargetMov};
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

class ReportEvidence
{
    public function issues(Model $report): array
    {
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
            return $this->check($files, 'Your assigned target');
        }
        $targets = $report->commitmentPlan ? $report->commitmentPlan->targets()->get() : $report->performanceTargets()->get();
        if ($targets->isEmpty()) return ['Add the report targets and upload MOV before submitting for review.'];
        if ($report->commitmentPlan?->isPlannerAssigned() && ! $report->commitmentPlan->agreed_at) {
            return ['Accept your assigned targets before submitting this report.'];
        }
        $issues = [];
        foreach ($targets as $target) {
            if ($report->commitmentPlan?->isPlannerAssigned() && !($report instanceof Ipcr)) {
                $summary = app(CommitmentPlanning::class)->summary($target);
                if ($summary['outputs']->isEmpty() || $summary['outputs']->whereNull('validated_at')->isNotEmpty()) {
                    $issues[] = $target->target.': validate the supporting output on the responsible plan first.';
                }
                continue;
            }
            $files = $report->commitmentPlan
                ? PlanningOutput::with('analysis')->where('performance_target_id', $target->id)->when($report instanceof Ipcr, fn ($q) => $q->where('submitted_by', $report->employee_id))->get()
                : Mov::with('analysis')->where('performance_target_id', $target->id)->when($report instanceof Ipcr, fn ($q) => $q->where('uploaded_by', $report->employee_id))->get();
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
