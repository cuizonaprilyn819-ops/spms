<?php

namespace App\Services;

use App\Models\{Dpcr, Ipcr, Opcr, Upcr};

/** The same form fields and target rows feed live exports and frozen period copies. */
class PcrForm
{
    public function cycleLabel(string $type, object $record): string
    {
        if ($record->commitmentPlan) {
            return $record->commitmentPlan->cycle->label;
        }
        $cycle = match ($type) {
            'opcr' => $record->evaluationCycle,
            'dpcr' => $record->opcr?->evaluationCycle,
            'upcr' => $record->campusOpcr()?->evaluationCycle,
            'ipcr' => $record->officeTarget?->evaluationCycle ?? $record->upcr?->campusOpcr()?->evaluationCycle,
        };

        return $cycle?->label ?? 'No cycle';
    }

    public function officeLabel(string $type, object $record): string
    {
        if ($record->commitmentPlan) {
            return $record->commitmentPlan->office->name;
        }
        $office = match ($type) {
            'opcr' => $record->office,
            'dpcr' => $record->responsibleOffice() ?? $record->opcr?->office,
            'upcr' => $record->responsibleOffice() ?? $record->campusOpcr()?->office,
            'ipcr' => $record->responsibleOffice() ?? $record->upcr?->campusOpcr()?->office,
        };

        return $office?->name ?? 'No office';
    }

    public function employeeLabel(string $type, object $record): string
    {
        return match ($type) {
            'opcr' => 'Office level',
            'dpcr', 'upcr', 'ipcr' => $record->employee?->name ?? 'No employee',
        };
    }

