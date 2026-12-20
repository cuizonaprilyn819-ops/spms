<?php

namespace App\Services;

use App\Models\Ipcr;
use App\Models\Office;
use App\Models\OfficeTarget;
use App\Models\TargetMov;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Storage;

class TargetMovReview
{
    public const APPROVED = 'Planning Officer approved MOV';
    public const REVIEWED = 'Planning Officer completed MOV review';
    public const RETURNED = 'Planning Officer returned MOV';
    public const UPLOAD_LOCKED = 'The rating is finalized. MOV uploads are closed for this assignment.';
    public const UPLOAD_IN_REVIEW = 'This IPCR is awaiting review. You can upload revised MOV if your head returns it.';

    public function lockedTargetsFor(int $employeeId): Builder
    {
        return Ipcr::query()->select('office_target_id')
            ->where('employee_id', $employeeId)
            ->where(fn ($q) => $q->whereIn('status', [Ipcr::STATUS_SUBMITTED, Ipcr::STATUS_RESUBMITTED, Ipcr::STATUS_APPROVED])
                ->orWhere(fn ($returned) => $returned->where('status', Ipcr::STATUS_RETURNED)
                    ->where('target_context->correction->type', 'wording')))
            ->whereNotNull('office_target_id');
    }

    public function uploadsLocked(int $targetId, int $employeeId): bool
    {
        return $this->lockedTargetsFor($employeeId)->where('office_target_id', $targetId)->exists();
    }

    public function uploadIssue(int $targetId, int $employeeId): ?string
    {
        $status = $this->lockedTargetsFor($employeeId)->where('office_target_id', $targetId)->select('status')->value('status');

        return match ($status) {
            Ipcr::STATUS_APPROVED => self::UPLOAD_LOCKED,
            Ipcr::STATUS_RETURNED => 'This IPCR needs wording changes only. The original MOV is locked.',
            Ipcr::STATUS_SUBMITTED, Ipcr::STATUS_RESUBMITTED => self::UPLOAD_IN_REVIEW,
            default => null,
        };
    }

    public function required(?OfficeTarget $target): bool
    {
        return $target && $target->evaluation_cycle_id && ! $target->performance_target_id
            && ! $target->evaluationCycle?->planning_enabled;
    }

    public function canReviewOffice(User $reviewer, Office $office): bool
    {
        return $reviewer->hasRole('Planning Officer') && app(PlanningOrganization::class)->hasGrant($reviewer, $office);
    }

    public function canViewFile(User $user, TargetMov $file): bool
    {
        if ((int) $file->user_id === $user->id) return true;

        $target = $file->target;
        if (! $target) return false;
        if ($user->hasRole('Administrator')) {
            return ! $target->performance_target_id && $target->offices()->whereKey($file->office_id)->exists();
        }
        if ($user->hasAnyRole(['Campus Director', 'Planning Officer']) && (int) $target->created_by === $user->id) return true;

        $office = $target->offices()->find($file->office_id);
        return $office && (in_array((int) $office->id, app(TargetHierarchy::class)->managedOfficeIds($user), true)
            || $this->canReviewOffice($user, $office));
    }

    public function canDecide(User $reviewer, TargetMov $file, Office $office): bool
    {
        return $reviewer->id !== (int) $file->user_id
            && $this->canReviewOffice($reviewer, $office)
            && ! $this->isResponsibleHead($reviewer, $office, (int) $file->user_id);
    }

    public function approvedReport(TargetMov $file): ?Ipcr
    {
        return Ipcr::where('office_target_id', $file->office_target_id)
            ->where('employee_id', $file->user_id)->where('status', Ipcr::STATUS_APPROVED)
            ->whereNotNull('approved_by')->whereNotNull('approved_at')->first();
    }

    public function canRate(User $reviewer, Ipcr $report): bool
    {
        return ! $reviewer->hasRole('Campus Director')
            && $reviewer->id !== (int) $report->employee_id && $reviewer->id !== (int) $report->prepared_by
            && $this->isResponsibleHead($reviewer, $report->responsibleOffice(), (int) $report->employee_id);
    }

    public function canApproveHeadReport(User $director, Ipcr $report): bool
    {
        return $director->hasRole('Campus Director')
            && $director->id !== (int) $report->employee_id && $director->id !== (int) $report->prepared_by
            && app(TargetHierarchy::class)->isParentOfficeHead($director, $report->responsibleOffice())
            && ((int) $report->responsibleOffice()?->head_id === (int) $report->employee_id
                || User::officeHeads()->whereKey($report->employee_id)->exists());
    }

