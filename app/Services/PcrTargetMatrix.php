<?php

namespace App\Services;

use App\Models\Ipcr;
use App\Models\Office;
use App\Models\OfficeTarget;
use App\Models\Opcr;
use App\Models\TargetDocumentDraft;
use App\Models\TargetMov;
use App\Support\OfficeTargetProgress;
use Illuminate\Support\Collection;

class PcrTargetMatrix
{
    public function data(string $type, object $report, Collection $targets, array $rows, Collection $summaries, bool $combineAssignedTargets = false, bool $ratedOnly = false, bool $archive = false, bool $draft = false): array
    {
        $legacy = $this->legacyTargets($report, $combineAssignedTargets, $ratedOnly || $draft);
        // A single-target approval must not freeze other assignments from the same period.
        if ($archive && $report instanceof Ipcr && $report->office_target_id) {
            $legacy = $legacy->where('id', $report->office_target_id)->values();
        }
        $sources = TargetDocumentDraft::whereIn('performance_target_id', $targets->map(fn ($target) => $target->root_target_id ?? $target->id))
            ->orWhereIn('office_target_id', $legacy->modelKeys())
            ->orderByDesc('id')->get();
        $planningSources = $sources->whereNotNull('performance_target_id')->groupBy('performance_target_id')->map->first();
        $officeSources = $sources->whereNotNull('office_target_id')->groupBy('office_target_id')->map->first();
        $fileOfficeIds = $report instanceof Ipcr ? [$report->responsibleOffice()?->id]
            : $legacy->flatMap(fn ($target) => $target->offices->modelKeys())->unique()->all();
        $files = $draft ? collect() : TargetMov::whereIn('office_target_id', $legacy->modelKeys())
            ->whereIn('office_id', $fileOfficeIds)
            ->when($report instanceof Ipcr, fn ($query) => $query->where('user_id', $report->employee_id))
            ->with('analysis')->orderBy('id')->get()->groupBy('office_target_id');
        $individualReports = $report instanceof Ipcr && $legacy->isNotEmpty()
            ? Ipcr::where('employee_id', $report->employee_id)->where('office_id', $report->responsibleOffice()?->id)
                ->whereIn('office_target_id', $legacy->modelKeys())->get()->keyBy('office_target_id')
            : collect();
        if ($ratedOnly && $report instanceof Ipcr) {
            $legacy = $legacy->filter(function ($target) use ($individualReports, $report) {
                $individual = (int) $report->office_target_id === $target->id ? $report : $individualReports->get($target->id);
                return $individual?->isApproved() && ($individual->average_rating !== null
                    || ($individual->ratingEvaluation?->employee_id === $individual->employee_id && $individual->ratingEvaluation?->rating !== null));
            });
        }
        $organizational = ($report instanceof \App\Models\Dpcr || $report instanceof \App\Models\Upcr) && ! $report->commitmentPlan;
        $review = $organizational ? app(OrganizationalPcrReview::class)->context($report)['organizational_review'] ?? null : null;
        if ($ratedOnly && !$report instanceof Ipcr) {
            $legacy = $legacy->filter(fn ($target) => $report->isApproved()
                && is_numeric($review['ratings'][$target->id]['average'] ?? null));
        }
        $draftOnly = $draft || ($organizational && in_array($report->status, ['draft', 'returned'], true));
        $childReports = $review && ! $draftOnly ? app(OrganizationalPcrReview::class)->childIpcrs($report)->groupBy('office_target_id') : collect();
        $officeWording = $organizational ? app(OrganizationalPcrReview::class)->context($report)['target_wording'] ?? [] : [];
        $contextFields = $report instanceof Opcr ? app(ReportTargetContext::class)->display($report) : [];
        $campusWording = [];
        if ($report instanceof Opcr) {
            $campusWording = app(CampusPcrOverview::class)->saved($report)['target_wording'] ?? [];
        }
        $appendix = [];
        $lines = collect();

        $wording = [];
        $indicators = [];
        $assignees = collect();
        if (($plan = $report->commitmentPlan) && $targets->isNotEmpty() && ($draft || $ratedOnly || in_array($report->status, ['submitted', 'resubmitted'], true))) {
            $indicators = app(PcrSuggestions::class)->indicators($plan, $targets, $draft || $ratedOnly);
            if ($type !== 'ipcr' && ($draft || $ratedOnly)) {
                $assignees = \App\Models\PerformanceTarget::currentPlanningRevision()
                    ->whereIn('parent_target_id', $targets->modelKeys())
                    ->whereHas('plan', fn ($q) => $q->where('parent_id', $plan->id)
                        ->where('evaluation_cycle_id', $plan->evaluation_cycle_id)->where('state', 'approved'))
                    ->with(['plan.office', 'plan.employee.positionTitle'])->get()->groupBy('parent_target_id');
            }
        }
        foreach ($targets->values() as $index => $target) {
            $source = $planningSources->get($target->root_target_id ?? $target->id)?->proposal ?? [];
            $hierarchy = $source['goal_hierarchy'] ?? $target->scope_metadata['goal_hierarchy'] ?? [];
            $hierarchy['category'] ??= $target->scope_metadata['category'] ?? $target->scope_metadata['weight_budget']['label'] ?? null;
            $documents = $target->movs
                ->when($report instanceof Opcr && !$report->commitmentPlan && $report->internalReviewOnly(), fn ($files) => $files->where('uploaded_by', $report->prepared_by))
                ->when($report instanceof Ipcr, fn ($files) => $files->where('uploaded_by', $report->employee_id))
                ->map(fn ($file) => [
                'key' => 'mov-'.$file->id, 'name' => $file->original_name, 'description' => $file->description,
                'url' => route('movs.download', $file),
            ]);
            if ($summaries->has($target->id)) {
                $outputs = $target->contributes_only
                    ? $summaries[$target->id]['outputs']->where('performance_target_id', $target->id)
                    : $summaries[$target->id]['outputs'];
                $documents = $documents->concat($outputs->filter(fn ($output) => filled($output->evidence['name'] ?? null))
                    ->flatMap(function ($output) {
                        $files = [$output->evidence, ...($output->evidence['attachments'] ?? [])];
                        return collect($files)->map(fn ($file, $index) => [
                            'key' => 'output-'.$output->id.($index ? '-'.$index : ''), 'output_id' => $output->id, 'file_index' => $index,
                            'image_id' => 'output-'.$output->id.'-'.$index,
                            'name' => $file['name'], 'description' => $output->details,
                            'url' => route('planning.output-download', $index ? [$output, 'attachment' => $index - 1] : [$output]),
                        ])->all();
                    }));
            }
            $row = $rows[$index];
            if (isset($campusWording['performance-'.$target->id])) {
                $row[2] = $campusWording['performance-'.$target->id];
            }
            $key = 'performance-'.$target->id;
            $edits = ReportCorrection::fields($report, $key);
            $column = match ($type) { 'ipcr' => 0, 'upcr' => 1, default => 2 };
            $statement = (string) $row[count($row) - 6];
            if ($target->commitment_plan_id || str_starts_with($statement, 'Reported completion:')) {
                $statement = trim(explode("\n", $statement, 2)[1] ?? '');
            }
            $wording[$key] = ['target' => $target->target, 'indicator' => $edits['indicator'] ?? $indicators[$target->id] ?? $row[$column],
                'statement' => $edits['statement'] ?? $statement];
            if (isset($edits['indicator'])) $row[$column] = $edits['indicator'];
            $title = $target->target;
            if (($draft || $ratedOnly) && isset($indicators[$target->id])) {
                if (!isset($edits['indicator']) && !isset($campusWording['performance-'.$target->id])) {
                    $row[$column] = $indicators[$target->id];
                }
                $title = '';
                $row[$column] .= "\nWeight ".(float) $target->weight.'%';
                if ($column) {
                    $names = $assignees->get($target->id, collect())->map(function ($child) {
                        $person = $child->plan->employee;
                        return $person ? ($person->positionTitle?->title ?: $person->name) : $child->plan->office->name;
                    })->filter()->unique()->implode(', ');
                    $row[$column + 2] = $names ?: $report->commitmentPlan->office->name;
                }
                if ($ratedOnly) $documents = $documents->filter(fn ($file) => str_starts_with($file['key'], 'output-'));
            }
            if ($draftOnly) {
                $row = [...array_slice($row, 0, -6), ...array_fill(0, 6, '')];
                $documents = collect();
            }
            if ($type !== 'ipcr') {
                $row[0] = $hierarchy['objective'] ?? $row[0];
                if ($type === 'opcr') {
                    $program = $source['program'] ?? $target->scope_metadata['program'] ?? $contextFields['strategic_program'] ?? null;
                    $row[0] = implode("\n", array_unique(array_filter([$program, $hierarchy['objective'] ?? null]))) ?: $row[0];
                    $row[1] = $source['program_outcome'] ?? $target->scope_metadata['program_outcome'] ?? $contextFields['program_outcome'] ?? '';
                } elseif ($type === 'dpcr') {
                    $row[1] = $source['program'] ?? $target->scope_metadata['program'] ?? $row[1];
                }
            }
            $lines->push($this->line($type, $title, $hierarchy, $row, $documents, $appendix, $target->weight));
        }

        foreach ($legacy as $target) {
            $source = $officeSources->get($target->id)?->proposal ?? [];
            $hierarchy = $source['goal_hierarchy'] ?? [];
            $hierarchy['category'] ??= $source['weight_budget']['label'] ?? $target->strategic_goal ?? $target->strategicObjective?->strategicGoal?->title;
            $hierarchy['objective'] ??= $target->strategic_objective ?? $target->strategicObjective?->title;
            $people = $target->assignedEmployees->whereIn('office_id', $target->offices->modelKeys());
            if ($report instanceof Ipcr) {
                $people = $target->assignedEmployees->where('id', $report->employee_id);
                $required = $people->first()?->pivot->allocated_target_value;
            } else {
                $allocations = $target->offices->pluck('pivot.allocated_target_value')->filter(fn ($value) => $value !== null);
                $required = $allocations->isEmpty() ? null : $allocations->sum();
            }
            $progress = app(OfficeTargetProgress::class)->row($target, $people, $required);
            $unit = $target->unit_of_measure;
            $individual = $individualReports->get($target->id);
            if ($report instanceof Ipcr && (int) $report->office_target_id === $target->id) {
                $individual = $report;
            }
            $key = 'office-'.$target->id;
            $edits = ReportCorrection::fields($individual ?? $report, $key);
            $measure = ($edits['indicator'] ?? ($individual?->success_indicators ?: ($campusWording['office-'.$target->id] ?? $officeWording[$target->id] ?? $target->success_indicator)))
                .($required === null ? '' : "\nAssigned: ".$this->number($required).' '.$unit);
            if ($draft || $ratedOnly) {
                if (is_numeric($target->weight)) $measure .= "\nWeight ".$this->number($target->weight).'%';
                if ($target->deadline) $measure .= "\nDue ".$target->deadline->format('M j, Y');
            }
            $actual = 'Reported: '.$this->number($progress['completed']).' '.$unit
                .($required === null ? '' : ' of '.$this->number($required).' '.$unit);
            $context = json_decode($individual?->getRawOriginal('target_context') ?? 'null', true) ?? [];
            $submittedId = $individual && in_array($individual->status, [Ipcr::STATUS_SUBMITTED, Ipcr::STATUS_RESUBMITTED, Ipcr::STATUS_APPROVED], true)
                ? ($context['submitted_mov_id'] ?? null) : null;
            $currentFiles = $files->get($target->id, collect())->whereIn('office_id', $report instanceof Ipcr ? $fileOfficeIds : $target->offices->modelKeys())
                ->groupBy(fn ($file) => $file->office_id.'-'.$file->user_id)->flatMap(function ($uploads) use ($submittedId) {
                    $latest = $submittedId ? $uploads->firstWhere('id', $submittedId) : $uploads->last();
                    if (! $latest) return [];
                    $batch = $latest->submission_context['batch_id'] ?? null;

                    return $batch ? $uploads->filter(fn ($file) => ($file->submission_context['batch_id'] ?? null) === $batch)->all() : [$latest];
                });
            if ($ratedOnly && $individual && !$submittedId) $currentFiles = collect();
            if ($draftOnly || $review) {
                $children = $childReports->get($target->id, collect());
                $currentFiles = $children->flatMap(function (Ipcr $child) {
                    $file = app(TargetMovReview::class)->submittedFile($child);
                    return $file ? app(EvidenceFiles::class)->group($file) : [];
                })->unique('id');
                $actual = $children->map(function (Ipcr $child) {
                    $context = json_decode($child->getRawOriginal('target_context') ?? 'null', true) ?? [];
                    if (array_key_exists('submitted_accomplishment', $context)) return $context['submitted_accomplishment'];
                    $file = app(TargetMovReview::class)->submittedFile($child);
                    return $file?->analysis?->statement ?? (($file?->submission_context['flow'] ?? null) !== 'files-first' ? $file?->accomplishment : null);
                })->filter()->implode("\n\n");
            }
            $statements = $currentFiles->map(function ($file) {
                if ($file->analysis?->isReady() && filled($file->analysis->statement)) return $file->analysis->statement;

                return ($file->submission_context['flow'] ?? null) !== 'files-first' ? $file->accomplishment : null;
            })->filter()->unique()->implode("\n\n");
            if ($report instanceof Ipcr && ($combineAssignedTargets || ! $report->isApproved() || isset($context['submitted_mov_id']))) {
                $actual = $submittedId && array_key_exists('submitted_accomplishment', $context)
                    ? (string) $context['submitted_accomplishment'] : $statements;
            } elseif (! $draftOnly && ! $review && $statements !== '') {
                $actual .= "\n".$statements;
            }
            $wording[$key] = ['target' => $target->title, 'indicator' => $edits['indicator'] ?? ($individual?->success_indicators ?: ($campusWording[$key] ?? $officeWording[$target->id] ?? $target->success_indicator)),
                'statement' => $edits['statement'] ?? $actual];
            if (isset($edits['statement'])) $actual = $edits['statement'];
            $objective = $hierarchy['objective'] ?? $source['program'] ?? $target->title;
            $accountable = $target->offices->pluck('name')->implode(', ');
            $ratings = array_fill(0, 5, '');
            if ($individual) {
                $ratings = array_map(fn ($value) => $value === null ? '' : number_format((float) $value, 2),
                    [$individual->quality_rating, $individual->efficiency_rating, $individual->timeliness_rating, $individual->average_rating]);
                $ratings[4] = $individual->rating_remarks ?? '';
                if ($ratedOnly && $individual->average_rating === null && ($score = $individual->ratingEvaluation)) {
                    $ratings = array_map(fn ($value) => $value === null ? '' : number_format((float) $value, 2),
                        [$score->quality_rating, $score->efficiency_rating, $score->timeliness_rating, $score->rating]);
                    $ratings[4] = $score->remarks ?? '';
                }
            }
            if (! $draftOnly && isset($review['ratings'][$target->id])) {
                $rating = $review['ratings'][$target->id];
                $ratings = [$rating['q'], $rating['e'], $rating['t'], $rating['average'], $rating['remarks'] ?? ''];
            }
            if ($report instanceof Ipcr) {
                $notes = $submittedId && isset($context['submitted_evidence_remarks']) ? $context['submitted_evidence_remarks']
                    : $currentFiles->map(fn ($file) => $file->analysis?->evidenceRemarks())->filter()->unique()->implode("\n");
                if ($notes !== '') $ratings[4] = trim($ratings[4]."\nAI evidence note: ".$notes);
            }
            $row = match ($type) {
                'ipcr' => [$measure, '', $actual, ...$ratings],
                'upcr' => [$objective, $measure, '', $accountable, $actual, ...$ratings],
                'opcr' => [implode("\n", array_unique(array_filter([$source['program'] ?? null, $objective]))),
                    $source['program_outcome'] ?? '', $measure, '', $accountable, $actual, ...$ratings],
                default => [$objective, $source['program'] ?? '', $measure, '', $accountable, $actual, ...$ratings],
            };
            $documents = $currentFiles->map(fn ($file) => [
                'key' => 'target-mov-'.$file->id, 'name' => $file->original_name, 'description' => $file->accomplishment,
                'url' => route('target-movs.download', $file), 'preview_url' => route('target-movs.preview', $file), 'target_mov_id' => $file->id,
                'target_title' => $target->title,
            ]);
            if ($draft) {
                $row = [...array_slice($row, 0, -6), ...array_fill(0, 6, '')];
                $documents = collect();
            }
            $lines->push([...$this->line($type, $target->title, $hierarchy, $row, $documents, $appendix, $target->weight), 'office_target_id' => $target->id]);
        }

        return [
            'lines' => $lines->sortBy([['category', 'asc'], ['goal', 'asc'], ['objective', 'asc']])->values(),
            'appendix' => array_values($appendix),
            'wording' => $wording,
        ];
    }

