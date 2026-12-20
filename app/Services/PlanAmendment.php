<?php

namespace App\Services;

use App\Models\CommitmentPlan;
use App\Models\PerformanceTarget;
use App\Models\PlanningEvent;
use App\Models\User;
use App\Notifications\PlanningNotification;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/** Requests are immutable planning events. Only the reviewer can publish a change. */
class PlanAmendment
{
    public const REQUESTED = 'Amendment requested';
    public const RETURNED = 'Amendment returned';
    public const APPROVED = 'Amendment approved';
    public const WITHDRAWN = 'Amendment withdrawn';
    public const ACTIONS = [self::REQUESTED, self::RETURNED, self::APPROVED, self::WITHDRAWN];

    public function __construct(private CommitmentPlanning $planning) {}

    public static function canRequest(CommitmentPlan $plan, User $user): bool
    {
        return $plan->belongsToActiveRecipient($user) && $user->id !== $plan->reviewer_id
            && (!$plan->isPlannerAssigned() || $plan->agreed_at)
            && ($plan->level !== 'opcr' || $plan->report->internalReviewOnly());
    }

    public static function canDecide(CommitmentPlan $plan, User $user): bool
    {
        return $plan->reviewer_id === $user->id && $plan->responsibleUserId() !== $user->id
            && (!$plan->isPlannerAssigned() || $plan->isAssignedReviewer($user))
            && (!$user->hasRole('Campus Director') || app(TargetHierarchy::class)->isParentOfficeHead($user, $plan->office));
    }

    // Only conflict checks use proposed values. Reporting and MOV continue to use the active row.
    public static function preview(CommitmentPlan $plan, Collection $lines): Collection
    {
        if ($plan->state !== 'approved' || $plan->lastAmendment?->action !== self::REQUESTED) {
            return $lines;
        }
        $data = $plan->lastAmendment->data;

        return $lines->map(fn ($line) => $line->id === $data['target_id']
            ? (clone $line)->fill($data['proposed']) : $line);
    }

