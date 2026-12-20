<?php

namespace App\Http\Controllers;

use App\Models\Dpcr;
use App\Models\Office;
use App\Models\OfficeTarget;
use App\Models\Opcr;
use App\Models\Upcr;
use App\Models\User;
use App\Services\CommitmentPlanning;
use App\Services\PlanningOrganization;
use App\Services\TargetDocumentAi;
use App\Services\TargetHierarchy;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class UpcrController extends Controller
{
    public function index(): View
    {
        $query = Upcr::with(['dpcr.opcr.evaluationCycle', 'opcr.evaluationCycle', 'dpcr.opcr.office', 'opcr.office', 'dpcr.employee', 'employee', 'preparedBy'])->where(fn ($q) => $q->whereDoesntHave('commitmentPlan')->orWhereHas('commitmentPlan', fn ($p) => $p->whereIn('id', app(PlanningOrganization::class)->visiblePlanIds(request()->user()))));
        $user = request()->user();
        if ($user->hasAnyRole(['Supervisor', 'Division Head', 'Unit Head'])) {
            $query->forReportOffices(app(\App\Services\TargetHierarchy::class)->managedOfficeIds($user));
        }
        if ($user->hasRole('Campus Director') && $user->office?->campus) {
            $query->whereHas('employee.office', fn ($q) => $q->where('campus', $user->office->campus));
        }
        if ($user->hasRole('Employee')) {
            $query->where('employee_id', $user->id);
        }
        $upcrs = $query
            ->latest()
            ->paginate(10);

        return view('upcrs.index', compact('upcrs'));
    }

    public function create(): View
    {
        $user = request()->user();
        abort_unless($user->canPrepareOrganizationalReport('upcr'), 403);
        $office = $user->office;
        $useOpcr = $this->linksDirectlyToOpcr($office);

        return view('upcrs.create', [
            'parentField' => $useOpcr ? 'opcr_id' : 'dpcr_id',
            'parentLabel' => $useOpcr ? 'OPCR' : 'DPCR',
            'parentReports' => $this->parentReports($office, $useOpcr)->latest()->get(),
            'officeHead' => $this->officeHead($office),
            'office' => $office,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        abort_unless($request->user()->canPrepareOrganizationalReport('upcr'), 403);
        $office = $request->user()->office;
        $useOpcr = $this->linksDirectlyToOpcr($office);
        $parentField = $useOpcr ? 'opcr_id' : 'dpcr_id';
        $data = $request->validate([
            $parentField => ['required', 'integer', Rule::exists($useOpcr ? 'opcrs' : 'dpcrs', 'id')],
            ($useOpcr ? 'dpcr_id' : 'opcr_id') => ['prohibited'],
            'success_indicators' => ['nullable', 'string', 'max:5000'],
            'targets' => ['nullable', 'string', 'max:5000'],
        ]);

        $parent = $this->parentReports($office, $useOpcr)->find($data[$parentField]);
        abort_unless($parent, 403);
        $opcr = $useOpcr ? $parent : $parent->opcr;
        CommitmentPlanning::legacyOnly($opcr->evaluationCycle);
        $officeHead = $this->officeHead($office);
        if (! $officeHead) {
            throw ValidationException::withMessages(['office_head' => 'Configure your unit’s office head before creating a UPCR.']);
        }

        if (Upcr::where($parentField, $parent->id)->where('employee_id', $officeHead->id)->forReportOffices([$office->id])->exists()) {
            throw ValidationException::withMessages([$parentField => 'A UPCR already exists for this office head under the selected report.']);
        }

        $opcr->evaluationCycle->ensurePcrCreationOpen();
        $assigned = OfficeTarget::where('evaluation_cycle_id', $opcr->evaluation_cycle_id)
            ->whereNull('performance_target_id')
            ->whereHas('offices', fn ($offices) => $offices->whereKey($office->id))
            ->with(['offices' => fn ($offices) => $offices->whereKey($office->id)])
            ->orderBy('id')->get();
        $sourceLines = $assigned->map(function (OfficeTarget $target) {
            $quantity = $target->offices->first()->pivot->allocated_target_value;

            return $target->title.' — '.$target->success_indicator
                .($quantity === null ? '' : ' · Unit allocation '.$quantity.' '.$target->unit_of_measure);
        })->implode("\n");
        $sourceLines = \Illuminate\Support\Str::limit($sourceLines, 5000, '');
        $status = 'UPCR created successfully.';
        $wordingContext = [];
        if ($sourceLines !== '') {
            $data['targets'] = $data['targets'] ?? $sourceLines;
            if (! filled($data['success_indicators'] ?? null)) {
                $data['success_indicators'] = $sourceLines;
                if (config('spms.ai.enabled') && config('spms.ai.api_key')) {
                    try {
                        $source = [
                            'office' => $office->name,
                            'report_level' => 'unit',
                            'success_indicators' => $sourceLines,
                            'target_rows' => $assigned->map(fn ($target) => ['id' => $target->id, 'indicator' => $target->success_indicator])->all(),
                        ];
                        $summary = app(TargetDocumentAi::class)->reportWording($source, officeSummary: true);
                        $wordingContext = [...$summary, 'source' => $source, 'paraphrased_at' => now()->toIso8601String()];
                        $data['success_indicators'] = $summary['success_indicators'];
                        $status = 'UPCR draft created with an AI summary of your unit’s targets.';
                    } catch (\RuntimeException) {
                        $status = 'UPCR draft created with the assigned target wording. AI could not prepare the summary.';
                    }
                }
            }
        }
        $upcr = Upcr::create([
            ...$data,
            'office_id' => $office->id,
            'title' => Upcr::FORM_TITLE,
            'employee_id' => $officeHead->id,
            'prepared_by' => $request->user()->id,
        ]);
        if ($wordingContext) $upcr->forceFill(['target_context' => json_encode($wordingContext, JSON_THROW_ON_ERROR)])->save();

        $assigned->each(fn ($target) => app(TargetHierarchy::class)->linkAvailableUpcrs($target));

        return redirect()
            ->route('upcrs.show', $upcr)
            ->with('status', $status);
    }

    private function officeHead(Office $office): ?User
    {
        $head = $office->head;

        return $head?->belongsToOffice($office->id) ? $head : null;
    }

    private function linksDirectlyToOpcr(Office $office): bool
    {
        $parent = $office->parentOffice;
        if (! $parent || in_array($parent->planning_level, ['division', 'unit'], true)) {
            return false;
        }

        return $parent->head_id ? (bool) $parent->head?->hasRole('Campus Director')
            : $parent->employees()->role('Campus Director')->exists();
    }

    private function parentReports(Office $office, bool $useOpcr): \Illuminate\Database\Eloquent\Builder
    {
        if ($useOpcr) {
            return Opcr::with(['evaluationCycle', 'office'])->where('office_id', $office->parent_office_id)
                ->whereIn('status', Opcr::finishedStatuses());
        }

        $path = app(PlanningOrganization::class)->ancestors($office);

        return Dpcr::with(['opcr.evaluationCycle', 'opcr.office', 'employee'])
            ->whereHas('opcr', fn ($query) => $query->whereIn('office_id', $path))
            ->forReportOffices($office->parent_office_id ? [$office->parent_office_id] : $path);
    }

    public function show(Upcr $upcr): View|RedirectResponse
    {
        if ($upcr->commitmentPlan) {
            abort_unless(app(PlanningOrganization::class)->canView(request()->user(), $upcr->commitmentPlan), 403);

            return redirect()->route('planning.show', $upcr->commitmentPlan);
        }

        $viewer = request()->user();
        if ($viewer->hasAnyRole(['Supervisor', 'Division Head', 'Unit Head', 'HR', 'HR Head', 'Planning Officer']) && ! $viewer->hasAnyRole(['Administrator', 'Planning Officer', 'Campus Director'])) {
            abort_unless(in_array((int) $upcr->responsibleOffice()?->id, app(\App\Services\TargetHierarchy::class)->managedOfficeIds($viewer)), 403);
        }
        return view('upcrs.show', [
            'upcr' => $upcr->load(['dpcr.opcr.evaluationCycle', 'opcr.evaluationCycle', 'dpcr.opcr.office', 'opcr.office', 'dpcr.employee', 'employee.office', 'preparedBy', 'approvedBy', 'statusHistories.actor']),
        ]);
    }
}