    /**
     * @return array<string, mixed>
     */
    public function form(string $type, object $record, bool $schoolPdf, bool $combineAssignedTargets, bool $ratedOnly, bool $archive = false, bool $draft = false, bool $forCorrection = false): array
    {
        $targetLines = ($record->commitmentPlan ? $record->commitmentPlan->targets()->get() : $record->performanceTargets)
            ->loadMissing(['movs.analysis', 'accomplishments', 'evaluations']);
        if ($record instanceof Ipcr && $ratedOnly) {
            foreach ($targetLines as $target) {
                $target->setRelation('evaluations', $target->evaluations->where('employee_id', $record->employee_id)->values());
            }
        }
        $summaries = $draft ? collect() : app(CommitmentPlanning::class)->summaries($targetLines->whereNotNull('commitment_plan_id'));
        $total = $targetLines->count();
        if ($ratedOnly) {
            $decisions = app(PcrDecisions::class);
            $events = $record->commitmentPlan && !$record->isFinished() ? $decisions->latest($record->commitmentPlan) : collect();
            $targetLines = $targetLines->filter(fn ($target) => $decisions->qualifies(
                $record, $target, $summaries->get($target->id), $events->get($target->id)
            ))->values();
            $summaries = $summaries->only($targetLines->modelKeys());
        }
        $partial = $ratedOnly && (!$record->isFinished() || $total !== $targetLines->count());
        $files = new \Illuminate\Database\Eloquent\Collection($summaries->flatMap(fn ($s) => $s['outputs'])->unique('id')->all());
        $files->loadMissing('analysis');
        $rows = $targetLines->map(fn ($target): array => $this->formRow($type, $record, $target, $summaries->get($target->id), $ratedOnly))->values()->all();
        $matrix = app(PcrTargetMatrix::class)->data($type, $record, $targetLines, $rows, $summaries, $combineAssignedTargets, $ratedOnly, $archive, $draft);
        if ($forCorrection) return $matrix['wording'];
        $combined = $combineAssignedTargets && $record instanceof Ipcr && $record->office_target_id && $matrix['lines']->count() > 1;
        $rows = $matrix['lines']->map(function ($line) use ($type) {
            $row = $line['row'];
            $row[0] = implode("\n", array_filter([$line['category'], $type === 'ipcr' ? '' : $line['goal'], $row[0]]));

            return $row;
        })->all();
        if ($record instanceof Opcr && !$ratedOnly && !$draft) {
            foreach (app(\App\Services\CampusPcrOverview::class)->saved($record)['rows'] ?? [] as $campusRow) {
                if (str_starts_with($campusRow['id'], 'office-') || str_starts_with($campusRow['id'], 'performance-')) continue;
                $rows[] = [$campusRow['title'], '', $campusRow['indicator'], ...array_fill(0, 8, '')];
            }
        }

        $schoolFormat = $schoolPdf && $type === 'ipcr' ? app(\App\Services\IpcrPdfFormat::class)->data($record, $matrix, $ratedOnly) : [];
        if ($combined && $schoolFormat) {
            $schoolFormat = array_replace($schoolFormat, ['approval_date' => '', 'average' => '', 'adjectival' => '', 'comments' => '']);
        }
        if ($schoolPdf && (in_array($type, ['upcr', 'dpcr'], true) || ($type === 'opcr' && ($draft || $ratedOnly)))) {
            $schoolFormat = app(\App\Services\OrganizationalSchoolFormat::class)->data($record, $targetLines, $matrix, $type);
        }

        if (($draft || $partial) && $schoolFormat) {
            $schoolFormat = array_replace($schoolFormat, [
                'approval_date' => '', 'average' => '', 'overall' => '', 'adjectival' => '', 'comments' => '',
            ]);
        }

        $overall = null;
        if ($ratedOnly && !$partial && !$combined && ($record->commitmentPlan || $record instanceof Opcr) && $targetLines->isNotEmpty()) {
            $overall = app(HrIpcrRating::class)->weighted($targetLines->map(function ($target) {
                $evaluation = $target->evaluations->sortByDesc('created_at')->first();

                return ['weight' => (float) $target->weight, 'rating' => (float) $evaluation->rating,
                    'weighted' => (float) $evaluation->computed_rating];
            }));
            if ($overall) {
                $overall = number_format($overall['score'], 2).' · '.\App\Models\Evaluation::finalAdjectivalRating($overall['score']);
            }
        }
        $responsibleName = $record->commitmentPlan?->employee?->name ?? $record->commitmentPlan?->office?->head?->name;
        if (!$draft && !$partial) $responsibleName = null;
        $modeLabel = $draft ? 'Draft' : ($ratedOnly ? ($partial ? ($type === 'opcr' ? 'Final · Reviewed targets only' : 'Final · Approved targets only') : 'Final') : '');
        $heading = $schoolPdf && $type === 'dpcr' && !$modeLabel
            ? 'DEVELOPMENT PERFORMANCE COMMITMENT AND REVIEW (DPCR)' : $this->formHeading($type);

        return [
            'heading' => ($modeLabel ? $modeLabel.' — ' : '').$heading,
            'mode_label' => $modeLabel,
            'overall' => $overall,
            'partial' => $partial,
            'school_format' => $schoolFormat,
            'approved' => !$draft && !$partial && ! $combined && $record->isApproved(),
            'linked_pcrs' => $record instanceof Ipcr ? app(\App\Services\ReportTargetContext::class)->linkedPcrs($record->upcr) : [],
            'strategic_program' => app(\App\Services\ReportTargetContext::class)->display($record)['strategic_program'] ?? null,
            'program_outcome' => app(\App\Services\ReportTargetContext::class)->display($record)['program_outcome'] ?? null,
            'success_indicators' => $ratedOnly ? null : $record->success_indicators,
            'commitment' => $this->commitmentStatement($type, $record, $responsibleName),
            'evaluation_period' => $this->periodLabel($type, $record),
            'prepared_name' => (string) ($responsibleName ?? $record->preparedBy?->name ?? $this->employeeLabel($type, $record)),
            'prepared_position' => $this->preparedPosition($type, $record),
            'reviewed_by' => $type === 'opcr' ? $record->internalReviewer()?->name : ($type === 'ipcr' ? ($record->commitmentPlan?->reviewer?->name ?? ($record->office_target_id ? $record->approvedBy?->name ?? 'Reviewer' : $record->upcr?->employee?->name ?? 'Reviewer')) : null),
            'approved_by' => $type === 'opcr' ? '' : (string) ($record->approvedBy?->name ?? $record->commitmentPlan?->reviewer?->name ?? $this->defaultApprover($type)),
            'approved_position' => $type === 'opcr' ? '' : ($record->commitmentPlan
                ? (($record->approvedBy ?? $record->commitmentPlan->reviewer)?->positionTitle?->title ?? 'Designated reviewer')
                : $this->approvedPosition($type)),
            'approval_date' => !$draft && !$partial && $record->isApproved() ? $record->approved_at?->format('F j, Y') : null,
            'rating_scale' => ['5 - Outstanding', '4 - Very Satisfactory', '3 - Satisfactory', '2 - Unsatisfactory', '1 - Poor'],
            'rows' => $rows,
            'mov_appendix' => $matrix['appendix'],
        ];
    }

