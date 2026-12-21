<?php

namespace App\Services;

use App\Models\{Dpcr, EvaluationCycle, Ipcr, OfficeTarget, Opcr, PerformanceTarget, TargetMov, Upcr, User};
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as Models;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Collection;

/** Read the original records on every request. One entry per accountable assignment. */
class AccomplishmentTracking
{
    public const STATES = [
        'completed' => 'Completed', 'progress' => 'In progress',
        'pending' => 'Not started', 'exceeded' => 'Exceeded',
    ];

    public function __construct(private PlanningOrganization $organization, private TargetHierarchy $hierarchy) {}

    private function offices(User $user): array
    {
        $ids = $this->hierarchy->managedOfficeIds($user);
        if ($user->hasRole('Planning Officer')) {
            $ids = array_merge($ids, $this->organization->ownedOfficeIds($user));
        }

        return array_unique($ids);
    }

    public function dashboard(User $user, array $filters, bool $personal = false): array
    {
        $periods = EvaluationCycle::orderByDesc('year')->orderByDesc('semester')->get();
        $current = $periods->where('status', 'open')->sortByDesc('opened_at')->first();
        $selected = $filters['period'] ?? ($current?->id ?? 'all');
        $period = $selected === 'all' ? null : $periods->findOrFail($selected);
        $state = $filters['status'] ?? 'all';
        $search = trim($filters['q'] ?? '');
        $rows = $this->planned($user, $period, $personal)
            ->concat($this->officeAssignments($user, $period, $personal))
            ->concat($this->manual($user, $period, $personal))
            ->filter(fn ($row) => !$personal || ($row['owner_id'] === $user->id && $row['office_id'] === $user->office_id))
            ->filter(fn ($row) => $search === '' || mb_stripos(implode(' ', [
                $row['person'], $row['office'], $row['title'],
            ]), $search) !== false)
            ->sortBy([['overdue', 'desc'], ['deadline', 'asc'], ['title', 'asc'], ['key', 'asc']])->values();
        $counts = ['all' => $rows->count()];
        foreach (self::STATES as $key => $label) {
            $counts[$key] = $rows->where('state', $key)->count();
        }
        $mine = $rows->filter(fn ($row) => $row['owner_id'] === $user->id && $row['score'] !== null && $row['approval'] === 'Approved');
        $counts['rated'] = $mine->count();
        $counts['overdue'] = $rows->where('overdue', true)->count();
        $rows = match ($state) {
            'all' => $rows,
            'rated' => $mine->values(),
            'overdue' => $rows->where('overdue', true)->values(),
            default => $rows->where('state', $state)->values(),
        };
        $labels = ['all' => 'Total assigned', ...self::STATES, 'overdue' => 'Overdue', 'rated' => 'My rated targets'];
        $params = ['period' => $selected, 'status' => $state, 'q' => $search];

        return compact('rows', 'counts', 'periods', 'period', 'labels', 'params', 'state', 'search');
    }

