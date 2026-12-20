<?php

namespace App\Services;

use App\Models\{Dpcr, Ipcr, Office, Upcr};
use Illuminate\Support\Collection;

class OrganizationalPcrReview
{
    public function context(Dpcr|Upcr $report): array
    {
        return json_decode($report->getRawOriginal('target_context') ?? 'null', true) ?? [];
    }

    public function childIpcrs(Dpcr|Upcr $report, bool $useSnapshot = true): Collection
    {
        $office = $report->responsibleOffice();
        $period = app(PcrCompliance::class)->cycle($report);
        if (! $office || ! $period) return collect();

        $query = Ipcr::with(['officeTarget', 'employee'])->where('status', Ipcr::STATUS_APPROVED)
            ->whereNotNull('average_rating')->whereHas('officeTarget', fn ($target) => $target->where('evaluation_cycle_id', $period->id));
        $snapshot = $this->context($report)['organizational_review']['source_ipcr_ids'] ?? null;
        if ($useSnapshot && $snapshot !== null) {
            return $query->whereKey($snapshot)->orderBy('id')->get();
        }
        if ($report instanceof Upcr) {
            return $query->forReportOffices([$office->id])->where(fn ($ipcr) => $ipcr->whereNull('upcr_id')->orWhere('upcr_id', $report->id))->orderBy('id')->get();
        }

        $childOffices = Office::where('parent_office_id', $office->id)->pluck('id')->all();
        $ids = Upcr::where('dpcr_id', $report->id)->where('status', Upcr::STATUS_APPROVED)->forReportOffices($childOffices)
            ->get()->flatMap(fn (Upcr $child) => $this->context($child)['organizational_review']['source_ipcr_ids'] ?? [])->unique()->all();

        return $query->whereKey($ids)->orderBy('id')->get();
    }

    public function canReview(Dpcr|Upcr $report, \App\Models\User $user): bool
    {
        return $user->id !== (int) $report->prepared_by && $user->id !== (int) $report->employee_id
            && ! $user->hasRole('Planning Officer') && app(TargetHierarchy::class)->isParentOfficeHead($user, $report->responsibleOffice());
    }

    public function sources(Dpcr|Upcr $report, bool $useSnapshot = true): Collection
    {
        $ids = app(PcrTargetMatrix::class)->legacyTargets($report)->modelKeys();

        return $this->childIpcrs($report, $useSnapshot)->whereIn('office_target_id', $ids)->values();
    }

    public function reopenMov(Dpcr|Upcr $report, int $ipcrId, int $actor, string $remarks): void
    {
        abort_unless(app(PcrCompliance::class)->cycle($report)?->isOpen(), 422, 'Open the evaluation period before requesting revised MOV.');
        $source = $this->sources($report)->firstWhere('id', $ipcrId);
        abort_unless($source, 422, 'Choose an IPCR included in this report.');

        if ($report instanceof Dpcr) {
            $offices = Office::where('parent_office_id', $report->responsibleOffice()?->id)->pluck('id')->all();
            $childReport = Upcr::where('dpcr_id', $report->id)->where('status', Upcr::STATUS_APPROVED)->forReportOffices($offices)
                ->lockForUpdate()->get()->first(fn ($child) => in_array($source->id, $this->context($child)['organizational_review']['source_ipcr_ids'] ?? [], true));
            abort_unless($childReport, 422, 'The linked unit report is no longer available for revision.');
            $context = $this->context($childReport);
            $context['organizational_review']['revision_ipcr_id'] = $source->id;
            $childReport->forceFill(['target_context' => json_encode($context, JSON_THROW_ON_ERROR)])->save();
            $this->returnChild($childReport, $actor, $remarks, 'UPCR');
        }

        \App\Models\OfficeTarget::whereKey($source->office_target_id)->lockForUpdate()->firstOrFail();
        $source = Ipcr::whereKey($source->id)->lockForUpdate()->firstOrFail();
        abort_unless($source->isApproved(), 422, 'The selected IPCR is already being revised.');
        \Illuminate\Support\Facades\DB::table('office_target_employee')->where('office_target_id', $source->office_target_id)
            ->where('user_id', $source->employee_id)->update(['completed_at' => null, 'updated_at' => now()]);
        $this->returnChild($source, $actor, $remarks, 'IPCR');
    }

    private function returnChild(Upcr|Ipcr $child, int $actor, string $remarks, string $type): void
    {
        $before = $child->getAttributes();
        $context = ReportCorrection::context($child);
        // A later evidence return supersedes any earlier wording-only restriction.
        $context['correction'] = ['type' => 'mov', 'remarks' => $remarks];
        $child->forceFill(['target_context' => json_encode($context, JSON_THROW_ON_ERROR)]);
        if ($child instanceof Ipcr) {
            $context['submitted_mov_id'] ??= app(TargetMovReview::class)->submittedFile($child)?->id;
            $child->forceFill(['target_context' => json_encode($context, JSON_THROW_ON_ERROR)]);
            $child->fill(['quality_rating' => null, 'efficiency_rating' => null, 'timeliness_rating' => null, 'average_rating' => null, 'rating_remarks' => null]);
        }
        $child->update(['status' => $child::STATUS_RETURNED, 'returned_at' => now(), 'approved_at' => null, 'approved_by' => null]);
        \App\Models\WorkflowAudit::record($child, 'Supporting MOV returned for revision', $before, $child->getAttributes());
        $child->statusHistories()->create(['from_status' => $child::STATUS_APPROVED, 'to_status' => $child::STATUS_RETURNED, 'remarks' => $remarks, 'acted_by' => $actor]);
        $child->preparedBy?->notify(new \App\Notifications\ReportWorkflowNotification($type, $child, 'returned for correction', $remarks));
    }

    public function draftSource(Dpcr|Upcr $report, Collection $targets): array
    {
        return [
            'office' => $report->responsibleOffice()?->name,
            'report_level' => $report instanceof Dpcr ? 'division' : 'unit',
            'success_indicators' => \Illuminate\Support\Str::limit($targets->pluck('success_indicator')->implode("\n"), 5000, ''),
            'target_rows' => $targets->map(fn ($target) => ['id' => $target->id, 'indicator' => $target->success_indicator])->values()->all(),
        ];
    }
}