    /**
     * @return array<int, string>
     */
    public function formHeaders(string $type): array
    {
        return match ($type) {
            'dpcr' => ['Objectives', 'Program/Project/Activity (PPA)', 'Success Indicators (Targets + Measures)', 'Allotted Budget', 'Division/Individuals Accountable', 'Accomplishments', 'Q', 'E', 'T', 'A', 'Remarks'],
            'upcr' => ['MFO/PAP', 'Success Indicators (Targets + Measures)', 'Allotted Budget', 'Division/Individuals Accountable', 'Actual Accomplishment', 'Q', 'E', 'T', 'A', 'Remarks'],
            'ipcr' => ['Success Indicator (Target + Measure)', 'Allotted Budget', 'Actual Accomplishments', 'Q', 'E', 'T', 'A', 'Remarks'],
            default => ['Program', 'Program Outcomes', 'Success Indicator (Target + Measure)', 'Allotted Budget', 'Division/Individuals Accountable', 'Accomplishments', 'Q1', 'E2', 'T3', 'A4', 'Remarks'],
        };
    }

    /**
     * @return array<int, string>
     */
    private function formRow(string $type, object $record, object $target, ?array $summary, bool $ratedOnly): array
    {
        $latestAccomplishment = $target->accomplishments->sortByDesc('created_at')->first();
        $latestEvaluation = $target->evaluations
            ->when($type === 'ipcr', fn ($scores) => $scores->where('employee_id', $record->employee_id))
            ->sortByDesc('created_at')->first();
        $quality = $latestEvaluation ? number_format((float) ($latestEvaluation->quality_rating ?? $latestEvaluation->rating), 2) : '';
        $efficiency = $latestEvaluation ? number_format((float) ($latestEvaluation->efficiency_rating ?? $latestEvaluation->rating), 2) : '';
        $timeliness = $latestEvaluation ? number_format((float) ($latestEvaluation->timeliness_rating ?? $latestEvaluation->rating), 2) : '';
        $average = $latestEvaluation ? number_format((float) $latestEvaluation->rating, 2) : '';
        $computed = $latestEvaluation ? number_format((float) $latestEvaluation->computed_rating, 2) : '';
        $remarks = trim(($latestEvaluation?->remarks ?? '').' '.($latestEvaluation?->adjectival_rating ? '['.$latestEvaluation->adjectival_rating.']' : ''));
        $evidenceStatements = $target->movs
            ->when($type === 'ipcr', fn ($files) => $files->where('uploaded_by', $record->employee_id))
            ->map(fn ($mov) => $mov->analysis?->isReady() ? $mov->analysis->statement : null)->filter()->unique()->implode("\n\n");
        $wording = ReportCorrection::fields($record, 'performance-'.$target->id);
        $accomplishment = $latestAccomplishment ? 'Reported completion: '.$latestAccomplishment->completion_percentage.'%' : '';
        $details = $wording['statement'] ?? ($evidenceStatements ?: ($latestAccomplishment?->details ?? ''));
        if (filled($details)) {
            $accomplishment = trim($accomplishment."\n".$details);
        }
        if ($summary !== null) {
            $outputs = $target->contributes_only ? $summary['outputs']->where('performance_target_id', $target->id) : $summary['outputs'];
            $planningStatements = $outputs->each(fn ($output) => $output->loadMissing('analysis'))->map(fn ($output) => $output->analysis?->isReady() ? $output->analysis->statement : null)->filter()->unique()->implode("\n\n");
            $planningStatements = $wording['statement'] ?? $planningStatements;
            $accomplishment = 'Committed: '.$target->quantity.' '.$target->unit.'; Reported: '.($summary['reported'] ?? 'Unavailable').'; Validated: '.($summary['validated'] ?? 'Unavailable').'; Unallocated: '.($summary['unallocated'] ?? 'Not applicable');
            if ($type === 'ipcr' && $record->commitmentPlan?->isPlannerAssigned() && $target->measurement === 'count') {
                $latest = $outputs->sortByDesc('id')->first();
                $verified = $latest?->analysis?->isReady() ? ($latest->analysis->findings['verified_completed_value'] ?? null) : null;
                $accomplishment .= '; AI-supported: '.($verified ?? 'Not established');
            }
            if ($ratedOnly && !$target->contributes_only) {
                $subject = $type === 'ipcr' ? 'I' : $record->commitmentPlan->office->name;
                $validated = $summary['validated'];
                $accomplishment = match ($target->measurement) {
                    'count', 'shared' => $subject.' completed '.$validated.' '.((float) $validated === 1.0 ? \Illuminate\Support\Str::singular($target->unit) : $target->unit).' (target '.(float) $target->quantity.').',
                    'rate' => $validated === null ? '' : $subject.' achieved '.$validated.'% (standard '.(float) $target->quantity.'%).',
                    default => $planningStatements,
                };
                if (($type === 'ipcr' || isset($wording['statement'])) && $planningStatements && $accomplishment !== $planningStatements) {
                    $accomplishment .= "\n".$planningStatements;
                }
            } elseif ($planningStatements !== '') {
                $accomplishment .= "\n\n".$planningStatements;
            }
            if ($outputs->isEmpty() && ! $latestAccomplishment && ! $latestEvaluation) $accomplishment = '';
            $source = $target->parent_target_id ? '; source #'.$target->parent_target_id : '';
            if (!$ratedOnly) $remarks = trim($remarks.' Root OPCR target #'.$target->root_target_id.$source.'; revision '.$target->plan_revision.($target->needs_reconciliation ? '; reconciliation required' : ''));
        }

        if ($type === 'ipcr') {
            return [
                (string) $target->success_indicator,
                '',
                $accomplishment,
                $quality,
                $efficiency,
                $timeliness,
                $average,
                $remarks,
            ];
        }

        $base = [
            (string) $target->target,
            (string) $target->success_indicator,
            '',
            $this->employeeLabel($type, $record),
            $accomplishment,
            $quality,
            $efficiency,
            $timeliness,
            $average,
            $remarks,
        ];

        if ($type === 'upcr') {
            return $base;
        }

        return [
            (string) $target->target,
            (string) ($record->title ?? ''),
            (string) $target->success_indicator,
            '',
            $this->employeeLabel($type, $record),
            $accomplishment,
            $quality,
            $efficiency,
            $timeliness,
            $average,
            $remarks,
        ];
    }

