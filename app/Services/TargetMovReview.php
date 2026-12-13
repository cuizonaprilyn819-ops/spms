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
    public const RETURNED = 'Planning Officer returned MOV';
    public const UPLOAD_LOCKED = 'The rating is finalized. MOV uploads are closed for this assignment.';

    public function finalizedTargetsFor(int $employeeId): Builder
    {
        return Ipcr::query()->select('office_target_id')
            ->where('employee_id', $employeeId)->where('status', Ipcr::STATUS_APPROVED)
            ->whereNotNull('office_target_id');
    }

    public function uploadsLocked(int $targetId, int $employeeId): bool
    {
        return $this->finalizedTargetsFor($employeeId)->where('office_target_id', $targetId)->exists();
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

    public function canDecide(User $reviewer, TargetMov $file, Office $office): bool
    {
        return $reviewer->id !== (int) $file->user_id
            && $this->canReviewOffice($reviewer, $office)
            && ! $this->isResponsibleHead($reviewer, $office, (int) $file->user_id);
    }

    public function canRate(User $reviewer, Ipcr $report): bool
    {
        return $reviewer->id !== (int) $report->employee_id && $reviewer->id !== (int) $report->prepared_by
            && $this->isResponsibleHead($reviewer, $report->employee?->office, (int) $report->employee_id);
    }

    public function isResponsibleHead(User $reviewer, ?Office $office, int $employeeId): bool
    {
        if ($office && (int) $office->head_id === $employeeId) {
            $office = $office->parentOffice;
        }

        return $office && ($office->head_id
            ? (int) $office->head_id === $reviewer->id
            : (int) $reviewer->office_id === $office->id && $reviewer->hasAnyRole(['Supervisor', 'Division Head', 'Unit Head', 'HR Head']));
    }

    public function latest(int $targetId, int $employeeId, int $officeId): ?TargetMov
    {
        $files = TargetMov::where('office_target_id', $targetId)->where('user_id', $employeeId)->where('office_id', $officeId);
        $newest = (clone $files)->latest('id')->first();
        $batch = $newest?->submission_context['batch_id'] ?? null;

        return $batch ? $files->where('submission_context->batch_id', $batch)->orderBy('id')->first() : $newest;
    }

    public function approvedEvidence(Ipcr $report, ?int $raterId = null): bool
    {
        return $this->approvedFile($report, $raterId) !== null;
    }

    public function approvedFile(Ipcr $report, ?int $raterId = null): ?TargetMov
    {
        $officeId = $report->employee?->office_id;
        $file = $officeId ? $this->latest($report->office_target_id, $report->employee_id, $officeId) : null;

        return $file && $this->approvalMatches($file, $raterId) ? $file : null;
    }

    public function approvalMatches(TargetMov $file, ?int $raterId = null): bool
    {
        if ($file->planningReview?->action !== self::APPROVED
            || ($raterId !== null && (int) $file->planningReview->actor_id === $raterId)
            || ! $this->filesAvailable($file)) {
            return false;
        }

        try {
            return ($file->planningReview->after['target_snapshot'] ?? null) == $this->snapshot($file);
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException) {
            return false;
        }
    }

    public function snapshot(TargetMov $file): array
    {
        return app(MovQuestions::class)->snapshot($file->employee, 'office:'.$file->office_target_id);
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
