<?php

namespace App\Services;

use App\Models\CommitmentPlan;
use App\Models\PerformanceTarget;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class IpcrIndicatorReview
{
    public function __construct(private FacultyIpcr $generator, private CommitmentPlanning $planning) {}

    public function preview(User $person, CommitmentPlan $plan): ?array
    {
        if ($plan->level !== 'ipcr' || $plan->employee_id !== $person->id || $plan->prepared_by !== $person->id
            || $plan->office_id !== $person->office_id || ! $this->generator->availableTo($person)
            || blank($person->planning_duties) || $plan->state !== 'draft' || $plan->revision !== 1
            || $plan->agreed_at || $plan->scorecard || $plan->report?->status !== 'draft'
            || ! $plan->cycle->isOpen() || ! $plan->cycle->planning_enabled) {
            return null;
        }

        $upcr = $plan->parent;
        $dpcr = $upcr?->parent;
        if ($upcr?->level !== 'upcr' || $upcr->office_id !== $person->office_id || $dpcr?->level !== 'dpcr'
            || $dpcr->office_id !== $person->office->parent_office_id || $upcr->evaluation_cycle_id !== $plan->evaluation_cycle_id
            || $dpcr->evaluation_cycle_id !== $plan->evaluation_cycle_id) {
            return null;
        }

        $rows = [];
        foreach ($plan->targets()->with('parentTarget.parentTarget')->orderBy('id')->get() as $line) {
            if (empty($line->allocation_basis['generated'])) {
                continue;
            }
            $source = $line->parentTarget;
            $division = $source?->parentTarget;
            if (! $division || $line->needs_reconciliation || $source->needs_reconciliation || $division->needs_reconciliation
                || $source->commitment_plan_id !== $upcr->id || $source->plan_revision !== $upcr->revision
                || $line->source_revision !== $upcr->revision || $division->commitment_plan_id !== $dpcr->id
                || $source->source_revision !== $dpcr->revision || $division->plan_revision !== $dpcr->revision
                || $source->root_target_id !== $line->root_target_id || $division->root_target_id !== $line->root_target_id
                || FacultyIpcr::sourceSignature($source) !== ($line->allocation_basis['source_signature'] ?? null)
                || ! $this->planning->eligible($source, $plan)) {
                return null;
            }
            $rows[$line->id] = ['line' => $line, 'measure' => self::measure($line)];
        }
        if (! $rows) {
            return null;
        }

        $signature = hash_hmac('sha256', json_encode([$person->id, $person->planning_duties, $plan->id, $rows], JSON_THROW_ON_ERROR), config('app.key'));

        return compact('rows', 'signature');
    }

    /** Keep the source wording for comparison without assigning the whole unit's quota. */
    public static function personalize(array $data, PerformanceTarget $source): array
    {
        $basis = $data['allocation_basis'] ?? [];
        if (($basis['generated'] ?? false) || ($source->measurement === 'count' && (float) $data['quantity'] !== (float) $source->quantity)) {
            $basis['upcr_indicator'] = $source->success_indicator;
            $basis['source_signature'] = FacultyIpcr::sourceSignature($source);
            $data['allocation_basis'] = $basis;
            $data['success_indicator'] = self::indicator(new PerformanceTarget($data), $basis['personal_action'] ?? null);
        }

        return $data;
    }

    public static function indicator(PerformanceTarget $line, ?string $action): string
    {
        return (filled($action) ? $action.' — ' : '').self::measure($line);
    }

    private static function measure(PerformanceTarget $line): string
    {
        $share = $line->contributes_only ? 'Contributor only, no separate output' : (float) $line->quantity.' '.$line->unit;

        return trim($share.($line->deadline ? ' by '.$line->deadline->format('M j, Y') : '').'. '.$line->standards);
    }

    private function checked(User $person, CommitmentPlan $plan, string $signature): array
    {
        abort_unless($plan->employee_id === $person->id && $plan->prepared_by === $person->id, 403);
        $preview = $this->preview($person, $plan);
        if (! $preview || ! hash_equals($preview['signature'], $signature)) {
            throw ValidationException::withMessages(['ipcr' => 'The draft or its source changed. Reload and check your commitments.']);
        }

        return $preview['rows'];
    }

    public function suggestions(User $person, CommitmentPlan $plan, string $signature, AiAssistant $ai): array
    {
        $rows = $this->checked($person, $plan, $signature);
        $inputs = [];
        foreach ($rows as $id => $row) {
            $line = $row['line'];
            if (blank($line->allocation_basis['personal_action'] ?? null)) {
                $inputs[$id] = ['target' => $line->target, 'indicator' => mb_substr($line->allocation_basis['upcr_indicator'], 0, 1000), 'contributor_only' => $line->contributes_only];
            }
        }
        $result = [];
        foreach (array_chunk($inputs, 15, true) as $batch) {
            try {
                $response = $ai->draft('ipcr-actions', ['duties' => mb_substr($person->planning_duties, 0, 3000), 'targets' => $batch]);
            } catch (\RuntimeException $e) {
                throw ValidationException::withMessages(['ai' => $e->getMessage()]);
            }
            $actions = json_decode($response, true)['actions'] ?? [];
            foreach ($batch as $id => $_) {
                $action = $actions[$id] ?? null;
                if (is_string($action) && filled($action) && mb_strlen($action) <= 250 && ! preg_match('/[\pN<>\r\n%]/u', $action)) {
                    $result[$id] = trim($action);
                }
            }
        }

        return $result;
    }

    public function save(User $person, CommitmentPlan $plan, string $signature, array $actions): void
    {
        abort_unless($plan->employee_id === $person->id, 403);
        DB::transaction(function () use ($person, $plan, $signature, $actions) {
            $this->planning->lockRoot($plan);
            $locked = CommitmentPlan::lockForUpdate()->findOrFail($plan->id);
            $rows = $this->checked($person->fresh(), $locked, $signature);
            if (array_diff_key($actions, $rows)) {
                throw ValidationException::withMessages(['actions' => 'Check the target IDs and reload the draft.']);
            }
            $changed = [];
            foreach ($actions as $id => $action) {
                $line = $rows[$id]['line'];
                $basis = $line->allocation_basis;
                $indicator = self::indicator($line, $action);
                if (($basis['personal_action'] ?? null) === $action && $line->success_indicator === $indicator) {
                    continue;
                }
                $basis['personal_action'] = $action;
                $line->update(['success_indicator' => $indicator, 'allocation_basis' => $basis]);
                $changed[] = $id;
            }
            if ($changed) {
                $this->planning->event($locked, $person, 'Employee reviewed IPCR indicators', ['target_ids' => $changed]);
            }
        });
    }
}
