<?php

namespace App\Services;

use App\Models\{CommitmentPlan, Dpcr, Ipcr, Office, Opcr, Upcr};
use Illuminate\Support\Collection;

class CampusPcrOverview
{
    public function sources(Opcr $report): Collection
    {
        $directOffices = $this->campusOffices($report)->where('parent_office_id', $report->office_id)->pluck('id')->all();
        if ($plan = $report->commitmentPlan) {
            return CommitmentPlan::where('parent_id', $plan->id)->whereIn('office_id', $directOffices)
                ->whereIn('level', ['dpcr', 'upcr'])->where('state', 'approved')->with('report')->orderBy('id')->get()
                ->pluck('report')->filter()->values();
        }
        $divisions = Dpcr::where('opcr_id', $report->id)->forReportOffices($directOffices)->where('status', Dpcr::STATUS_APPROVED)->get();
        $units = Upcr::where('opcr_id', $report->id)->whereNull('dpcr_id')->forReportOffices($directOffices)->where('status', Upcr::STATUS_APPROVED)->get();

        return collect($divisions->all())->concat($units)->sortBy([['id', 'asc']])->values();
    }

    public function draftSource(Opcr $report, Collection $children): array
    {
        $review = app(OrganizationalPcrReview::class);
        $assigned = app(PcrTargetMatrix::class)->legacyTargets($report)->keyBy('id');
        $ownTargets = ($report->commitmentPlan?->currentTargets()->get() ?? $report->performanceTargets)->keyBy('id');
        $rows = [];
        foreach ($children as $child) {
            $context = $review->context($child);
            $office = $child->responsibleOffice()?->name;
            $legacyIds = $child->commitmentPlan ? collect() : $review->sources($child)->pluck('office_target_id')->unique();
            foreach ($legacyIds as $id) {
                if (! $target = $assigned->get($id)) continue;
                $key = 'office-'.$id;
                $rows[$key] ??= ['id' => $key, 'title' => $target->title, 'indicator' => $target->success_indicator, 'child_wording' => []];
                $rows[$key]['child_wording'][] = ['office' => $office,
                    'indicator' => $context['target_wording'][$id] ?? $target->success_indicator];
            }
            $childTargets = $child->commitmentPlan?->currentTargets()->get() ?? $child->performanceTargets;
            foreach ($childTargets as $target) {
                $parent = $ownTargets->get($target->parent_target_id);
                $basis = $parent ?? $target;
                $key = ($parent ? 'performance-' : 'child-').$basis->id;
                $indicator = $basis->success_indicator ?: $basis->target;
                $rows[$key] ??= ['id' => $key, 'title' => $basis->target, 'indicator' => $indicator, 'child_wording' => []];
                $rows[$key]['child_wording'][] = ['office' => $office, 'indicator' => $target->success_indicator ?: $target->target];
            }
            $indicator = $child->success_indicators ?: $child->targets;
            if ($legacyIds->isEmpty() && $childTargets->isEmpty() && filled($indicator)) {
                $key = ($child instanceof Dpcr ? 'dpcr-' : 'upcr-').$child->id;
                $rows[$key] = ['id' => $key, 'title' => $child->title, 'indicator' => $indicator, 'child_wording' => [['office' => $office, 'indicator' => $indicator]]];
            }
        }

        return ['office' => $report->office?->name, 'report_level' => 'campus',
            'success_indicators' => \Illuminate\Support\Str::limit(collect($rows)->pluck('indicator')->implode("\n"), 5000, ''),
            'target_rows' => array_values($rows)];
    }

    public function progress(Opcr $report): array
    {
        $office = $report->office;
        if (! $office) return [];
        $offices = $this->campusOffices($report)->get(['id', 'parent_office_id'])->groupBy('parent_office_id');
        $managed = $next = [$office->id];
        while ($next) {
            $next = collect($next)->flatMap(fn ($id) => $offices->get($id, collect())->pluck('id'))->diff($managed)->unique()->all();
            $managed = [...$managed, ...$next];
        }

        $queries = [
            'DPCR' => Dpcr::where('opcr_id', $report->id)->forReportOffices($managed),
            'UPCR' => Upcr::underOpcr(fn ($opcr) => $opcr->whereKey($report->id))->forReportOffices($managed),
            'IPCR' => Ipcr::forReportOffices($managed)->where(fn ($ipcr) => $ipcr
                ->whereHas('upcr', fn ($upcr) => $upcr->underOpcr(fn ($opcr) => $opcr->whereKey($report->id)))
                ->orWhereHas('officeTarget', fn ($target) => $target->where('evaluation_cycle_id', $report->evaluation_cycle_id))),
        ];
        if ($report->commitmentPlan) {
            foreach (array_keys($queries) as $type) {
                $queries[$type] = CommitmentPlan::where('evaluation_cycle_id', $report->evaluation_cycle_id)
                    ->whereIn('office_id', $managed)->where('level', strtolower($type))->selectRaw('state as status, COUNT(*) as total')->groupBy('state');
            }
        }
        $progress = [];
        foreach ($queries as $type => $query) {
            if (! $report->commitmentPlan) {
                $query->selectRaw('status, COUNT(*) as total')->groupBy('status');
            }
            $counts = $query->pluck('total', 'status');
            $progress[$type] = ['draft' => (int) $counts->get('draft', 0), 'submitted' => (int) ($counts->get('submitted', 0) + $counts->get('resubmitted', 0) + $counts->get('endorsed', 0)),
                'returned' => (int) $counts->get('returned', 0), 'approved' => (int) $counts->get('approved', 0)];
        }

        return $progress;
    }

    public function canPrepare(Opcr $report, \App\Models\User $user): bool
    {
        return $report->status !== Opcr::STATUS_FINALIZED && $user->hasRole('Campus Director') && (int) $user->office_id === (int) $report->office_id
            && $report->office?->organization_scope !== 'university'
            && (! $report->office?->head_id || (int) $report->office->head_id === $user->id);
    }

    public function saved(Opcr $report): array
    {
        return (json_decode($report->getRawOriginal('target_context') ?? 'null', true) ?? [])['campus_rollup'] ?? [];
    }

    private function campusOffices(Opcr $report): \Illuminate\Database\Eloquent\Builder
    {
        return Office::where('campus', $report->office?->campus)->where('campus_id', $report->office?->campus_id)
            ->where('organization_scope', $report->office?->organization_scope);
    }
}
