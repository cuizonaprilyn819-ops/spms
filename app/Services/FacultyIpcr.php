<?php

namespace App\Services;

use App\Models\CommitmentPlan;
use App\Models\EvaluationCycle;
use App\Models\PerformanceTarget;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class FacultyIpcr
{
    public function __construct(private CommitmentPlanning $planning) {}

    public function availableTo(User $person): bool
    {
        return $person->usesMyReports() && $person->office?->head_id !== $person->id;
    }

    public function choices(User $person): array
    {
        if (! $this->availableTo($person)) {
            return [];
        }

        return EvaluationCycle::where('status', 'open')->where('planning_enabled', true)
            ->orderByDesc('year')->orderByDesc('id')->get()
            ->map(fn ($cycle) => $this->inspect($person, $cycle))->all();
    }

    // Both the form and the locked write use the same sources. Browser input never selects an employee or parent.
    private function inspect(User $person, EvaluationCycle $cycle): array
    {
        $office = $person->office;
        $existing = CommitmentPlan::where('employee_id', $person->id)->where('level', 'ipcr')
            ->where('evaluation_cycle_id', $cycle->id)->first();
        $result = compact('cycle', 'existing') + ['lines' => [], 'blocked' => [], 'message' => null];
        $stop = fn ($message) => ['message' => $message] + $result;

        if ($existing && $existing->state !== 'approved' && ($issues = $this->planning->issues($existing))) {
            return $stop('Target #'.array_key_first($issues).' · '.reset($issues));
        }
        if ($existing && ($existing->office_id !== $person->office_id || $existing->state !== 'draft' || $existing->agreed_at || $existing->scorecard
            || $existing->revision !== 1 || $existing->prepared_by !== $person->id || $existing->report?->status !== 'draft')) {
            return $stop(match ($existing->state) {
                'submitted' => 'Submitted for commitment review.',
                'endorsed' => 'Endorsed. Waiting for parent approval.',
                'approved' => 'Commitments approved. Open your IPCR to review progress.',
                default => $existing->agreed_at ? 'Agreement recorded. Review your saved commitments before submitting.' : 'Continue your current IPCR.',
            });
        }
        if (! $cycle->isOpen() || ! $cycle->planning_enabled || $cycle->pcr_creation_closes_at?->isPast()) {
            return $stop('IPCR creation is closed for this period.');
        }
        if (! $office?->is_active || $office->planning_level !== 'unit' || ! $office->hierarchy_verified_at) {
            return $stop('Ask your planning officer to verify your unit assignment and reporting structure.');
        }
        if (blank($person->planning_duties)) {
            return $stop('Ask your unit head to record your verified duties in Commitment Planning.');
        }
        $parents = CommitmentPlan::where('evaluation_cycle_id', $cycle->id)->where('office_id', $office->id)
            ->where('level', 'upcr')->with('parent')->get();
        if ($parents->count() !== 1) {
            return $stop('Your unit needs one UPCR for this period. Please contact your unit head.');
        }
        $upcr = $parents->first();
        $dpcr = $upcr->parent;
        if ($dpcr?->level !== 'dpcr' || $dpcr->office_id !== $office->parent_office_id
            || $dpcr->evaluation_cycle_id !== $cycle->id || ($existing && $existing->parent_id !== $upcr->id)) {
            return $stop('Ask your planning officer to check the unit’s UPCR and DPCR links.');
        }
        if ($existing?->targets()->where('needs_reconciliation', true)->exists()) {
            return $stop('Reconcile the changed parent targets in your existing draft first.');
        }
        $result['upcr'] = $upcr;
        $linked = $existing?->targets()->pluck('root_target_id')->all() ?? [];
        $destination = new CommitmentPlan(['level' => 'ipcr', 'office_id' => $office->id, 'employee_id' => $person->id]);
        $destination->setRelation('office', $office);
        $sources = $upcr->targets()->whereIn('id', DB::table('target_eligibilities')
            ->select('performance_target_id')->where('office_id', $office->id)->where('employee_id', $person->id))
            ->with('parentTarget')->orderBy('id')->get();

        foreach ($sources as $line) {
            if (in_array($line->root_target_id, $linked, true) || ! $this->planning->eligible($line, $destination)) {
                continue;
            }
            $divisionLine = $line->parentTarget;
            if (! $divisionLine || $divisionLine->commitment_plan_id !== $dpcr->id
                || $line->source_revision !== $dpcr->revision || $divisionLine->plan_revision !== $dpcr->revision
                || ! $line->root_target_id || $divisionLine->root_target_id !== $line->root_target_id
                || $divisionLine->needs_reconciliation || $line->needs_reconciliation) {
                $result['blocked'][] = "UPCR target #{$line->id} needs reconciliation by your unit head.";

                continue;
            }
            $share = $this->share($line, $person);
            if (isset($share['error'])) {
                $result['blocked'][] = "UPCR target #{$line->id} · ".$share['error'];

                continue;
            }
            $result['lines'][$line->id] = ['source' => $line] + $share;
        }
        if (! $result['lines']) {
            $result['message'] = $existing ? 'Your eligible targets are in the draft. Review your commitments.'
                : 'No targets are ready. Ask your unit head to confirm your UPCR eligibility and allocation.';
        }
        $result['token'] = hash_hmac('sha256', json_encode([
            $person->id, $person->planning_duties, $cycle->id, $upcr->id, $upcr->revision,
            $result['lines'], $result['blocked'],
        ], JSON_THROW_ON_ERROR), config('app.key'));

        return $result;
    }

    public static function sourceSignature(PerformanceTarget $source): string
    {
        return hash('sha256', json_encode($source->only([
            'id', 'target', 'success_indicator', 'quantity', 'unit', 'whole_numbers', 'measurement',
            'standards', 'weight', 'deadline', 'contributes_only', 'parent_target_id', 'source_revision',
        ]), JSON_THROW_ON_ERROR));
    }

    private function share(PerformanceTarget $source, User $person): array
    {
        $quantity = (float) $source->quantity;
        if ($source->measurement === 'rate') {
            return ['quantity' => $quantity, 'basis' => 'UPCR rate'];
        }
        if ($source->measurement === 'shared') {
            $taken = $source->contributes_only || $this->planning->reviewedShares($source) > 0;

            return ['quantity' => $taken ? 0 : 1, 'basis' => 'Shared output', 'contributor' => $taken];
        }
        if ($source->measurement !== 'count') {
            return ['quantity' => null, 'basis' => 'Manual measure', 'max' => 9999999999.99];
        }

        $available = round($quantity - $this->planning->reviewedShares($source), 2);
        $suggestion = $this->planning->suggestion($source);
        $driverId = collect($suggestion['drivers'])->search(fn ($d) => $d['employee_id'] === $person->id && $d['office_id'] === $person->office_id);
        $driver = $driverId === false ? null : $suggestion['drivers'][$driverId];
        if ($driver && $driver['valid_until'] >= today()->toDateString() && $driver['capacity'] !== null) {
            $available = min($available, $driver['capacity']);
        }
        if ($source->whole_numbers) {
            $available = floor($available);
        }
        if ($available <= 0) {
            return ['error' => 'No remaining share. Check with your unit head.'];
        }
        $proposal = $driverId === false ? null : ($suggestion['shares'][$driverId] ?? null);
        if ($proposal !== null && $proposal <= 0) {
            return ['error' => 'Your current workload allocation is zero.'];
        }
        if ($proposal === null || $proposal > $available) {
            return ['quantity' => null, 'basis' => 'Enter your share', 'max' => $available];
        }

        return ['quantity' => $proposal, 'basis' => 'Workload allocation', 'driver_id' => $driverId];
    }

    public function generate(User $actor, EvaluationCycle $cycle, array $input): array
    {
        return DB::transaction(function () use ($actor, $cycle, $input) {
            $cycle = EvaluationCycle::lockForUpdate()->findOrFail($cycle->id);
            $person = User::with('office')->findOrFail($actor->id);
            abort_unless($this->availableTo($person), 403);
            $parent = CommitmentPlan::where('evaluation_cycle_id', $cycle->id)
                ->where('office_id', $person->office_id)->where('level', 'upcr')->first();
            if ($parent) {
                $this->planning->lockRoot($parent);
            }
            $person = User::lockForUpdate()->findOrFail($actor->id);
            abort_unless($this->availableTo($person) && $person->office_id === $parent?->office_id, 403);
            $info = $this->inspect($person, $cycle);
            if (! $info['lines']) {
                if ($info['existing'] && $this->planning->organization->canView($person, $info['existing'])) {
                    return [$info['existing'], []];
                }
                throw ValidationException::withMessages(['ipcr' => $info['message']]);
            }
            if (! hash_equals($info['token'], $input['token'])) {
                throw ValidationException::withMessages(['ipcr' => 'The source or your allocation changed. Refresh and review the new values.']);
            }
            $upcr = $info['upcr'];
            $plan = $this->planning->createPlan($person, $cycle, $person->office, 'ipcr', $upcr, $person);
            $added = [];
            foreach ($info['lines'] as $id => $item) {
                $line = $item['source'];
                $contribution = $item['contributor'] ?? false;
                if ($line->measurement === 'shared' && ! $contribution) {
                    if (! isset($input['shared'][$id])) {
                        throw ValidationException::withMessages(['shared' => 'Choose your role for each shared output.']);
                    }
                    $contribution = $input['shared'][$id] === 'contributor';
                }
                $qty = $item['quantity'] ?? ($input['shares'][$id] ?? null);
                $reason = $item['basis'];
                if ($item['quantity'] === null) {
                    $reason = $input['reasons'][$id] ?? null;
                    if (! $qty || $qty > $item['max'] || blank($reason)) {
                        throw ValidationException::withMessages(['shares' => "Enter your available share and the allocation basis for target #$id."]);
                    }
                }
                $target = $this->planning->addTarget($plan, $person, [
                    'target' => $line->target, 'quantity' => $qty, 'weight' => $line->weight ?? 0,
                    'contributes_only' => $contribution,
                    'allocation_basis' => ['generated' => true, 'source_signature' => self::sourceSignature($line), 'upcr_indicator' => $line->success_indicator, 'override_reason' => $reason, 'driver_id' => $item['driver_id'] ?? null,
                        'period_id' => $cycle->id, 'confirmed_by' => $person->id, 'dpcr_target_id' => $line->parent_target_id],
                ], $line);
                $added[] = $target->id;
            }
            $this->planning->event($plan, $person, 'IPCR draft generated from UPCR', [
                'upcr_id' => $upcr->id, 'dpcr_id' => $upcr->parent_id, 'target_ids' => $added,
            ]);

            return [$plan, $added];
        });
    }
}