    private function planned(User $user, ?EvaluationCycle $cycle, bool $personal): Collection
    {
        $plans = $this->organization->visiblePlans($user)->where('state', 'approved')
            ->when($cycle, fn ($q) => $q->where('evaluation_cycle_id', $cycle->id));
        if ($personal) {
            $plans->where('office_id', $user->office_id)->where(fn ($q) => $q->where('employee_id', $user->id)
                ->orWhere(fn ($q) => $q->whereNull('employee_id')->whereHas('office', fn ($o) => $o->where('head_id', $user->id))));
        } elseif (! $user->hasRole('Administrator')) {
            $ids = $this->offices($user);
            $plans->where(function ($q) use ($user, $ids) {
                $q->whereIn('office_id', $ids)->orWhere(function ($own) use ($user) {
                    $own->where('employee_id', $user->id)
                        ->when($user->secondaryOfficeAppointment, fn ($q) => $q->where('office_id', $user->office_id));
                });
                if ($user->hasRole('Campus Director') && $user->office?->campus_id) {
                    $q->orWhereHas('office', fn ($o) => $o->where('campus_id', $user->office->campus_id));
                }
            });
        }
        // Count delegated work once in tracking. On the head's page show the parent as read-only.
        $parents = PerformanceTarget::currentPlanningRevision()->whereNotNull('parent_target_id')
            ->where('contributes_only', false)->whereHas('plan', fn ($q) => $q->where('state', 'approved'));
        $lines = PerformanceTarget::currentPlanningRevision()->whereIn('commitment_plan_id', $plans->select('id'))
            ->when(!$personal, fn ($q) => $q->whereNotIn('id', $parents->select('parent_target_id')))
            ->where('contributes_only', false)
            ->where('needs_reconciliation', false)
            ->with(['plan.employee', 'plan.office.head', 'plan.cycle', 'targetable', 'evaluations'])->get();
        if ($lines->isEmpty()) return collect();
        $delegated = $personal ? PerformanceTarget::assignedChildren($lines->modelKeys())->pluck('parent_target_id')->flip() : collect();
        $summaries = app(CommitmentPlanning::class)->summaries($lines);
        $outputs = new Models($summaries->flatMap(fn ($s) => $s['outputs'])->unique('id')->all());
        $outputs->loadMissing(['analysis', 'target.plan']);
        $visible = array_flip($this->organization->visiblePlanIds($user));

        return $lines->toBase()->map(function ($line) use ($summaries, $visible, $user, $delegated, $personal) {
            $plan = $line->plan;
            $summary = $summaries[$line->id];
            $outputs = $summary['outputs']->filter(fn ($o) => isset($visible[$o->target?->commitment_plan_id]))->sortByDesc('id');
            $files = [];
            foreach ($outputs as $output) {
                foreach ([$output->evidence, ...($output->evidence['attachments'] ?? [])] as $index => $file) {
                    if (empty($file['name']) || empty($file['path'])) continue;
                    $files[] = ['name' => $file['name'], 'url' => route('planning.output-download',
                        $index ? [$output, 'attachment' => $index - 1] : [$output]), 'date' => $output->created_at];
                }
            }
            $owner = $plan->employee ?? $plan->office->head;
            $manual = $line->measurement === 'manual';
            $output = $outputs->first();
            $responsible = $plan->belongsToActiveRecipient($user);
            $canWork = $responsible && $plan->cycle->isOpen() && in_array($line->targetable->status, ['draft','returned'], true);
            $wording = $canWork && ReportCorrection::wordingOnly($line->targetable);
            $accept = $canWork && !$wording && $plan->isPlannerAssigned() && !$plan->agreed_at;
            $canUpload = $canWork && !$accept && !$wording && !$delegated->has($line->id);
            $plan->setRelation('report', $line->targetable);
            $canDelegate = $personal && $canUpload && $plan->canDelegate($user, $line) && $summary['outputs']->isEmpty()
                && $line->evaluations->isEmpty() && !$plan->openAmendment();
            $url = route('planning.show', $plan);
            return $this->row($line, $plan->cycle, $plan->office, $owner, $line->targetable, [
                'key' => 'plan-'.$line->id, 'type' => strtoupper($personal ? ($plan->generationTypeFor($user) ?? $plan->level) : $plan->level), 'files' => $files,
                'required' => $manual ? null : $line->quantity, 'actual' => $summary['reported'],
                'validated' => $summary['validated'], 'unit' => $line->measurement === 'rate' ? '%' : $line->unit,
                'details' => $output?->details, 'ai' => $this->analysis($output?->analysis),
                'review' => $output ? ($outputs->whereNull('validated_at')->isEmpty() ? 'Validated' : 'Pending validation')
                    : ($plan->isPlannerAssigned() && ! $plan->agreed_at ? 'Awaiting acceptance' : 'No submission'),
                'rating' => $this->score($line, $plan->employee_id),
                'url' => $url.($accept ? '#accept-targets' : ($wording ? '#report-correction' : '#target-'.$line->id)),
                'action' => $accept ? 'Review and accept' : ($wording ? 'Correct wording' : 'View plan'),
                'upload' => $canUpload ? route('planning.show', [$plan, 'upload' => $line->id]).'#mov-'.$line->id : null,
                'delegated' => $delegated->has($line->id),
                'delegate' => $canDelegate ? route('planning.show', [$plan, 'delegate' => $line->id]).'#delegate-'.$line->id : null,
            ]);
        });
    }

