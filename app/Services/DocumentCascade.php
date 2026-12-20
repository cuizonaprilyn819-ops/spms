<?php

namespace App\Services;

use App\Models\CommitmentPlan;
use App\Models\EvaluationCycle;
use App\Models\Office;
use App\Models\TargetDocument;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/** A transaction-local permission for automatic child plans, never a general planning grant. */
final class DocumentCascade
{
    private function __construct(
        private int $actorId,
        private int $cycleId,
        public readonly int $rootId,
        public readonly array $officeIds,
        public readonly ?int $delegatingPlanId = null,
    ) {}

    public static function forDocument(TargetDocument $document, User $actor): ?self
    {
        if (!$document->workspace_office_id) return null;
        $workspace = app(OpcrWorkspace::class);
        $workspace->authorize($actor, $document);
        $document->evaluationCycle->ensurePcrCreationOpen();
        return new self($actor->id, $document->evaluation_cycle_id, $document->workspace_office_id,
            $workspace->officeIds($document->workspaceOffice));
    }

    public static function forOfficeHead(CommitmentPlan $plan, User $actor): self
    {
        abort_unless(DB::transactionLevel() > 0 && !$plan->employee_id && $plan->level !== 'ipcr'
            && $plan->isPlannerAssigned() && $plan->belongsToActiveRecipient($actor)
            && $actor->organizationalReportType() && $plan->office->assignmentReportType() === $actor->organizationalReportType(), 403);

        return new self($actor->id, $plan->evaluation_cycle_id, $plan->office_id, [$plan->office_id], $plan->id);
    }

    public function allows(User $actor, EvaluationCycle $cycle, Office $office): bool
    {
        return DB::transactionLevel() > 0 && $this->actorId === $actor->id && $this->cycleId === $cycle->id
            && in_array($office->id, $this->officeIds, true);
    }
}
