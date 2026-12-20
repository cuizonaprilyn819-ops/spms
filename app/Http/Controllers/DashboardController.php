<?php

namespace App\Http\Controllers;

use App\Models\Accomplishment;
use App\Models\Dpcr;
use App\Models\Evaluation;
use App\Models\EvaluationCycle;
use App\Models\Ipcr;
use App\Models\Mov;
use App\Models\Office;
use App\Models\OfficeTarget;
use App\Models\Opcr;
use App\Models\PerformanceTarget;
use App\Models\PlanningOutput;
use App\Models\PositionTitle;
use App\Models\TargetMov;
use App\Models\Upcr;
use App\Models\User;
use App\Services\PerformanceMonitor;
use App\Support\OfficeTargetProgress;
use App\Support\TargetActivityLog;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class DashboardController extends Controller
{
    public function __invoke(): View
    {
        $monitor = app(PerformanceMonitor::class)->forUser(request()->user());
        $officeProgress = app(OfficeTargetProgress::class)->forUser(request()->user());
        $targetActivity = app(TargetActivityLog::class)->forUser(request()->user());
        if (! request()->user()->hasRole('Administrator')) {
            return view('dashboard', [
                'monitor' => $monitor,
                'personalDashboard' => $this->personalDashboard(request()->user(), $officeProgress, $monitor),
                'officeProgress' => $officeProgress,
                'targetActivity' => $targetActivity,
            ]);
        }

        $models = [
            'Employees' => User::class,
            'Offices' => Office::class,
            'Position Titles' => PositionTitle::class,
            'Evaluation Periods' => EvaluationCycle::class,
            'OPCRs' => Opcr::class,
            'DPCRs' => Dpcr::class,
            'UPCRs' => Upcr::class,
            'IPCRs' => Ipcr::class,
            'Performance Targets' => PerformanceTarget::class,
            'Accomplishments' => Accomplishment::class,
            'Evaluations' => Evaluation::class,
            'MOV Files' => Mov::class,
        ];
        // Scalar subqueries keep counts live while sharing one database round trip.
        $summary = DB::query();
        foreach (array_values($models) as $index => $model) {
            $countQuery = $model::query();
            if ($model === PerformanceTarget::class) {
                $countQuery->currentPlanningRevision();
            }
            $summary->selectSub($countQuery->selectRaw('COUNT(*)'), 'total_'.$index);
        }
        $summary->selectSub(TargetMov::query()->selectRaw('COUNT(*)'), 'target_files')
            ->selectSub($this->planningFileCount(), 'planning_files')
            ->selectSub(Office::where('is_active', true)->selectRaw('COUNT(*)'), 'active_offices')
            ->selectSub(Office::where('is_active', false)->selectRaw('COUNT(*)'), 'inactive_offices')
            ->selectSub(Accomplishment::where('completion_percentage', '>=', 100)->selectRaw('COUNT(*)'), 'completed')
            ->selectSub(Accomplishment::where('completion_percentage', '>', 0)->where('completion_percentage', '<', 100)->selectRaw('COUNT(*)'), 'in_progress')
            ->selectSub(Accomplishment::where('completion_percentage', '<=', 0)->selectRaw('COUNT(*)'), 'not_started');
        $totals = $summary->first();
        $counts = [];
        foreach (array_keys($models) as $index => $label) {
            $counts[$label] = (int) $totals->{'total_'.$index};
        }

        $fileSources = [
            'Office targets' => (int) $totals->target_files,
            'Report targets' => $counts['MOV Files'],
            'Planning outputs' => (int) $totals->planning_files,
        ];
        $counts['MOV Files'] = array_sum($fileSources);
        $groups = $this->chartGroups();
        $charts = [
            $this->chart('Performance records', [
                'OPCR' => $counts['OPCRs'], 'DPCR' => $counts['DPCRs'],
                'UPCR' => $counts['UPCRs'], 'IPCR' => $counts['IPCRs'],
            ]),
            $this->chart('Report status', $groups['status'] ?? []),
            $this->chart('Evaluation periods', $groups['periods'] ?? []),
            $this->chart('Offices', [
                'Active' => $totals->active_offices,
                'Inactive' => $totals->inactive_offices,
            ]),
            $this->chart('Employees by role', $groups['roles'] ?? []),
            $this->chart('Targets by form', $groups['targets'] ?? []),
            $this->chart('Accomplishment progress', [
                'Completed' => $totals->completed,
                'In progress' => $totals->in_progress,
                'Not started' => $totals->not_started,
            ]),
            $this->chart('Evaluation ratings', $groups['ratings'] ?? []),
            $this->chart('Report MOV file types', $groups['files'] ?? []),
            $this->chart('MOV files by source', $fileSources),
        ];

        return view('dashboard', compact('counts', 'charts', 'officeProgress', 'targetActivity', 'monitor'));
    }

    private function planningFileCount(): \Illuminate\Database\Eloquent\Builder
    {
        // Each output stores its first file at the root and only additional files in attachments.
        $extra = match (DB::connection()->getDriverName()) {
            'pgsql' => "jsonb_array_length(evidence::jsonb->'attachments')",
            'sqlite' => "json_array_length(evidence, '$.attachments')",
            default => "JSON_LENGTH(evidence, '$.attachments')",
        };

        return PlanningOutput::query()->whereNotNull('evidence->path')
            ->selectRaw("COALESCE(SUM(1 + COALESCE($extra, 0)), 0)");
    }

    private function chartGroups(): array
    {
        $query = DB::table('roles')
            ->leftJoin('model_has_roles', 'roles.id', '=', 'model_has_roles.role_id')
            ->selectRaw("'roles' as bucket, roles.name as label, COUNT(model_has_roles.role_id) as total")
            ->groupBy('roles.id', 'roles.name');
        foreach ([
            [Opcr::class, 'status', 'status'],
            [Dpcr::class, 'status', 'status'],
            [Upcr::class, 'status', 'status'],
            [Ipcr::class, 'status', 'status'],
            [EvaluationCycle::class, 'status', 'periods'],
            [Evaluation::class, 'adjectival_rating', 'ratings'],
            [Mov::class, 'extension', 'files'],
            [PerformanceTarget::class, 'targetable_type', 'targets'],
        ] as [$model, $column, $bucket]) {
            $part = $model::query()->selectRaw('? as bucket', [$bucket])
                ->addSelect($column.' as label')->selectRaw('count(*) as total')->groupBy($column);
            if ($model === PerformanceTarget::class) $part->currentPlanningRevision();
            $query->unionAll($part->toBase());
        }

        $groups = [];
        foreach ($query->get() as $row) {
            $label = $row->label;
            if ($label === null || $label === '') {
                $label = match ($row->bucket) {
                    'ratings' => 'Unrated', 'files' => 'Unknown', default => 'Unspecified',
                };
            }
            if (in_array($row->bucket, ['status', 'periods'], true)) $label = ucfirst(str_replace('_', ' ', $label));
            if ($row->bucket === 'targets') $label = strtoupper(class_basename($label));
            if ($row->bucket === 'files') $label = strtoupper($label);
            $groups[$row->bucket][$label] = ($groups[$row->bucket][$label] ?? 0) + $row->total;
        }

        return $groups;
    }

    private function chart(string $title, array $values): array
    {
        return ['title' => $title, 'values' => array_map('intval', $values)];
    }

    private function personalDashboard(User $user, Collection $officeProgress, array $monitor): array
    {
        // Cascaded targets use planning outputs. Only legacy targets use the accomplishment table.
        $targetQuery = PerformanceTarget::whereNull('commitment_plan_id')->where(function ($query) use ($user): void {
            $query->where(function ($formQuery) use ($user): void {
                $formQuery->where('targetable_type', Dpcr::class)
                    ->whereIn('targetable_id', Dpcr::where('employee_id', $user->id)->select('id'));
            })->orWhere(function ($formQuery) use ($user): void {
                $formQuery->where('targetable_type', Upcr::class)
                    ->whereIn('targetable_id', Upcr::where('employee_id', $user->id)->select('id'));
            })->orWhere(function ($formQuery) use ($user): void {
                $formQuery->where('targetable_type', Ipcr::class)
                    ->whereIn('targetable_id', Ipcr::where('employee_id', $user->id)->select('id'));
            });

            if ($user->hasAnyRole(['Supervisor', 'Division Head', 'Unit Head', 'HR Head']) && $user->office_id) {
                $query->orWhere(function ($formQuery) use ($user): void {
                    $formQuery->where('targetable_type', Opcr::class)
                        ->whereIn('targetable_id', Opcr::where('office_id', $user->office_id)->select('id'));
                });
            }
        });

        $progress = $targetQuery->select('performance_targets.id')
            ->selectSub(Accomplishment::query()->selectRaw('MAX(completion_percentage)')
                ->whereColumn('performance_target_id', 'performance_targets.id'), 'progress');

        $managedOffices = app(\App\Services\TargetHierarchy::class)->managedOfficeIds($user);
        $officeTargets = OfficeTarget::whereNull('performance_target_id');
        if (count($managedOffices) > 0) {
            $officeTargets->where(function ($query) use ($user, $managedOffices) {
                $query->whereHas('offices', fn ($q) => $q->whereIn('offices.id', $managedOffices));
                if ($user->hasRole('Campus Director')) $query->orWhere('created_by', $user->id);
            });
        } elseif ($user->hasRole('Campus Director')) {
            $officeTargets->where('created_by', $user->id);
        } else {
            $officeTargets->whereHas('assignedEmployees', fn ($q) => $q->whereKey($user->id));
        }
        $movQuery = TargetMov::whereIn('office_target_id', (clone $officeTargets)->select('id'));
        if (count($managedOffices) > 0) {
            $movQuery->where(function ($query) use ($user, $managedOffices) {
                $query->whereIn('office_id', $managedOffices);
                if ($user->hasRole('Campus Director')) $query->orWhereHas('target', fn ($q) => $q->where('created_by', $user->id));
            });
        } elseif (! $user->hasRole('Campus Director')) {
            $movQuery->where('user_id', $user->id);
        }
        $totals = DB::query()->fromSub($progress, 'progress_by_target')
            ->selectRaw('COUNT(*) as assigned, COUNT(CASE WHEN progress >= 100 THEN 1 END) as completed,
                COUNT(CASE WHEN progress > 0 AND progress < 100 THEN 1 END) as in_progress')
            ->selectSub($officeTargets->selectRaw('COUNT(*)'), 'office_targets')
            ->selectSub(Accomplishment::where('submitted_by', $user->id)->selectRaw('COUNT(*)'), 'accomplishments')
            ->selectSub(DB::query()->fromSub($movQuery->select('office_target_id', 'user_id')->distinct(), 'submissions')
                ->selectRaw('COUNT(*)'), 'mov_submissions')
            ->first();
        $completed = (int) $totals->completed;
        $inProgress = (int) $totals->in_progress;
        $notStarted = (int) $totals->assigned - $completed - $inProgress;
        $completed += $officeProgress->filter(fn ($row) => $row['percent'] !== null && $row['percent'] >= 100)->count();
        $inProgress += $officeProgress->filter(fn ($row) => $row['percent'] !== null && $row['percent'] > 0 && $row['percent'] < 100)->count();
        $notStarted += $officeProgress->filter(fn ($row) => $row['percent'] === null || $row['percent'] <= 0)->count();

        $own = $monitor['personal'];
        // Keep the personal chart at one level even when the same work rolls up to the user's office.
        $individual = $own->where('plan.level', 'ipcr');
        $personal = $individual->isNotEmpty() ? $individual : $own;
        $states = $personal->countBy('state');
        $completed += $states->get('Completed', 0) + $states->get('Exceeded', 0);
        $inProgress += $states->get('In progress', 0);
        $notStarted += $states->get('Not started', 0);
        $other = $personal->whereNotIn('state', ['Completed', 'Exceeded', 'In progress', 'Not started'])->count();
        $submissions = $personal->flatMap(fn ($row) => $row['progress']['outputs'])->unique('id')->count();

        return [
            'assignedTargets' => (int) $totals->assigned + (int) $totals->office_targets + $personal->count(),
            'submittedAccomplishments' => (int) $totals->accomplishments + (int) $totals->mov_submissions + $submissions,
            'accomplishedTargets' => $completed,
            'progress' => [
                'Completed' => $completed,
                'In progress' => $inProgress,
                'Not started' => $notStarted,
                ...($other ? ['Other review' => $other] : []),
            ],
            'employeeProgress' => $user->hasAnyRole(['Campus Director', 'Supervisor', 'Division Head', 'Unit Head', 'HR Head'])
                ? $this->employeeProgress($user, $monitor['rows']->where('plan.level', 'ipcr')->groupBy('plan.employee_id'))
                : collect(),
        ];
    }

    private function employeeProgress(User $viewer, Collection $individual): Collection
    {
        $employees = User::query()
            ->select('users.id', 'users.office_id', 'users.name')
            ->selectSub(Office::select('name')->whereColumn('offices.id', 'users.office_id'), 'office_name')
            ->selectSub(Office::select('campus')->whereColumn('offices.id', 'users.office_id'), 'office_campus')
            ->selectSub(PositionTitle::select('title')->whereColumn('position_titles.id', 'users.position_title_id'), 'job_title')
            ->whereHas('roles', fn ($query) => $query->where('name', 'Employee'));

        $campus = $viewer->office?->campus;
        if ($viewer->hasRole('Campus Director')) {
            $employees->where(function ($query) use ($viewer, $campus, $individual) {
                $query->whereIn('users.id', $individual->keys());
                if ($campus !== null) {
                    $query->orWhereHas('office', fn ($office) => $office->where('campus', $campus));
                }
                $query->orWhereIn('users.id', DB::table('office_target_employee')
                    ->join('office_targets', 'office_targets.id', '=', 'office_target_employee.office_target_id')
                    ->where('office_targets.created_by', $viewer->id)->select('user_id'));
            });
        }
        if ($viewer->hasAnyRole(['Supervisor', 'Division Head', 'Unit Head', 'HR Head'])) {
            $employees->whereIn('office_id', app(\App\Services\TargetHierarchy::class)->managedOfficeIds($viewer));
        }

        $employees = $employees->orderBy('name')->get();
        if ($employees->isEmpty()) {
            return collect();
        }

        $employeeIds = $employees->modelKeys();
        $assignments = DB::table('office_target_employee')
            ->join('office_targets', 'office_targets.id', '=', 'office_target_employee.office_target_id')
            ->whereNull('office_targets.performance_target_id')
            ->whereIn('user_id', $employeeIds)
            ->select(['user_id', 'office_target_id', 'completed_at', 'office_targets.created_by'])
            ->selectSub(TargetMov::selectRaw('1')->whereColumn('target_movs.user_id', 'office_target_employee.user_id')
                ->whereColumn('target_movs.office_target_id', 'office_target_employee.office_target_id')->limit(1), 'submitted')
            ->get()->groupBy('user_id');

        $reportEmployeeIds = $employees->filter(fn ($employee) => ! $viewer->hasRole('Campus Director')
            || ($campus !== null && $employee->office_campus === $campus))->modelKeys();
        $reportTargets = null;
        foreach ([Dpcr::class, Upcr::class, Ipcr::class] as $model) {
            $forms = $model::whereIn('employee_id', $reportEmployeeIds)->select('id', 'employee_id');
            $query = PerformanceTarget::query()
                ->whereNull('performance_targets.commitment_plan_id')
                ->joinSub($forms, 'forms', 'forms.id', '=', 'performance_targets.targetable_id')
                ->where('targetable_type', $model)
                ->select('performance_targets.id', 'forms.employee_id')
                ->selectSub(Accomplishment::selectRaw('MAX(completion_percentage)')
                    ->whereColumn('performance_target_id', 'performance_targets.id'), 'progress')->toBase();
            $reportTargets = $reportTargets ? $reportTargets->unionAll($query) : $query;
        }
        $reportTargets = $reportTargets->get()->groupBy('employee_id');

        return $employees->map(function (User $employee) use ($viewer, $campus, $assignments, $reportTargets, $individual): array {
            $employeeAssignments = $assignments->get($employee->id, collect());
            if ($viewer->hasRole('Campus Director') && ($campus === null || $employee->office_campus !== $campus)) {
                $employeeAssignments = $employeeAssignments->where('created_by', $viewer->id);
            }
            $officeTargetIds = $employeeAssignments->pluck('office_target_id')->unique();
            $submitted = $employeeAssignments->whereNotNull('submitted')->pluck('office_target_id')->unique()->count();
            $officeCompleted = $employeeAssignments->whereNotNull('completed_at')->count();
            $progress = $reportTargets->get($employee->id, collect())->pluck('progress', 'id');
            $targetIds = $progress->keys();

            $completed = $progress->filter(fn ($value) => (float) $value >= 100)->count();
            $average = $targetIds->isEmpty()
                ? 0
                : round($targetIds->sum(fn ($id) => (float) ($progress[$id] ?? 0)) / $targetIds->count(), 1);

            $ipcr = PerformanceMonitor::totals($individual->get($employee->id, collect())->where('plan.office_id', $employee->office_id));
            return [
                'name' => $employee->name,
                'office' => $employee->office_name ?? 'Unassigned Office',
                'position' => $employee->job_title ?? 'Unassigned Position',
                'ipcr' => $ipcr,
                'targets' => $targetIds->count() + $officeTargetIds->count() + $ipcr['count'],
                'officeTargets' => $officeTargetIds->count(),
                'reportTargets' => $targetIds->count(),
                'submitted' => $submitted,
                'completed' => $completed + $officeCompleted + $ipcr['states']->get('Completed', 0) + $ipcr['states']->get('Exceeded', 0),
                'average' => $average,
            ];
        });
    }
}
