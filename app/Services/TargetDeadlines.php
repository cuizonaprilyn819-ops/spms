<?php

namespace App\Services;

use App\Models\Dpcr;
use App\Models\EvaluationCycle;
use App\Models\Ipcr;
use App\Models\OfficeTarget;
use App\Models\Opcr;
use App\Models\PerformanceTarget;
use App\Models\SecondaryOfficeAppointment;
use App\Models\Upcr;
use App\Models\User;
use App\Notifications\DeadlineReminderNotification;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Eloquent\Collection as ModelCollection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Collection;

class TargetDeadlines
{
    public const DAYS = 7;
    public const TIMEZONE = 'Asia/Manila';

    public function forPage(User $user): Collection
    {
        // Several target lists and the dashboard can share one request. Never cache across submissions.
        $key = self::class.'.'.$user->id.'.'.$user->office_id;
        $attributes = request()->attributes;
        if (! $attributes->has($key)) {
            $attributes->set($key, $this->pending($user));
        }

        return $attributes->get($key);
    }

    public function pending(User $user, int $days = self::DAYS, bool $includeOverdue = true): Collection
    {
        $today = CarbonImmutable::now(self::TIMEZONE)->startOfDay();
        $window = $this->window($today, $days, $includeOverdue);
        $warnings = collect();

        $this->reportWarnings($user, $today, $window, $warnings);
        $this->assignmentWarnings($user, $today, $window, $warnings);

        return $warnings->sortBy([['date', 'asc'], ['title', 'asc']])->values();
    }

    private function window(CarbonImmutable $today, int $days, bool $includeOverdue): Closure
    {
        // An exclusive upper bound includes the entire last day for both dates and timestamps.
        $end = $today->addDays($days)->addDay()->toDateString();

        return fn ($q) => $q->where('deadline', '<', $end)
            ->when(! $includeOverdue, fn ($q) => $q->where('deadline', '>=', $today->toDateString()));
    }

    private function reportWarnings(User $user, CarbonImmutable $today, Closure $window, Collection $warnings): void
    {
        $targets = PerformanceTarget::query()->where($window)->currentPlanningRevision()
            ->where('needs_reconciliation', false)
            ->whereHasMorph('targetable', array_values(PcrCompliance::REPORTS), function ($q, $model) use ($user) {
                if ($user->secondaryOfficeAppointment && $model !== Opcr::class) {
                    // For legacy reports without office_id use the employee's recorded primary office.
                    $q->where(fn ($scope) => $scope->whereNotNull('performance_targets.commitment_plan_id')
                        ->orWhere(fn ($legacy) => $legacy->forReportOffices([$user->office_id])));
                }
                $q->whereIn('status', ['draft', 'returned'])
                    ->where(function ($owner) use ($user, $model) {
                        $owner->where('prepared_by', $user->id);
                        // Keep the original contact for legacy records without a configured preparer.
                        $owner->orWhere(fn ($q) => $q->whereNull('performance_targets.commitment_plan_id')
                            ->where('performance_targets.created_by', $user->id)
                            ->whereDoesntHave('preparedBy.roles')
                            ->whereDoesntHave($model === Opcr::class ? 'office.head.roles' : 'employee.roles'));
                        if ($model === Opcr::class) {
                            $owner->orWhereHas('office', fn ($q) => $q->where('head_id', $user->id));
                        } else {
                            $owner->orWhere('employee_id', $user->id);
                        }
                    });
            })
            ->with(['plan.cycle', 'plan.office', 'targetable' => fn (MorphTo $morph) => $morph->morphWith([
                Opcr::class => ['evaluationCycle'],
                Dpcr::class => ['opcr.evaluationCycle'],
                Upcr::class => ['opcr.evaluationCycle', 'dpcr.opcr.evaluationCycle'],
                Ipcr::class => ['officeTarget.evaluationCycle', 'upcr.opcr.evaluationCycle', 'upcr.dpcr.opcr.evaluationCycle'],
            ])])->get();

        foreach ($targets as $target) {
            $report = $target->targetable;
            $plan = $target->plan;
            if (! $report || ! in_array($report->status, ['draft', 'returned'], true) || ($plan && (! in_array($plan->state, ['draft', 'approved'], true)
                || ! app(PlanningOrganization::class)->canView($user, $plan)))) {
                continue;
            }
            $report->setRelation('commitmentPlan', $plan);
            $cycle = app(PcrCompliance::class)->cycle($report);
            if ($cycle && ! $cycle->isOpen()) {
                continue;
            }
            $officeId = $plan?->office_id ?? $report->office_id;
            if ($user->secondaryOfficeAppointment && $officeId && (int) $officeId !== (int) $user->office_id) {
                continue;
            }
            $type = strtolower(class_basename($report));
            $commitments = $plan?->state === 'draft';
            $url = $plan ? route('planning.show', $plan).($commitments ? '#responsibility' : '#performance-review')
                : route($type.'s.show', $report);
            if (! $plan && $user->id !== $report->prepared_by && $user->id !== $report->employee_id && $type !== 'opcr') {
                $url = route('performance-targets.index');
            }
            $warnings->push($this->warning($today, $target, $type, $report, $url, $commitments));
        }
    }

