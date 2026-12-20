<?php

namespace App\Services;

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

    public function allows(User $actor, EvaluationCycle $cycle, Office $office): bool
    {
        return DB::transactionLevel() > 0 && $this->actorId === $actor->id && $this->cycleId === $cycle->id
            && in_array($office->id, $this->officeIds, true);
    }
}