    public function isResponsibleHead(User $reviewer, ?Office $office, int $employeeId): bool
    {
        if ($reviewer->id === $employeeId) {
            return false;
        }
        if ($office && (int) $office->head_id === $employeeId) {
            $office = $office->parentOffice;
        }

        return $office && (int) $reviewer->office_id === $office->id && ($office->head_id
            ? (int) $office->head_id === $reviewer->id
            : $reviewer->hasAnyRole(['Supervisor', 'Division Head', 'Unit Head', 'HR Head']));
    }

    public function latest(int $targetId, int $employeeId, int $officeId): ?TargetMov
    {
        $files = TargetMov::where('office_target_id', $targetId)->where('user_id', $employeeId)->where('office_id', $officeId);
        $newest = (clone $files)->latest('id')->first();
        $batch = $newest?->submission_context['batch_id'] ?? null;

        return $batch ? $files->where('submission_context->batch_id', $batch)->orderBy('id')->first() : $newest;
    }

    public function completionIssue(?TargetMov $file): ?string
    {
        if (! $file) {
            return 'Submit MOV before marking this target complete.';
        }

        $returned = Ipcr::where('office_target_id', $file->office_target_id)->where('employee_id', $file->user_id)
            ->where('status', Ipcr::STATUS_RETURNED)->first(['target_context', 'returned_at']);
        if ($returned && (ReportCorrection::current($returned)['type'] ?? null) !== 'wording') {
            $context = json_decode($returned->getRawOriginal('target_context') ?? 'null', true) ?? [];
            $previousId = $context['submitted_mov_id'] ?? null;
            if ($previousId ? $file->id <= $previousId : $file->created_at->lt($returned->returned_at ?? $file->created_at)) {
                return 'Upload revised MOV with your updated total before marking this target complete.';
            }
        }

        $filesFirst = ($file->submission_context['flow'] ?? null) === 'files-first';
        if (! $filesFirst && ! config('spms.ai.enabled')) {
            return null;
        }

        $analysis = $file->analysis;
        $findings = $analysis?->findings ?? [];
        if ($analysis?->status === 'failed') {
            return 'MOV analysis failed. Review the message below before marking this target complete.';
        }
        if (! $analysis?->isReady()) {
            return 'Wait for MOV analysis before marking this target complete.';
        }
        if (! empty($findings['unreadable_evidence'])) {
            return 'AI could not read the MOV. Upload a clearer image before marking this target complete.';
        }
        if (! empty($findings['followup_questions'])) {
            return 'Answer the MOV follow-up questions before marking this target complete.';
        }
        if (empty($findings['supported']) || empty($findings['satisfies_target'])
            || (isset($file->submission_context['reported_completed_value']) && empty($findings['reported_quantity_supported']))) {
            return 'Upload evidence that supports the target and your reported quantity before marking it complete.';
        }

        return null;
    }

    public function hasSubmittedEvidence(Ipcr $report, bool $requireCompletion = false): bool
    {
        return $this->submittedFile($report, $requireCompletion) !== null;
    }

    public function submittedFile(Ipcr $report, bool $requireCompletion = false): ?TargetMov
    {
        $officeId = $report->responsibleOffice()?->id;
        $context = json_decode($report->getRawOriginal('target_context') ?? 'null', true) ?? [];
        $submittedId = ReportCorrection::wordingOnly($report) || in_array($report->status, [Ipcr::STATUS_SUBMITTED, Ipcr::STATUS_RESUBMITTED, Ipcr::STATUS_APPROVED], true)
            ? ($context['submitted_mov_id'] ?? null) : null;
        $file = null;
        if ($officeId && $report->office_target_id) {
            $file = $submittedId
                ? TargetMov::where('office_id', $officeId)->where('office_target_id', $report->office_target_id)
                    ->where('user_id', $report->employee_id)->find($submittedId)
                : $this->latest($report->office_target_id, $report->employee_id, $officeId);
        }

        if ($requireCompletion && ! $report->officeTarget?->assignedEmployees()
            ->whereKey($report->employee_id)->wherePivotNotNull('completed_at')->exists()) {
            return null;
        }

        return $file && $this->filesAvailable($file) ? $file : null;
    }

    public function filesAvailable(TargetMov $file): bool
    {
        $disk = Storage::disk('local');

        $files = app(EvidenceFiles::class)->group($file);

        return $files->isNotEmpty() && $files->every(
            fn (TargetMov $member) => $disk->exists($member->path) && $disk->size($member->path) > 0,
        );
    }
}