    private function assignmentWarnings(User $user, CarbonImmutable $today, Closure $window, Collection $warnings): void
    {
        // A person can have an assignment before creating their IPCR. A co-worker's
        // submission, an uploaded MOV or a completed allocation does not submit theirs.
        $office = $user->office;
        $isHead = $office && ($office->head_id === $user->id || (! $office->head_id
            && $user->hasAnyRole(['Supervisor', 'Unit Head', 'Division Head', 'HR Head'])));
        $assigned = OfficeTarget::query()->where($window)->whereNull('performance_target_id')
            ->whereDoesntHave('evaluationCycle', fn ($q) => $q->where('status', EvaluationCycle::STATUS_CLOSED))
            ->where(function ($q) use ($user, $office, $isHead) {
                $q->assignedTo($user);
                if ($isHead) {
                    $q->orWhereHas('offices', fn ($q) => $q->whereKey($office->id));
                }
            })->with(['assignedEmployees' => fn ($q) => $q->whereKey($user->id), 'offices', 'evaluationCycle'])->get();
        if ($assigned->isEmpty()) {
            return;
        }

        $ipcrs = Ipcr::where('employee_id', $user->id)->whereIn('office_target_id', $assigned->modelKeys())
            ->get()->keyBy('office_target_id');
        $officeType = $isHead ? $user->organizationalReportType() : null;
        $reports = [];
        foreach ($assigned as $target) {
            $ownOffice = $target->offices->firstWhere('id', $user->office_id);
            if ($user->secondaryOfficeAppointment && ! $ownOffice && $target->offices->isNotEmpty()) {
                continue;
            }
            $targetUrl = $user->hasRole('HRM Office II') ? route('planning.index').'#assigned-targets'
                : route('office-targets.show', $target);
            $ipcr = $ipcrs->get($target->id);
            if ($target->assignedEmployees->isNotEmpty() && (! $ipcr || in_array($ipcr->status, ['draft', 'returned'], true))) {
                $warnings->push($this->warning($today, $target, 'ipcr', $ipcr, $ipcr ? route('ipcrs.show', $ipcr) : $targetUrl));
            }

            if (! $officeType || ! $ownOffice || ! $target->evaluationCycle) {
                continue;
            }
            $forms = $reports[$target->evaluation_cycle_id] ??= app(PcrCompliance::class)
                ->reports($officeType, $user, $target->evaluationCycle)->whereDoesntHave('commitmentPlan')->get();
            $linked = $officeType === 'upcr' ? $ownOffice->pivot->upcr_id : null;
            $form = $linked ? $forms->firstWhere('id', $linked) : ($forms->count() === 1 ? $forms->first() : null);
            if (! $form && ($linked || $forms->isNotEmpty())) {
                continue; // Ambiguous historical linkage.
            }
            if (! $form || in_array($form->status, ['draft', 'returned'], true)) {
                $warnings->push($this->warning($today, $target, $officeType, $form, $form ? route($officeType.'s.show', $form) : $targetUrl));
            }
        }
    }