    private function officeAssignments(User $user, ?EvaluationCycle $cycle, bool $personal): Collection
    {
        $admin = !$personal && $user->hasRole('Administrator');
        $ids = $personal ? [] : $this->offices($user);
        $targets = OfficeTarget::whereNull('performance_target_id')
            ->when($personal, fn ($q) => $q->whereHas('offices', fn ($o) => $o->whereKey($user->office_id ?? 0)))
            ->when($cycle, fn ($q) => $q->where('evaluation_cycle_id', $cycle->id))
            ->when(! $admin, fn ($q) => $q->where(fn ($q) => $q->assignedTo($user)
                ->orWhereHas('offices', fn ($o) => $o->whereIn('offices.id', $ids))))
            ->with(['offices.head', 'assignedEmployees', 'evaluationCycle'])->get();
        if ($targets->isEmpty()) return collect();
        $scope = fn ($q, $column) => $q->whereIn('office_target_id', $targets->modelKeys())
            ->when(! $admin, fn ($q) => $q->where(fn ($q) => $q->where($column, $user->id)->orWhereIn('office_id', $ids)));
        $files = $scope(TargetMov::query(), 'user_id')->with(['analysis', 'planningReview'])->latest('id')->get()
            ->groupBy(fn ($file) => "$file->office_target_id-$file->office_id-$file->user_id");
        $reports = $scope(Ipcr::query(), 'employee_id')->with('ratingEvaluation')->latest('id')->get()
            ->groupBy(fn ($ipcr) => "$ipcr->office_target_id-$ipcr->employee_id");
        $rows = collect();
        foreach ($targets as $target) {
            foreach ($target->offices as $office) {
                $managed = $admin || in_array($office->id, $ids, true);
                $people = $target->assignedEmployees->where('office_id', $office->id);
                $allocated = $office->pivot->allocated_target_value ?? ($target->offices->count() === 1 ? $target->target_value : null);
                $url = route('office-targets.show', $target);
                if ($people->isEmpty() && $managed) {
                    $rows->push($this->row($target, $target->evaluationCycle, $office, $office->head, null, [
                        'key' => "office-$target->id-$office->id", 'type' => 'Office', 'required' => $allocated,
                        'review' => 'Office assignment', 'url' => $url, 'action' => 'View office target',
                    ]));
                }
                foreach ($people as $person) {
                    if (! $managed && ($person->id !== $user->id || $office->id !== $user->office_id)) continue;
                    $pivot = $person->pivot;
                    $items = $files->get("$target->id-$office->id-$person->id", collect());
                    $report = $reports->get("$target->id-$person->id", collect())
                        ->first(fn ($r) => ! $r->office_id || $r->office_id === $office->id);
                    $context = json_decode($report?->getRawOriginal('target_context') ?? 'null', true) ?? [];
                    $latest = $this->batch($items);
                    $first = $latest->first();
                    $review = $first?->planningReview?->action;
                    $done = $pivot->completed_value ?? ($pivot->completed_at ? $pivot->allocated_target_value : null);
                    $own = $person->id === $user->id && $office->id === $user->office_id;
                    $open = $own && (!$target->evaluationCycle || $target->evaluationCycle->isOpen());
                    $wording = $open && $report && ReportCorrection::wordingOnly($report);
                    $upload = $open && $pivot->accepted_at && !$wording && (!$report || in_array($report->status, ['draft','returned'], true));
                    $rows->push($this->row($target, $target->evaluationCycle, $office, $person, $report, [
                        'key' => "person-$target->id-$office->id-$person->id", 'type' => 'IPCR',
                        'required' => $pivot->allocated_target_value, 'actual' => $done,
                        'details' => $report?->isApproved() ? ($context['submitted_accomplishment'] ?? $first?->accomplishment) : $first?->accomplishment,
                        'files' => $this->files($items, true), 'ai' => $this->analysis($first?->analysis),
                        'review' => $review ?? ($first ? 'MOV submitted' : ($pivot->accepted_at ? 'Accepted' : 'Awaiting acceptance')),
                        'rating' => $report?->average_rating ?? ($report?->ratingEvaluation?->employee_id === $person->id ? $report->ratingEvaluation->rating : null),
                        'url' => $wording ? route('ipcrs.show', $report).'#report-correction' : $url.'#target-movs',
                        'action' => $wording ? 'Correct wording' : ($open && !$pivot->accepted_at ? 'Review and accept' : 'Open target and MOV'),
                        'upload' => $upload ? route('movs.create', ['office_target_id' => $target->id]) : null,
                    ]));
                }
            }
        }

        return $rows;
    }

    private function batch(Collection $files): Collection
    {
        $batch = $files->first()?->submission_context['batch_id'] ?? null;

        return $batch ? $files->filter(fn ($file) => ($file->submission_context['batch_id'] ?? null) === $batch)->sortBy('id')
            : $files->take(1);
    }