    private function formHeading(string $type): string
    {
        return match ($type) {
            'dpcr' => 'A. DIVISION PERFORMANCE COMMITMENT AND REVIEW (DPCR)',
            'upcr' => 'UNIT PERFORMANCE COMMITMENT AND REVIEW (UPCR)',
            'ipcr' => 'INDIVIDUAL PERFORMANCE COMMITMENT AND REVIEW (IPCR)',
            default => 'OFFICE PERFORMANCE COMMITMENT AND REVIEW (OPCR)',
        };
    }

    private function commitmentStatement(string $type, object $record, ?string $responsibleName): string
    {
        $name = $responsibleName ?? ($type === 'opcr' ? $record->preparedBy?->name : $this->employeeLabel($type, $record));
        $role = $this->preparedPosition($type, $record);

        return 'I, '.($name ?: 'employee').', '.$role.', commit to deliver and agree to be rated on the attainment of the following targets in accordance with the indicated measures for the period '.$this->periodLabel($type, $record).'.';
    }

    private function periodLabel(string $type, object $record): string
    {
        if ($record->commitmentPlan) {
            return $record->commitmentPlan->cycle->label;
        }
        $cycle = match ($type) {
            'opcr' => $record->evaluationCycle,
            'dpcr' => $record->opcr?->evaluationCycle,
            'upcr' => $record->campusOpcr()?->evaluationCycle,
            'ipcr' => $record->officeTarget?->evaluationCycle ?? $record->upcr?->campusOpcr()?->evaluationCycle,
        };

        if (! $cycle) {
            return 'the selected evaluation period';
        }

        $months = str_contains(strtolower($cycle->semester), '1st') ? 'January to June' : 'July to December';

        return $months.' '.$cycle->year;
    }

    private function preparedPosition(string $type, object $record): string
    {
        return match ($type) {
            'opcr' => ($record->internalReviewOnly() ? 'Campus Director of ' : 'Office Head of ').$this->officeLabel($type, $record),
            'dpcr' => 'Division/College personnel of '.$this->officeLabel($type, $record),
            'upcr' => 'Unit personnel of '.$this->officeLabel($type, $record),
            'ipcr' => ($record->employee?->positionTitle?->title ?: 'Employee').' of '.$this->officeLabel($type, $record),
        };
    }

    private function defaultApprover(string $type): string
    {
        return match ($type) {
            'dpcr' => 'Vice President / Campus Director',
            'upcr' => 'College Dean / Office Head',
            'ipcr' => 'College Dean / Office Head',
            default => 'Campus Director',
        };
    }

    private function approvedPosition(string $type): string
    {
        return match ($type) {
            'dpcr' => 'Vice President for Academic Affairs',
            'upcr' => 'College Dean',
            'ipcr' => 'College Dean',
            default => 'Campus Director',
        };
    }
}
