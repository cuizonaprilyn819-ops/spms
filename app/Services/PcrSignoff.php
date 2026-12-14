<?php

namespace App\Services;

use App\Models\CommitmentPlan;
use App\Models\User;
use App\Notifications\PlanningNotification;
use App\Notifications\ReportWorkflowNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PcrSignoff
{
    public const ROLES = ['Administrator', 'Planning Officer', 'Campus Director', 'HR Head', 'Supervisor', 'Division Head', 'Unit Head', 'HR'];

    public const TITLES = [
        'opcr' => ['Planning Officer', 'PMT Chairperson', 'University President'],
        'dpcr' => ['Campus Director', 'PMT Chairperson', 'University President'],
        'upcr' => ['College Dean', 'PMT representative', 'Campus Director'],
        'ipcr' => ['Program Chair', 'Optional reviewer', 'College Dean'],
    ];

    public function __construct(private CommitmentPlanning $planning, private PcrScoring $scoring) {}

    public function act(CommitmentPlan $plan, User $user, string $action, array $data): void
    {
        DB::transaction(function () use ($plan, $user, $action, $data) {
            $this->planning->lockRoot($plan);
            $plan = CommitmentPlan::lockForUpdate()->findOrFail($plan->id);
            $card = $plan->scorecard()->lockForUpdate()->firstOrFail();
            abort_unless($this->planning->organization->canView($user, $plan), 403);
            abort_unless((int) $data['revision'] === $plan->revision && (int) $data['version'] === $card->version, 409, 'This review has changed. Reload the scorecard.');
            abort_unless($plan->cycle->isOpen() && $plan->state === 'approved' && $card->stage !== 'approved', 422);
            $report = $plan->report()->lockForUpdate()->firstOrFail();
            $notes = $data['notes'] ?? null;
            $previous = $report->status;
            $oldStage = $card->stage;
            $this->scoring->checkLayout($card->layout, $plan->targets()->get());
            if ($action !== 'return' && $plan->targets()->where('needs_reconciliation', true)->exists()) {
                $this->fail('Reconcile the parent commitments before continuing.');
            }
            if ($action === 'submit') {
                abort_unless($report->isEditableBy($user->id) && $card->stage === 'preparation', 403);
                $report->status = $previous === 'returned' ? 'resubmitted' : 'submitted';
                if ($previous === 'returned') {
                    $report->resubmission_count++;
                }
                $report->submitted_at = now();
                $card->stage = 'assessment';
                app(PcrCompliance::class)->recordSubmission($report);
            } else {
                abort_unless($card->actorId() === $user->id && $user->hasAnyRole(PcrSignoff::ROLES) && ! in_array($user->id, [$plan->prepared_by, $plan->employee_id ?: $plan->office->head_id], true), 403);
                abort_unless(in_array($previous, ['submitted', 'resubmitted'], true), 422);
                if ($action === 'return') {
                    if (blank($notes)) {
                        $this->fail('State what the preparer needs to correct.');
                    }
                    $report->status = 'returned';
                    $report->returned_at = now();
                    $card->stage = 'preparation';
                    $card->assessment = null;
                } else {
                    abort_unless($action === $card->stage, 422);
                    $lines = $this->scoring->evidence($plan);
                    if ($action === 'assessment') {
                        $flags = $this->scoring->flags($lines, $plan);
                        if ($flags && blank($notes)) {
                            $this->fail('Document how the flagged discrepancies were reconciled.');
                        }
                        $card->assessment = $this->scoring->calculate($card->layout, $lines, $data['ratings'] ?? []) + [
                            'fingerprint' => $this->fingerprint($lines), 'flags' => $flags,
                            'assessor' => $user->id, 'notes' => $notes,
                        ];
                        $card->stage = $card->reviewer_id ? 'review' : 'approval';
                    } else {
                        if ($card->assessment['fingerprint'] !== $this->fingerprint($lines)) {
                            $this->fail('The evidence changed. Return this report for reassessment.');
                        }
                        if ($action === 'review') {
                            $card->stage = 'approval';
                        } else {
                            $card->stage = 'approved';
                            $report->status = 'approved';
                            $report->approved_by = $user->id;
                            $report->approved_at = now();
                            if ($plan->level === 'ipcr') {
                                $report->average_rating = round($card->assessment['total'], 2);
                            }
                        }
                    }
                }
            }
            if ($previous !== $report->status) {
                $report->save();
                $report->statusHistories()->create(['from_status' => $previous, 'to_status' => $report->status, 'remarks' => $notes, 'acted_by' => $user->id]);
            }
            $card->record($user, $action, $notes);
            $this->planning->event($plan, $user, 'Performance '.$action, [
                'revision' => $plan->revision, 'from' => $oldStage, 'to' => $card->stage, 'notes' => $notes,
                'snapshot' => $action === 'assessment' ? $card->assessment : null,
            ]);
            if ($next = $card->actorId()) {
                User::findOrFail($next)->notify(new PlanningNotification($plan, 'Your '.$card->stage.' is requested for '.strtoupper($plan->level).'.', route('scorecards.show', $plan)));
            } else {
                User::whereIn('id', array_filter([$plan->prepared_by, $plan->employee_id]))->get()->each
                    ->notify(new ReportWorkflowNotification(strtoupper($plan->level), $report, $report->status, $notes));
            }
        });
    }

    private function fingerprint(array $lines): string
    {
        return hash('sha256', json_encode($lines, JSON_THROW_ON_ERROR));
    }

    private function fail(string $message): never
    {
        throw ValidationException::withMessages(['scorecard' => $message]);
    }
}