    public function legacyTargets(object $report, bool $combineAssignedTargets = false, bool $ratedOnly = false): \Illuminate\Database\Eloquent\Collection
    {
        if ($report->commitmentPlan) {
            return new \Illuminate\Database\Eloquent\Collection;
        }
        $office = $report instanceof Opcr ? $report->office : $report->responsibleOffice();
        $period = app(PcrCompliance::class)->cycle($report)?->id;
        if (! $office || (! $period && (! $report instanceof Ipcr || ! $report->office_target_id))) {
            return new \Illuminate\Database\Eloquent\Collection;
        }
        $ids = [$office->id];
        if (! ($report instanceof Ipcr) && ! ($report instanceof \App\Models\Upcr)) {
            $children = Office::where('campus', $office->campus)->where('campus_id', $office->campus_id)
                ->where('organization_scope', $office->organization_scope)->get(['id', 'parent_office_id'])->groupBy('parent_office_id');
            $frontier = $ids;
            while ($frontier !== []) {
                $frontier = collect($frontier)->flatMap(fn ($id) => $children->get($id, collect())->pluck('id'))
                    ->diff($ids)->unique()->values()->all();
                $ids = [...$ids, ...$frontier];
            }
        }
        $inScope = fn ($offices) => $offices->whereIn('offices.id', $ids);
        $query = OfficeTarget::whereNull('performance_target_id')
            ->with(['offices' => $inScope, 'assignedEmployees', 'strategicObjective.strategicGoal']);
        if ($report instanceof Ipcr) {
            $query->where(function ($assigned) use ($report, $office, $period, $inScope) {
                $assigned->where(fn ($linked) => $linked->whereKey($report->office_target_id)
                    ->where(fn ($offices) => $offices->whereHas('offices', $inScope)->orWhereDoesntHave('offices')));
                if ($period) {
                    $assigned->orWhere(fn ($samePeriod) => $samePeriod->where('evaluation_cycle_id', $period)
                        ->whereHas('offices', $inScope)
                        ->whereHas('assignedEmployees', fn ($people) => $people->whereKey($report->employee_id)->where('users.office_id', $office->id)));
                }
            });
        } else {
            $query->where('evaluation_cycle_id', $period)->whereHas('offices', $inScope);
        }

        $assigned = $query->orderBy('id')->get();
        if (! $report instanceof Ipcr || $ratedOnly) {
            return $assigned;
        }

        $context = json_decode($report->getRawOriginal('target_context') ?? 'null', true) ?? [];
        if (! $combineAssignedTargets && $report->isApproved() && ! isset($context['submitted_mov_id'])) {
            return $assigned;
        }

        $completed = $assigned->filter(fn ($target) => $target->assignedEmployees
            ->firstWhere('id', $report->employee_id)?->pivot->completed_at !== null);
        if ($completed->isEmpty()) {
            return $assigned;
        }

        return ! $combineAssignedTargets && $report->office_target_id ? $assigned->where('id', $report->office_target_id) : $completed;
    }

