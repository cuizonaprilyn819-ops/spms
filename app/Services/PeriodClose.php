<?php

namespace App\Services;

use App\Models\{EvaluationCycle, Ipcr, Opcr, PeriodPcrArchive, WorkflowAudit};
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

class PeriodClose
{
    public function __construct(private ApprovedPcrRatings $ratings, private PcrForm $forms, private TargetCarryForward $carry) {}

    /** Local checkouts may still be connected to a database awaiting the new migration. */
    public static function ready(): bool
    {
        return ! app()->isLocal() || (\Illuminate\Support\Facades\Schema::hasTable('period_pcr_archives')
            && \Illuminate\Support\Facades\Schema::hasTable('period_target_balances'));
    }

    private function ensureReady(): void
    {
        if (! self::ready()) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'period' => 'Install the period archive migration before opening or closing an evaluation period.',
            ]);
        }
    }

    public function open(EvaluationCycle|array $destination): EvaluationCycle
    {
        $this->ensureReady();
        return DB::transaction(function () use ($destination) {
            // Lock in the same order even if two administrators switch periods at once.
            $periods = EvaluationCycle::orderBy('id')->lockForUpdate()->get();
            $id = $destination instanceof EvaluationCycle ? $destination->id : null;
            foreach ($periods as $period) {
                if ($period->isOpen() && $period->id !== $id) {
                    $this->closeLocked($period);
                }
            }
            $next = $id ? $periods->findOrFail($id) : new EvaluationCycle($destination);
            if (! $next->isOpen()) {
                $next->fill(['status' => 'open', 'opened_at' => now(), 'closed_at' => null])->save();
            }
            $this->carry->open($next, $periods);

            return $next;
        }, 3);
    }

    public function close(EvaluationCycle $period): int
    {
        $this->ensureReady();
        return DB::transaction(fn () => $this->closeLocked(
            EvaluationCycle::lockForUpdate()->findOrFail($period->id)
        ), 3);
    }

    private function closeLocked(EvaluationCycle $period): int
    {
        if (! $period->isOpen()) {
            return 0;
        }

        $period->update(['status' => 'closed', 'closed_at' => now()]);
        $count = 0;
        foreach (PcrCompliance::REPORTS as $type => $model) {
            $reports = $this->reports($period, $type)->whereIn('status', $model::finishedStatuses());
            $this->ratings->onlyRated($reports, $type)
                ->with([...$this->ratings->relations($type), 'preparedBy', 'approvedBy', 'commitmentPlan.reviewer'])
                ->chunkById(40, function ($records) use ($period, $type, &$count) {
                    foreach ($records as $report) {
                        $count += (int) $this->freeze($period, $type, $report);
                    }
                });
        }

        $pending = $this->carry->capture($period, $this);
        WorkflowAudit::record($period, 'Evaluation period closed', ['status' => 'open'], [
            'status' => 'closed', 'new_archives' => $count, 'unfinished_targets' => $pending,
        ]);

        return $count;
    }

    /** A close covers the whole period, including records outside the operator's viewing scope.
     * This internal query never grants read access to the stored copies. */
    public function reports(EvaluationCycle $cycle, string $type): Builder
    {
        $model = PcrCompliance::REPORTS[$type];
        $campus = fn ($q) => $q->withoutGlobalScope('campusPlanningAccess')->where('evaluation_cycle_id', $cycle->id);
        $unit = fn ($q) => $q->withoutGlobalScope('campusPlanningAccess')->underOpcr($campus);

        return $model::withoutGlobalScope('campusPlanningAccess')->where(function ($reports) use ($cycle, $type, $campus, $unit) {
            $reports->whereHas('commitmentPlan', fn ($q) => $q->where('evaluation_cycle_id', $cycle->id))
                ->orWhere(function ($old) use ($cycle, $type, $campus, $unit) {
                    $old->whereDoesntHave('commitmentPlan');
                    match ($type) {
                        'opcr' => $old->where('evaluation_cycle_id', $cycle->id),
                        'dpcr' => $old->whereHas('opcr', $campus),
                        'upcr' => $old->underOpcr($campus),
                        'ipcr' => $old->where(fn ($q) => $q->whereHas('officeTarget', $campus)
                            ->orWhere(fn ($manual) => $manual->whereDoesntHave('officeTarget', fn ($t) =>
                                $t->withoutGlobalScope('campusPlanningAccess')->whereNotNull('evaluation_cycle_id'))
                                ->whereHas('upcr', $unit))),
                    };
                });
        });
    }

    private function freeze(EvaluationCycle $period, string $type, Model $report): bool
    {
        $rating = $this->ratings->summary($report);
        if (! $rating) {
            return false;
        }
        $plan = $report->commitmentPlan;
        $owner = $report instanceof Opcr ? $report->office?->head : $report->employee;
        $form = $this->forms->form($type, $report, false, false, false, archive: true);
        // Never substitute default positions or inferred approvers for historical signatures.
        $form['approved_by'] = $report->approvedBy?->name ?? ($report->status === Opcr::STATUS_FINALIZED ? 'Not required' : 'Not recorded');
        $form['approved_position'] = $report->approvedBy?->positionTitle?->title ?? '';
        $reviewer = $report instanceof Opcr && $report->status === Opcr::STATUS_FINALIZED ? $report->internalReviewer() : $plan?->reviewer;
        $form['reviewed_by'] = $reviewer?->name;
        $form['prepared_name'] = $report->preparedBy?->name ?? 'Not recorded';
        foreach ($form['mov_appendix'] as &$file) {
            foreach (['url', 'preview_url'] as $field) {
                if (isset($file[$field])) {
                    $file[$field] = \App\Support\NotificationUrl::resolve($file[$field]);
                }
            }
        }
        unset($file);
        $summary = [
            'period' => $period->label, 'title' => $report->title, 'person' => $owner?->name,
            'office' => $this->forms->officeLabel($type, $report), 'rating' => $rating,
            'approved_by' => $form['approved_by'], 'approved_on' => $form['approval_date'],
        ];
        $snapshot = [
            'form' => $form, 'headers' => $this->forms->formHeaders($type),
            'targets' => $report->targets, 'remarks' => $report instanceof Ipcr ? $report->rating_remarks : null,
            'revision' => $plan?->revision,
        ];
        $participants = ['owner_id' => $owner?->id, 'prepared_by' => $report->prepared_by,
            'reviewer_id' => $reviewer?->id, 'approved_by' => $report->approved_by];
        $copy = PeriodPcrArchive::firstOrCreate([
            'evaluation_cycle_id' => $period->id, 'type' => $type, 'report_id' => $report->id,
            'digest' => hash('sha256', json_encode([$participants, $summary, $snapshot], JSON_THROW_ON_ERROR)),
        ], [...$participants, 'archived_at' => now(), 'summary' => $summary, 'snapshot' => $snapshot]);

        return $copy->wasRecentlyCreated;
    }
}
