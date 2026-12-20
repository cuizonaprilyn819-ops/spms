<?php

namespace App\Services;

use App\Models\{EvaluationCycle, PlanningEvent, ReportStatusHistory, TargetDocument, User};
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class PerformanceMonitor
{
    public function __construct(private CommitmentPlanning $planning, private OpcrWorkspace $workspace) {}

    public function forUser(User $viewer): array
    {
        $period = EvaluationCycle::where('status', EvaluationCycle::STATUS_OPEN)->latest('opened_at')->latest('id')->first();
        $rows = $period ? $this->planning->dashboard($viewer, $period)->map(self::progress(...)) : collect();
        $levels = $rows->groupBy('label')->sortBy(fn ($group) => match ($group->first()['plan']->level) {
            'opcr' => 1, 'dpcr' => 2, 'upcr' => 3, default => 4,
        })->map(self::totals(...));
        $personal = $rows->filter(fn ($row) => $row['plan']->office_id === $viewer->office_id
            && ($row['plan']->employee_id ?? $row['plan']->head_id) === $viewer->id);
        $activity = $this->activity($rows);
        $documents = $this->documents($viewer, $period);

        return compact('period', 'rows', 'levels', 'personal', 'activity', 'documents');
    }

    public static function progress(array $row): array
    {
        $target = $row['target'];
        $summary = $row['progress'];
        $goal = (float) $target->quantity;
        $measured = !$target->needs_reconciliation && !$target->contributes_only
            && $target->measurement !== 'manual' && $goal > 0;
        $percent = fn ($value) => $measured ? 100 * (float) $value / $goal : null;
        $reported = $percent($summary['reported']);
        $validated = $percent($summary['validated']);
        $state = match (true) {
            (bool) $target->needs_reconciliation => 'Reconciliation required',
            (bool) $target->contributes_only => 'Contribution only',
            !$measured => 'Manual review',
            $summary['reported'] > $goal => 'Exceeded',
            $summary['reported'] !== null && (float) $summary['reported'] === $goal => 'Completed',
            $summary['outputs']->isNotEmpty() => 'In progress',
            default => 'Not started',
        };

        return $row + compact('measured', 'reported', 'validated', 'state');
    }

    /** Equal shares within one PCR level. Extra output cannot cover a different target. */
    public static function totals(Collection $rows): array
    {
        $measured = $rows->where('measured', true);
        $mean = fn ($metric) => $measured->avg(fn ($row) => min(100, (float) $row[$metric]));

        return ['count' => $rows->count(), 'measured' => $measured->count(),
            'reported' => $mean('reported'), 'validated' => $mean('validated'),
            'states' => $rows->countBy('state')];
    }

    private function documents(User $viewer, ?EvaluationCycle $period): Collection
    {
        if (!$period?->planning_enabled || $period->usesUniversityOpcr()
            || !$viewer->hasAnyRole(['Campus Director', 'Planning Officer', 'Administrator'])) return collect();

        $shared = TargetDocument::where('evaluation_cycle_id', $period->id)->whereNotNull('workspace_office_id')
            ->where('path', '!=', '');
        $admin = $viewer->hasRole('Administrator');
        if (!$admin && !(clone $shared)->exists()) return collect();
        $roots = $admin ? collect() : $this->workspace->forCycle($this->workspace->roots($viewer), $period);
        if (!$admin && $roots->isEmpty()) return collect();

        return $shared->when(!$admin, fn ($q) => $q->whereIn('workspace_office_id', $roots->keys()))
            ->select(['id', 'original_name', 'status'])
            ->withCount(['drafts', 'drafts as remaining_count' => fn ($q) => $q
                ->whereNull('office_target_id')->whereNull('performance_target_id')])
            ->latest('id')->get();
    }

    private const ACTIONS = [
        'Assignment approved by Campus Director' => 'Targets assigned',
        'Assignment approved by Planning Officer' => 'Targets assigned',
        'Assignment approved by Office Head' => 'Targets assigned',
        'Office target delegated to employees' => 'Target assigned to employees',
        'Commitments approved' => 'Commitments approved',
        'Campus commitments reviewed' => 'Campus commitments reviewed',
        'Employee agreed' => 'Targets accepted',
        'Office head accepted targets' => 'Targets accepted',
        'Output reported' => 'Accomplishment submitted with MOV',
        'Supporting file added without changing output quantity' => 'Supporting MOV uploaded',
        'Reported claim corrected before validation' => 'Reported quantity corrected',
        'New evidence requires renewed output validation' => 'MOV needs revalidation',
        'Output validated' => 'MOV validated',
        PcrDecisions::RATED => 'Target rated',
        PcrDecisions::APPROVED => 'Target approved and rated',
        PcrDecisions::REVIEWED => 'Campus target reviewed and rated',
    ];

    private const RETURNS = [
        'wording' => 'PCR returned for wording correction',
        'mov' => 'PCR returned for MOV revision',
        'both' => 'PCR returned for wording and MOV revision',
    ];

    /** Merge event streams by timestamp. Never render raw audit data, attachments or reviewer remarks. */
    private function activity(Collection $rows): Collection
    {
        if ($rows->isEmpty()) return collect();
        $plans = $rows->keyBy('plan.id');
        $counts = $rows->countBy('plan.id');
        $events = PlanningEvent::whereIn('commitment_plan_id', $plans->keys())
            ->whereIn('action', array_keys(self::ACTIONS))
            ->select(['id', 'commitment_plan_id', 'actor_id', 'action', 'created_at', 'data']);
        $reviews = ReportStatusHistory::query()
            ->join('commitment_plans as cp', function ($join) {
                $join->on('cp.report_type', '=', 'report_status_histories.report_type')
                    ->on('cp.report_id', '=', 'report_status_histories.report_id');
            })->whereIn('cp.id', $plans->keys())
            ->whereIn('to_status', ['submitted', 'resubmitted', 'returned', 'approved', 'finalized'])
            ->select(['report_status_histories.id', 'cp.id as commitment_plan_id', 'acted_by as actor_id'])
            ->selectRaw("CASE WHEN to_status = 'returned' AND remarks LIKE ? THEN ?
                WHEN to_status = 'returned' AND remarks LIKE ? THEN ?
                WHEN to_status = 'returned' AND remarks LIKE ? THEN ?
                ELSE to_status END AS action", [
                    ReportCorrection::REASONS['wording'].' — %', 'wording',
                    ReportCorrection::REASONS['mov'].' — %', 'mov',
                    ReportCorrection::REASONS['both'].' — %', 'both',
                ])
            ->addSelect('report_status_histories.created_at')->selectRaw('NULL as data');
        $recent = DB::query()->fromSub($events->toBase()->unionAll($reviews->toBase()), 'history')
            ->leftJoin('users', 'users.id', '=', 'history.actor_id')
            ->orderByDesc('history.created_at')->orderByDesc('history.id')->orderBy('history.action')
            ->limit(10)->get(['history.*', 'users.name as actor']);

        $targets = $rows->keyBy('target.id');
        $outputs = $rows->flatMap(fn ($row) => $row['progress']['outputs'])->keyBy('id');
        return $recent->map(function ($event) use ($plans, $counts, $targets, $outputs) {
            $row = $plans->get($event->commitment_plan_id);
            $plan = $row['plan'];
            $data = json_decode($event->data ?? '[]', true);
            $id = $data['target_id'] ?? $outputs->get($data['output_id'] ?? $data['id'] ?? null)?->performance_target_id;
            if (!$id && count($data['target_ids'] ?? []) === 1) $id = $data['target_ids'][0];
            if (!$id && $counts[$plan->id] === 1) $id = $row['target']->id;
            $line = $targets->get($id);
            $title = $line && $line['plan']->id === $plan->id ? $line['target']->target : null;
            return ['plan' => $plan, 'label' => $row['label'], 'target' => $title, 'actor' => $event->actor,
                'time' => \Illuminate\Support\Carbon::parse($event->created_at)->timezone('Asia/Manila'),
                'action' => self::ACTIONS[$event->action] ?? self::RETURNS[$event->action] ?? 'PCR '.$event->action];
        });
    }
}