    public function legacyTargets(User $viewer, bool $write = false): Builder
    {
        $offices = $this->offices($viewer);

        return PerformanceTarget::whereNull('commitment_plan_id')
            ->whereHasMorph('targetable', array_values(PcrCompliance::REPORTS), function ($q, $type) use ($viewer, $offices, $write) {
                if ($write) $q->whereIn('status', ['draft', 'returned']);
                if ($type === Ipcr::class) $q->whereNull('office_target_id');
                if (! $write && $viewer->hasRole('Administrator')) return;

                $q->where(function ($owner) use ($viewer, $type, $offices, $write) {
                    if ($type === Opcr::class) {
                        $owner->whereHas('office', fn ($o) => $o->where('head_id', $viewer->id));
                    } else {
                        $owner->where('employee_id', $viewer->id);
                    }
                    if ($type !== Ipcr::class) $owner->orWhere('prepared_by', $viewer->id);
                    if (! $write) {
                        $owner->orWhere(fn ($reports) => $type === Opcr::class
                            ? $reports->whereIn('office_id', $offices)
                            : $reports->forReportOffices($offices));
                    }
                });
                if ($viewer->secondaryOfficeAppointment && ! $viewer->hasRole('Planning Officer')) {
                    $scope = array_unique([...$offices, $viewer->office_id]);
                    if ($type === Opcr::class) {
                        $q->whereIn('office_id', $scope);
                    } else {
                        $q->forReportOffices($scope);
                    }
                }
            });
    }

    private function manual(User $user, ?EvaluationCycle $cycle, bool $personal): Collection
    {
        $targets = $this->legacyTargets($user)
            ->when($personal, fn ($q) => $q->whereHasMorph('targetable', array_values(PcrCompliance::REPORTS),
                fn ($r, $type) => $type === Opcr::class
                    ? $r->whereHas('office', fn ($o) => $o->where('head_id', $user->id))
                        ->when($user->secondaryOfficeAppointment, fn ($q) => $q->where('office_id', $user->office_id))
                    : $r->where('employee_id', $user->id)
                        ->when($user->secondaryOfficeAppointment, fn ($q) => $q->forReportOffices([$user->office_id]))))
            ->with(['targetable' => fn (MorphTo $morph) => $morph->morphWith([
                Opcr::class => ['office.head', 'evaluationCycle'],
                Dpcr::class => ['employee.office', 'reportOffice', 'opcr.evaluationCycle'],
                Upcr::class => ['employee.office', 'reportOffice', 'opcr.evaluationCycle', 'dpcr.opcr.evaluationCycle'],
                Ipcr::class => ['employee.office', 'reportOffice', 'upcr.opcr.evaluationCycle', 'upcr.dpcr.opcr.evaluationCycle'],
            ])])->get();
        foreach ($targets as $target) {
            $target->targetable?->setRelation('commitmentPlan', null);
            if ($target->targetable instanceof Ipcr) $target->targetable->setRelation('officeTarget', null);
        }
        $targets = $targets->filter(fn ($t) => $t->targetable && (! $cycle || $cycle->is(app(PcrCompliance::class)->cycle($t->targetable))));
        $targets->loadMissing(['accomplishments.submittedBy', 'evaluations', 'movs.analysis', 'movs.uploadedBy']);
        $managed = $this->hierarchy->managedOfficeIds($user);
        $privileged = $user->hasAnyRole(['Administrator', 'Planning Officer']);

        return $targets->toBase()->map(function ($target) use ($user, $managed, $privileged) {
            $report = $target->targetable;
            $office = $report instanceof Opcr ? $report->office : $report->responsibleOffice();
            $cycle = app(PcrCompliance::class)->cycle($report);
            $person = $report instanceof Opcr ? $office?->head : $report->employee;
            $entries = $target->accomplishments->sortByDesc('id');
            $items = $target->movs->filter(fn ($file) => $privileged || $file->uploaded_by === $user->id
                || in_array($file->uploadedBy?->office_id, $managed, true))->sortByDesc('id');
            $first = $this->batch($items)->first();
            $last = $entries->first();
            $own = $person?->id === $user->id || (! $report instanceof Ipcr && $report->prepared_by === $user->id);
            $wording = $own && ReportCorrection::wordingOnly($report);
            $editable = $own && !$wording && ! $user->hasRole('Administrator') && (! $cycle || $cycle->isOpen())
                && in_array($report->status, ['draft', 'returned'], true);
            return $this->row($target, $cycle, $office, $person ?? $last?->submittedBy, $report, [
                'key' => 'report-'.$target->id, 'type' => strtoupper(class_basename($report)),
                'required' => 100, 'unit' => '%', 'actual' => $last?->completion_percentage,
                'details' => $last?->details ?? $first?->description, 'files' => $this->files($items, false),
                'ai' => $this->analysis($first?->analysis),
                'rating' => $this->score($target, $report instanceof Ipcr ? $report->employee_id : null),
                'review' => $last ? 'Progress reported' : ($first ? 'MOV submitted' : 'No submission'),
                'url' => $wording ? route(strtolower(class_basename($report)).'s.show', $report).'#report-correction'
                    : ($editable && ! $last ? route('accomplishments.create', ['target' => $target->id]) : null),
                'action' => $wording ? 'Correct wording' : 'Record progress', 'entries' => $entries, 'editable' => $editable,
                'upload' => $editable && ($report instanceof Ipcr || $report->prepared_by === $user->id)
                    ? route('movs.create', ['performance_target_id' => $target->id]) : null,
            ]);
        });
    }