    public function handle(CommitmentPlan $plan, User $user, string $action, array $input): string
    {
        return DB::transaction(function () use ($plan, $user, $action, $input) {
            $this->planning->lockRoot($plan);
            $plan = CommitmentPlan::lockForUpdate()->findOrFail($plan->id);
            $report = $plan->report()->lockForUpdate()->firstOrFail();
            $plan->setRelation('report', $report);
            $pending = $plan->openAmendment();
            $request = in_array($action, ['amend', 'resubmit-amendment', 'withdraw-amendment'], true);
            abort_unless($request ? self::canRequest($plan, $user) : self::canDecide($plan, $user), 403);
            abort_unless($plan->cycle->isOpen() && $plan->cycle->planning_enabled && $plan->state === 'approved'
                && $report->status === 'draft', 422, 'Only active commitments before report submission can be amended.');
            if ($action === 'amend') {
                if ($pending) $this->fail('Resolve the open amendment before proposing another.');
                $id = Validator::make($input, ['target_id' => 'required|integer'])->validate()['target_id'];
            } else {
                if (!$pending || $pending->id !== (int) ($input['event_id'] ?? 0)) {
                    $this->fail('This request has changed. Refresh the plan to see its current status.');
                }
                $data = $pending->data;
                $id = $data['target_id'];
                abort_unless($request ? $user->id === $data['requester_id'] : $user->id !== $data['requester_id'], 403);
                if ($action !== 'withdraw-amendment' && $pending->action !== ($request ? self::RETURNED : self::REQUESTED)) {
                    $this->fail('This amendment is no longer waiting for that action.');
                }
            }
            $url = route('planning.show', $plan).'#amendment';
            if ($action === 'withdraw-amendment') {
                $this->planning->event($plan, $user, self::WITHDRAWN, $data);
                $plan->reviewer->notify(new PlanningNotification($plan, 'The amendment was withdrawn. The original commitment remains active.', $url));
                return 'Amendment withdrawn.';
            }
            if ($action === 'return-amendment') {
                $remarks = Validator::make($input, ['remarks' => 'required|string|max:5000'])->validate()['remarks'];
                $this->planning->event($plan, $user, self::RETURNED, [...$data, 'remarks' => $remarks]);
                User::findOrFail($data['requester_id'])->notify(new PlanningNotification($plan, 'Amendment returned for correction. '.$remarks, $url));
                return 'Amendment returned for correction.';
            }
            $target = $plan->targets()->lockForUpdate()->find($id);
            if (!$target || $target->needs_reconciliation || $target->evaluations()->exists()) {
                $this->fail('Choose a current, reconciled target without a recorded rating.');
            }
            $before = $this->values($target);
            if ($pending && ($data['revision'] !== $plan->revision || $data['original'] != $before)) {
                $this->fail('The original target changed. Withdraw the request and review the current target.');
            }
            if ($request) {
                $values = Validator::make($input, [
                    'target' => 'required|string|max:255',
                    'quantity' => $target->measurement === 'count' ? ['required','numeric','min:0.01','max:99999999.99', $target->whole_numbers ? 'integer' : 'decimal:0,2'] : 'prohibited',
                    'weight' => 'required|numeric|decimal:0,2|min:0|max:100',
                    'reason' => 'required|string|max:5000',
                    'confirmed' => 'accepted',
                ])->validate();
                $proposed = $this->values((clone $target)->fill(array_intersect_key($values, $before)));
                if ($proposed == $before) $this->fail('Change the wording, quantity or weight before submitting.');
                $data = [
                    'requester_id' => $user->id, 'target_id' => $target->id, 'revision' => $plan->revision,
                    'original' => $before, 'proposed' => $proposed, 'reason' => $values['reason'],
                    'agreed_at' => now()->toIso8601String(), 'previous_event_id' => $pending?->id,
                ];
                $this->planning->event($plan, $user, self::REQUESTED, $data);
                $plan->reviewer->notify(new PlanningNotification($plan, $user->name.' requested a target amendment. '.$values['reason'], $url));
                if (config('spms.target_assistance.enabled')) {
                    DB::afterCommit(fn () => app(TargetConflictReview::class)->scan($plan->fresh(), $user, true, true));
                }
                return 'Amendment sent for review. Your original target remains active.';
            }
            abort_unless($action === 'approve-amendment' && $data['requester_id'] === $plan->responsibleUserId(), 403);
            if ($plan->parent_id && $plan->parent->state !== 'approved') {
                $this->fail('Wait for the parent commitment to be approved.');
            }
            app(TargetConflictReview::class)->assertApproval($plan, $user);
            // Keep identifiers, evidence, agreement and downstream links. Roll back together on any failed check.
            $changes = $data['proposed'];
            if (isset($changes['quantity']) && $target->parent_target_id) {
                $changes['allocation_basis'] = [...($target->allocation_basis ?? []),
                    'confirmed_quantity' => $changes['quantity'], 'confirmed_by' => $user->id,
                    'override_reason' => $data['reason'], 'amendment_event_id' => $pending->id];
            }
            $target->update($changes);
            app(TargetConflictRules::class)->checkAssignment($plan, $target);
            $this->planning->event($plan, $user, self::APPROVED, [...$data, 'request_event_id' => $pending->id]);
            $this->planning->project($plan->fresh());
            User::findOrFail($data['requester_id'])->notify(new PlanningNotification($plan, 'Your amendment was approved. The revised commitment is active.', $url));
            return 'Amendment approved. The revised commitment is active.';
        });
    }

    private function values(PerformanceTarget $target): array
    {
        $values = ['target' => $target->target, 'weight' => $target->weight];
        if ($target->measurement === 'count') $values['quantity'] = (float) $target->quantity;
        return $values;
    }

    private function fail(string $message): never
    {
        throw ValidationException::withMessages(['amendment' => $message]);
    }
}