    private function line(string $type, string $title, array $hierarchy, array $row, Collection $files, array &$appendix, mixed $weight): array
    {
        $references = [];
        foreach ($files as $file) {
            if (! filled($file['name'])) {
                continue;
            }
            $appendix[$file['key']] ??= [...$file, 'reference' => sprintf('MOV-%02d', count($appendix) + 1)];
            $references[] = $appendix[$file['key']]['reference'];
        }
        if ($references !== []) {
            $last = array_key_last($row);
            $row[$last] = trim($row[$last]."\nMOV: ".implode(', ', array_unique($references)));
        }
        $category = $this->heading($hierarchy['category'] ?? '', $hierarchy['category_weight'] ?? null);
        $goal = $this->heading($hierarchy['goal_title'] ?? '', $hierarchy['goal_weight'] ?? null);
        $objective = $hierarchy['objective'] ?? '';
        $indicator = match ($type) { 'ipcr' => 0, 'upcr' => 1, default => 2 };
        if ($title !== '' && ! str_contains($row[$indicator], $title)) {
            $row[$indicator] = $title."\n".$row[$indicator];
        }
        if ($type === 'ipcr') {
            $row[0] = implode("\n", array_filter([$goal, $objective, $row[0]]));
        }

        return compact('category', 'goal', 'objective', 'row', 'weight');
    }

    private function heading(string $name, mixed $weight): string
    {
        return $name !== '' && is_numeric($weight) ? $name.' ('.$this->number($weight).'%)' : $name;
    }

    private function number(int|float|string $number): string
    {
        return rtrim(rtrim(number_format((float) $number, 2, '.', ''), '0'), '.');
    }
}