    private function warning(CarbonImmutable $today, PerformanceTarget|OfficeTarget $target, string $type,
        ?Model $report, string $url, bool $commitments = false): array
    {
        $source = $target instanceof OfficeTarget ? 'office' : 'performance';
        $date = $target->deadline->toDateString();
        $days = (int) $today->diffInDays(CarbonImmutable::parse($date, self::TIMEZONE));
        $returned = $report?->status === 'returned';
        $label = match (true) {
            $days < 0 => 'Overdue by '.abs($days).' '.(abs($days) === 1 ? 'day' : 'days'),
            $days === 0 => 'Due today',
            $days === 1 => 'Due tomorrow',
            default => "Due in $days days",
        };
        $phase = $commitments ? 'commitments' : 'report';

        return [
            'source' => $source, 'id' => $target->id, 'title' => $target->title ?? $target->target,
            'date' => $date, 'due' => $target->deadline->format('M j, Y'), 'days' => $days, 'label' => $label,
            'phase' => $phase, 'type' => strtoupper($type), 'report_id' => $report?->id, 'url' => $url,
            'state' => $returned ? 'Returned for correction' : 'Not submitted for approval',
            'action' => $commitments ? 'Review commitments' : ($report ? 'Open '.strtoupper($type) : 'Open target'),
            'key' => implode(':', [$source, $target->id, $type, $date, $phase, $report?->status ?? 'draft', (int) $report?->resubmission_count]),
        ];
    }

    public function send(int $days): int
    {
        $sent = 0;
        $today = CarbonImmutable::now(self::TIMEZONE);
        $dates = $this->window($today, $days, false);
        $creators = PerformanceTarget::whereNull('commitment_plan_id')->where($dates)->select('created_by');
        if (! PerformanceTarget::where($dates)->exists()
            && ! OfficeTarget::where($dates)->exists()) {
            return 0;
        }

        User::with(['office', 'roles', 'secondaryOfficeAppointment.office', 'secondaryOfficeAppointment.role'])
            ->where(fn ($q) => $q->whereHas('roles')->orWhereIn('id', $creators))
            ->eachById(function (User $user) use ($days, &$sent) {
                $warnings = $this->pending($user, $days, false);
                $appointment = $user->secondaryOfficeAppointment;
                if ($appointment?->office?->is_active && $appointment->office_id !== $user->office_id
                    && in_array($appointment->role?->name, SecondaryOfficeAppointment::ROLES, true)) {
                    $alternate = clone $user;
                    $alternate->setAttribute('office_id', $appointment->office_id)->syncOriginalAttribute('office_id');
                    $alternate->setRelation('office', $appointment->office);
                    $alternate->setRelation('roles', new ModelCollection([$appointment->role]));
                    $otherOffice = $this->pending($alternate, $days, false)->map(fn ($item) => [
                        ...$item, 'switch_office' => $appointment->office->name, 'url' => route('dashboard'),
                    ]);
                    $warnings = $warnings->concat($otherOffice);
                }
                if ($warnings->isEmpty()) {
                    return;
                }

                $sentKeys = $user->notifications()->where('type', DeadlineReminderNotification::class)
                    ->get(['data'])->pluck('data.reminder_key')->filter()->flip();
                foreach ($warnings->unique('key') as $warning) {
                    if (! $sentKeys->has($warning['key'])) {
                        $user->notify(new DeadlineReminderNotification($warning));
                        $sent++;
                    }
                }
            });

        return $sent;
    }
}