    private function files(Collection $files, bool $office): array
    {
        return $files->map(fn ($file) => ['name' => $file->original_name, 'date' => $file->created_at,
            'url' => route($office ? 'target-movs.download' : 'movs.download', $file)])->values()->all();
    }

    private function score(PerformanceTarget $target, ?int $person)
    {
        return $target->evaluations->when($person, fn ($q) => $q->where('employee_id', $person))
            ->sortByDesc('id')->first()?->rating;
    }

    private function analysis($analysis): array
    {
        if (! $analysis) return ['label' => 'No analysis', 'summary' => null];
        if (! $analysis->isReady()) {
            return ['label' => $analysis->isProcessing() ? 'Processing' : 'Analysis unavailable', 'summary' => null];
        }
        $facts = $analysis->findings ?? [];
        $label = match (true) {
            ! empty($facts['unreadable_evidence']) => 'Unreadable MOV',
            ! empty($facts['followup_questions']) => 'Follow-up needed',
            ($facts['reported_quantity_supported'] ?? null) === false => 'Check quantity',
            ($facts['supported'] ?? null) === false || ($facts['satisfies_target'] ?? null) === false => 'Needs review',
            ($facts['supported'] ?? null) === true => 'Supported',
            default => 'Analyzed',
        };
        $verified = $facts['verified_completed_value'] ?? null;
        return ['label' => $label, 'summary' => implode(' ', array_filter([
            $analysis->statement ?: $analysis->summary, is_numeric($verified) ? "AI-supported quantity $verified." : null, $analysis->evidenceRemarks(),
        ]))];
    }

    private function row($target, $cycle, $office, $person, $report, array $data): array
    {
        $data += [
            'files' => [], 'ai' => $this->analysis(null), 'details' => null, 'actual' => null, 'validated' => null,
            'rating' => null, 'unit' => $target instanceof OfficeTarget ? $target->unit_of_measure : $target->unit, 'entries' => [], 'editable' => false, 'upload' => null,
        ];
        $required = (float) $data['required'];
        $actual = (float) $data['actual'];
        $percent = $required > 0 && ($data['actual'] !== null || ! $data['files']) ? round(100 * $actual / $required, 2) : null;
        $state = match (true) {
            $actual > $required && $required > 0 => 'exceeded',
            $actual === $required && $required > 0 => 'completed',
            $actual > 0 || $data['files'] || ($required <= 0 && filled($data['details'])) => 'progress',
            default => 'pending',
        };
        $deadline = $target->deadline?->toDateString();
        $overdue = $deadline && $deadline < now('Asia/Manila')->toDateString() && in_array($state, ['pending','progress'], true);
        $format = fn ($v) => $v === null ? '—' : rtrim(rtrim(number_format((float) $v, 2, '.', ''), '0'), '.');
        $unit = $data['unit'] === '%' ? '%' : ' '.$data['unit'];
        $amount = fn ($value) => $value === null ? '—' : $format($value).$unit;
        return $data + [
            'title' => $target instanceof OfficeTarget ? $target->title : $target->target, 'indicator' => $target->success_indicator,
            'owner_id' => $person?->id, 'office_id' => $office?->id, 'person' => $person?->name ?? 'Office assignment', 'office' => $office?->name ?? 'Office not recorded',
            'period' => $cycle?->label ?? 'Period not recorded', 'deadline' => $deadline, 'due' => $target->deadline?->format('M j, Y'),
            'state' => $state, 'overdue' => $overdue, 'percent' => $percent,
            'progress' => $percent === null ? 'Unmeasured' : $format($percent).'%',
            'allocated' => $amount($data['required']), 'reported' => $amount($data['actual'] ?? ($required > 0 && ! $data['files'] ? 0 : null)),
            'confirmed' => $amount($data['validated']), 'approval' => $report ? ucfirst($report->status) : 'No PCR yet',
            'score' => $data['rating'] === null ? null : number_format((float) $data['rating'], 2),
        ];
    }
}
