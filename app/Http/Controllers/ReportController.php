<?php

namespace App\Http\Controllers;

use App\Models\Dpcr;
use App\Models\Ipcr;
use App\Models\Opcr;
use App\Models\ReportGeneration;
use App\Models\Upcr;
use App\Services\ApprovedPcrRatings;
use App\Services\CommitmentPlanning;
use App\Services\PlanningOrganization;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Response;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ReportController extends Controller
{
    private const MODELS = [
        'opcr' => Opcr::class,
        'dpcr' => Dpcr::class,
        'upcr' => Upcr::class,
        'ipcr' => Ipcr::class,
    ];

    /**
     * @var array<string, string>
     */
    private array $titles = [
        'opcr' => 'OPCR Report',
        'dpcr' => 'DPCR Report',
        'upcr' => 'UPCR Report',
        'ipcr' => 'IPCR Report',
    ];

    public function index(): View
    {
        $user = request()->user();
        $isAdmin = $user->hasRole('Administrator');
        // Keep personal preparation available to administrators who also hold an office or staff role.
        $myReportTypes = $isAdmin && ! $user->office_id && $user->roles->count() === 1 ? [] : $this->myReportTypes();
        $myReports = collect($myReportTypes)->mapWithKeys(function ($label, $type) {
            $model = self::MODELS[$type];
            $query = $model::query()->where('prepared_by', request()->user()->id);
            if ($type === 'ipcr') {
                $query->orWhere('employee_id', request()->user()->id);
            }

            return [$type => $query->latest('updated_at')->paginate(10, ['*'], $type.'_page')->withQueryString()];
        });

        $reports = request()->user()->usesMyReports() ? ['ipcr' => 'My IPCR Report'] : $this->titles;
        $selectedType = request()->query('type');
        abort_if($selectedType !== null && (! is_string($selectedType) || ! array_key_exists($selectedType, $reports)), 404);

        $finishedQueries = collect($reports)->map(fn ($title, $type) => $this->finishedQuery($type));
        $counts = DB::query();
        foreach ($finishedQueries as $type => $query) {
            $counts->selectSub((clone $query)->selectRaw('count(*)')->toBase(), $type);
        }
        $finishedCounts = array_map('intval', (array) $counts->first());
        $recent = collect();
        foreach ($finishedQueries as $type => $query) {
            if ($selectedType === null && $finishedCounts[$type] > 0) {
                $recent = $recent->concat((clone $query)->with(['preparedBy', 'approvedBy'])
                    ->latest('updated_at')->limit(5)->get()->map(fn ($record) => $this->archiveRow($type, $record)));
            }
        }

        $finishedReports = $selectedType === null
            ? $recent->sortByDesc('approved_at')->take(12)->values()
            : $finishedQueries[$selectedType]->with(['preparedBy', 'approvedBy'])
                ->latest('updated_at')->paginate(15)->withQueryString()
                ->through(fn ($record) => $this->archiveRow($selectedType, $record));

        return view('reports.index', [
            'ratedReports' => $isAdmin ? $this->ratedReports($finishedQueries) : null,
            'reviewQueue' => request()->user()->hasRole('Planning Officer') ? collect(['upcr', 'dpcr'])->flatMap(fn ($type) => $this->finishedQuery($type)
                ->whereNotNull('approved_at')
                ->where(function ($reports) {
                    $officeIds = app(PlanningOrganization::class)->accessibleOfficeIds(request()->user());
                    $inScope = fn ($office) => $office->whereIn('offices.id', $officeIds);
                    $reports->whereHas('commitmentPlan.office', $inScope)
                        ->orWhere(fn ($legacy) => $legacy->whereDoesntHave('commitmentPlan')->forReportOffices($officeIds));
                })
                ->latest('approved_at')->limit(10)
                ->with('preparedBy')->get()->map(fn ($report) => ['type' => $type, 'report' => $report]))
                ->sortByDesc('report.approved_at')->values() : collect(),
            'reports' => $reports,
            'myReportTypes' => $myReportTypes,
            'myReports' => $myReports,
            'finishedCounts' => $finishedCounts,
            'finishedReports' => $finishedReports,
            'selectedType' => $selectedType,
            'canExport' => $this->canExport(),
            'historicalPcrs' => \App\Models\HistoricalPcr::visibleTo(request()->user())->with(['cycle', 'revision'])->latest()->get(),
            'generationHistory' => ReportGeneration::where('generated_by', request()->user()->id)->latest('id')->paginate(10, ['*'], 'history_page'),
        ]);
    }

    private function ratedReports(Collection $approved): LengthAwarePaginator
    {
        $ratings = app(ApprovedPcrRatings::class);
        // Paginate across all four types before loading people, periods and rating details.
        $union = null;
        foreach ($approved as $type => $query) {
            $part = $ratings->onlyRated(clone $query, $type)
                ->select('id')->selectRaw('? AS pcr_type, COALESCE(approved_at, updated_at) AS sort_date', [$type])
                ->toBase();
            $union = $union ? $union->unionAll($part) : $part;
        }
        $page = DB::query()->fromSub($union, 'rated')
            ->orderByDesc('sort_date')->orderBy('pcr_type')->orderByDesc('id')
            ->paginate(10, ['*'], 'rated_page')->fragment('current-report-forms');

        $rows = [];
        foreach ($page->getCollection()->groupBy('pcr_type') as $type => $keys) {
            $records = (clone $approved[$type])->whereKey($keys->pluck('id')->all())
                ->with($ratings->relations($type))->get();
            foreach ($records as $record) {
                $rows[$type][$record->id] = [
                    'type' => $type, 'id' => $record->id, 'title' => $record->title,
                    'employee' => $type === 'ipcr' ? $record->employee?->name : null,
                    'office' => $this->officeLabel($type, $record),
                    'period' => $this->cycleLabel($type, $record),
                    'rating' => $ratings->summary($record),
                ];
            }
        }
        $page->setCollection($page->getCollection()
            ->map(fn ($key) => $rows[$key->pcr_type][$key->id] ?? null)
            ->filter(fn ($row) => isset($row['rating']))->values());

        return $page;
    }

    private function myReportTypes(): array
    {
        $user = request()->user();
        $types = [];
        $organizationalType = $user->organizationalReportType();
        if ($organizationalType === 'opcr') {
            $types['opcr'] = 'Office Performance Commitment and Review';
        }
        if ($organizationalType === 'dpcr') {
            $types['dpcr'] = 'Division Performance Commitment and Review';
        }
        if ($organizationalType === 'upcr') {
            $types['upcr'] = 'Unit Performance Commitment and Review';
        }
        $types['ipcr'] = 'Individual Performance Commitment and Review';

        return $types;
    }

    public function finished(string $type, int $report): View
    {
        return view('reports.show', $this->reportData($type, false, $report));
    }

    public function finishedPdf(string $type, int $report): Response
    {
        $data = $this->reportData($type, true, $report, true);

        return $this->pdfDocument($type, $data)
            ->download($this->filename($type, 'pdf', $report));
    }

    public function finishedExcel(string $type, int $report): StreamedResponse
    {
        $data = $this->reportData($type, true, $report);

        return response()->streamDownload(function () use ($data): void {
            echo view('reports.exports.excel', $data)->render();
        }, $this->filename($type, 'xls', $report), [
            'Content-Type' => 'application/vnd.ms-excel; charset=UTF-8',
        ]);
    }

    public function show(string $type): View
    {
        $report = $this->reportData($type);

        return view('reports.show', $report);
    }

    public function pdf(string $type): Response
    {
        $report = $this->reportData($type, true, null, true);
        $pdf = $this->pdfDocument($type, $report);

        return $pdf->download($this->filename($type, 'pdf'));
    }

    private function pdfDocument(string $type, array $data): \Barryvdh\DomPDF\PDF
    {
        if (in_array($type, ['upcr', 'dpcr'], true)) {
            $data['ipcrEvidenceImages'] = app(\App\Services\IpcrPdfFormat::class)->evidenceImages($data['forms'], request()->user());
            return Pdf::loadView('reports.exports.organizational', $data)->setPaper('legal', 'landscape');
        }
        if ($type !== 'ipcr') {
            return Pdf::loadView('reports.exports.pdf', $data)->setPaper('a4', 'landscape');
        }

        $fontDirectory = PHP_OS_FAMILY === 'Windows' ? realpath(getenv('WINDIR').'/Fonts') : false;
        if ($fontDirectory && is_file($fontDirectory.'/arial.ttf')) {
            $data['ipcrArial'] = str_replace('\\', '/', $fontDirectory);
        }
        $data['ipcrEvidenceImages'] = app(\App\Services\IpcrPdfFormat::class)->evidenceImages($data['forms'], request()->user());

        $pdf = Pdf::loadView('reports.exports.ipcr', $data)->setPaper('legal', 'landscape');
        if (isset($data['ipcrArial'])) {
            $fontCache = storage_path('framework/cache/ipcr-fonts');
            \Illuminate\Support\Facades\File::ensureDirectoryExists($fontCache);
            $options = $pdf->getDomPDF()->getOptions();
            $options->setChroot([...$options->getChroot(), $fontDirectory]);
            $options->setFontDir($fontCache);
            $options->setFontCache($fontCache);
            $options->setIsFontSubsettingEnabled(true);
        }

        return $pdf;
    }

    public function excel(string $type): StreamedResponse
    {
        $report = $this->reportData($type, true);

        return response()->streamDownload(function () use ($report): void {
            echo view('reports.exports.excel', $report)->render();
        }, $this->filename($type, 'xls'), [
            'Content-Type' => 'application/vnd.ms-excel; charset=UTF-8',
        ]);
    }

    public function word(string $type): Response
    {
        return $this->wordDownload($type);
    }

    public function finishedWord(string $type, int $report): Response
    {
        return $this->wordDownload($type, $report);
    }

    private function wordDownload(string $type, ?int $finishedId = null): Response
    {
        $report = $this->reportData($type, true, $finishedId, true);
        if (in_array($type, ['ipcr', 'upcr', 'dpcr'], true)) {
            $report['evidence_images'] = app(\App\Services\IpcrPdfFormat::class)->evidenceImages($report['forms'], request()->user());
        }
        return response(app(\App\Services\WordReport::class)->generate($report), 200, [
            'Content-Type' => \App\Services\WordReport::MIME,
            'Content-Disposition' => 'attachment; filename="'.$this->filename($type, 'docx', $finishedId).'"',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    /**
     * @return array{type: string, title: string, generatedAt: Carbon, headers: array<int, string>, rows: array<int, array<int, string>>, forms: array<int, array<string, mixed>>, formHeaders: array<int, string>}
     */
    private function reportData(string $type, bool $export = false, ?int $finishedId = null, bool $schoolPdf = false): array
    {
        abort_unless(array_key_exists($type, $this->titles), 404);
        abort_if(request()->user()->usesMyReports() && $type !== 'ipcr', 403);

        $query = $this->records($type);
        if ($finishedId === null && request()->filled('plan')) {
            $selectedPlan = request()->query('plan');
            abort_unless(is_scalar($selectedPlan) && ctype_digit((string) $selectedPlan) && (int) $selectedPlan > 0, 404);
            $query->whereHas('commitmentPlan', fn ($q) => $q->whereKey((int) $selectedPlan));
        }
        if ($finishedId !== null) {
            $model = self::MODELS[$type];
            $query->whereKey($finishedId)->where('status', $model::STATUS_APPROVED);
        }
        $records = $query->get();
        $records = $records->filter(fn ($record) => ! $record->commitmentPlan || app(PlanningOrganization::class)->canView(request()->user(), $record->commitmentPlan));
        abort_if(($finishedId !== null || request()->filled('plan')) && $records->isEmpty(), 404);
        $combineAssignedTargets = $type === 'ipcr' && $finishedId === null;
        $ratedOnly = $combineAssignedTargets && request()->query('mode') === 'final';
        $formRecords = $combineAssignedTargets ? $records->unique(function (Ipcr $report) {
            $periodId = app(\App\Services\PcrCompliance::class)->cycle($report)?->id;
            $officeId = $report->responsibleOffice()?->id;

            return $report->office_target_id && ! $report->commitmentPlan && $periodId && $officeId
                ? "assigned:{$report->employee_id}:{$officeId}:{$periodId}" : "report:{$report->id}";
        }) : $records;
        $forms = $formRecords->map(fn ($record): array => $this->form($type, $record, $schoolPdf, $combineAssignedTargets, $ratedOnly));
        if ($ratedOnly) {
            $forms = $forms->filter(fn (array $form) => $form['rows'] !== []);
            $formRecords = $formRecords->filter(fn ($record, $key) => $forms->has($key));
        }
        $headers = $this->headers();
        $rows = $formRecords->map(fn ($record): array => $this->row($type, $record))->values()->all();
        if ($finishedId !== null && request()->user()->hasRole('Administrator')) {
            $rating = app(ApprovedPcrRatings::class)->summary($records->first());
            $headers[array_key_last($headers)] = $rating['label'] ?? 'Rating';
            $rows[0][array_key_last($rows[0])] = $rating
                ? $rating['value'].' · '.$rating['description'] : 'Not rated';
        }
        $data = [
            'type' => $type,
            'canExport' => $finishedId !== null || $this->canExport(),
            'archiveId' => $finishedId,
            'title' => $this->titles[$type],
            'generatedAt' => now(),
            'headers' => $headers,
            'rows' => $rows,
            'forms' => $forms->values()->all(),
            'formHeaders' => $this->formHeaders($type),
            'ratedOnly' => $ratedOnly,
        ];

        ReportGeneration::create([
            'generated_by' => request()->user()->id,
            'report_type' => $type,
            'format' => ! $export ? 'preview' : (request()->routeIs('reports.word', 'reports.finished.word') ? 'word' : (request()->routeIs('reports.*.pdf', 'reports.pdf') ? 'pdf' : 'excel')),
            'record_ids' => ($ratedOnly ? $formRecords : $records)->pluck('id')->values()->all(),
            'snapshot' => $data,
            'ip_address' => request()->ip(),
        ]);

        return $data;
    }

    private function records(string $type): Builder
    {
        return match ($type) {
            'opcr' => Opcr::with(['evaluationCycle', 'office', 'preparedBy', 'approvedBy', 'performanceTargets.accomplishments', 'performanceTargets.evaluations'])
                ->where(fn ($reports) => $this->scopeUpperLevelRecords($reports, 'opcr'))
                ->latest(),
            'dpcr' => Dpcr::with(['opcr.evaluationCycle', 'opcr.office', 'employee.office', 'preparedBy', 'approvedBy', 'performanceTargets.accomplishments', 'performanceTargets.evaluations'])
                ->where(fn ($reports) => $this->scopeUpperLevelRecords($reports, 'dpcr'))
                ->latest(),
            'upcr' => Upcr::with(['dpcr.opcr.evaluationCycle', 'dpcr.opcr.office', 'opcr.evaluationCycle', 'opcr.office', 'employee.office', 'preparedBy', 'performanceTargets.accomplishments', 'performanceTargets.evaluations'])
                ->where(fn ($upcrs) => $this->scopeUpcrRecords($upcrs))
                ->latest(),
            'ipcr' => Ipcr::with(['upcr.dpcr.opcr.evaluationCycle', 'upcr.opcr.evaluationCycle', 'upcr.dpcr.opcr.office', 'upcr.opcr.office', 'employee.office', 'preparedBy', 'approvedBy', 'performanceTargets.accomplishments', 'performanceTargets.evaluations'])
                ->where(fn ($query) => $this->scopeIpcrRecords($query))
                ->latest(),
        };
    }

    private function finishedQuery(string $type): Builder
    {
        $model = self::MODELS[$type];

        return $model::query()
            ->where(fn ($q) => $q->whereDoesntHave('commitmentPlan')->orWhereHas('commitmentPlan', fn ($p) => $p->whereIn('id', app(PlanningOrganization::class)->visiblePlanIds(request()->user()))))
            ->where('status', $model::STATUS_APPROVED)
            ->when(in_array($type, ['opcr', 'dpcr'], true), fn ($query) => $query->where(fn ($reports) => $this->scopeUpperLevelRecords($reports, $type)))
            ->when($type === 'ipcr', fn ($query) => $query->where(fn ($ipcrs) => $this->scopeIpcrRecords($ipcrs)))
            ->when($type === 'upcr', fn ($query) => $query->where(fn ($upcrs) => $this->scopeUpcrRecords($upcrs)));
    }

    private function scopeUpperLevelRecords(Builder $query, string $type): void
    {
        $viewer = request()->user();
        if ($viewer->hasAnyRole(['Administrator', 'HR', 'HR Head', 'HRM Office II'])) {
            return;
        }
        $officeIds = $viewer->hasRole('Planning Officer')
            ? app(PlanningOrganization::class)->accessibleOfficeIds($viewer)
            : app(\App\Services\TargetHierarchy::class)->managedOfficeIds($viewer);

        $query->whereHas('commitmentPlan', fn ($plans) => $plans->whereIn('id', app(PlanningOrganization::class)->visiblePlanIds($viewer)))
            ->orWhere(function ($legacy) use ($type, $officeIds) {
                $legacy->whereDoesntHave('commitmentPlan');
                if ($type === 'opcr') {
                    $legacy->whereIn('office_id', $officeIds);
                } else {
                    $legacy->forReportOffices($officeIds);
                }
            });
    }

    private function scopeIpcrRecords(Builder $query): void
    {
        $viewer = request()->user();
        $query->where(fn ($legacy) => $legacy->whereDoesntHave('commitmentPlan')->legacyVisibleTo($viewer))
            ->orWhere(fn ($planned) => $planned->whereHas('commitmentPlan')
                ->when($viewer->usesMyReports(), fn ($own) => $own->where('employee_id', $viewer->id)));
    }

    private function scopeUpcrRecords(Builder $query): void
    {
        $query->whereHas('commitmentPlan')
            ->orWhere(fn ($legacy) => $legacy->whereDoesntHave('commitmentPlan')->legacyVisibleTo(request()->user()));
    }

    private function archiveRow(string $type, object $record): array
    {
        return [
            'type' => $type,
            'id' => $record->id,
            'title' => $record->title,
            'prepared_by' => $record->preparedBy?->name ?? 'Not recorded',
            'approved_by' => $record->approvedBy?->name ?? 'Not recorded',
            'approved_at' => $record->approved_at ?? $record->updated_at,
        ];
    }

    private function canExport(): bool
    {
        return true;
    }

    /**
     * @return array<int, string>
     */
    private function headers(): array
    {
        return [
            'Form',
            'Title',
            'Cycle',
            'Office',
            'Employee',
            'Status',
            'Prepared By',
            'Approved By',
            'Targets',
            'Accomplishments',
            'Average Completion',
            'Average Evaluation',
        ];
    }

    /**
     * @return array<int, string>
     */
    private function row(string $type, object $record): array
    {
        $targets = $record->commitmentPlan ? $record->commitmentPlan->targets()->with(['accomplishments', 'evaluations'])->get() : $record->performanceTargets;
        $accomplishments = $targets->flatMap->accomplishments;
        $evaluations = $targets->flatMap->evaluations;
        $outputCount = null;
        if ($record->commitmentPlan) {
            $outputCount = app(CommitmentPlanning::class)->summaries($targets)->flatMap(fn ($s) => $s['outputs'])->unique('id')->count();
        }

        return [
            strtoupper($type),
            (string) $record->title,
            $this->cycleLabel($type, $record),
            $this->officeLabel($type, $record),
            $this->employeeLabel($type, $record),
            (string) ($record->status ?? 'active'),
            (string) ($record->preparedBy?->name ?? 'Not recorded'),
            (string) ($record->approvedBy?->name ?? 'Not approved'),
            (string) $targets->count(),
            (string) ($outputCount ?? $accomplishments->count()),
            $record->commitmentPlan ? 'See individual measures' : ($accomplishments->count() > 0 ? number_format((float) $accomplishments->avg('completion_percentage'), 2).'%' : '0.00%'),
            $evaluations->count() > 0 ? number_format((float) $evaluations->avg('computed_rating'), 2) : ($record->commitmentPlan ? 'Not rated' : '0.00'),
        ];
    }

    private function cycleLabel(string $type, object $record): string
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

    private function officeLabel(string $type, object $record): string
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

    private function employeeLabel(string $type, object $record): string
    {
        return match ($type) {
            'opcr' => 'Office level',
            'dpcr', 'upcr', 'ipcr' => $record->employee?->name ?? 'No employee',
        };
    }

    private function filename(string $type, string $extension, ?int $report = null): string
    {
        return $type.'-report'.($report === null ? '' : '-'.$report).'-'.now()->format('Y-m-d').'.'.$extension;
    }

    /**
     * @return array<string, mixed>
     */
    private function form(string $type, object $record, bool $schoolPdf, bool $combineAssignedTargets, bool $ratedOnly): array
    {
        $targetLines = ($record->commitmentPlan ? $record->commitmentPlan->targets()->get() : $record->performanceTargets)
            ->loadMissing(['movs.analysis', 'accomplishments', 'evaluations']);
        if ($ratedOnly) $targetLines = $targetLines->filter(fn ($target) => $record->isApproved() && $target->evaluations->isNotEmpty())->values();
        $summaries = app(CommitmentPlanning::class)->summaries($targetLines->whereNotNull('commitment_plan_id'));
        $files = new \Illuminate\Database\Eloquent\Collection($summaries->flatMap(fn ($s) => $s['outputs'])->unique('id')->all());
        $files->loadMissing('analysis');
        $rows = $targetLines->map(fn ($target): array => $this->formRow($type, $record, $target, $summaries->get($target->id)))->values()->all();
        $matrix = app(\App\Services\PcrTargetMatrix::class)->data($type, $record, $targetLines, $rows, $summaries, $combineAssignedTargets, $ratedOnly);
        $combined = $combineAssignedTargets && $record instanceof Ipcr && $record->office_target_id && $matrix['lines']->count() > 1;
        $rows = $matrix['lines']->map(function ($line) use ($type) {
            $row = $line['row'];
            $row[0] = implode("\n", array_filter([$line['category'], $type === 'ipcr' ? '' : $line['goal'], $row[0]]));

            return $row;
        })->all();
        if ($record instanceof Opcr) {
            foreach (app(\App\Services\CampusPcrOverview::class)->saved($record)['rows'] ?? [] as $campusRow) {
                if (str_starts_with($campusRow['id'], 'office-') || str_starts_with($campusRow['id'], 'performance-')) continue;
                $rows[] = [$campusRow['title'], '', $campusRow['indicator'], ...array_fill(0, 8, '')];
            }
        }

        $schoolFormat = $schoolPdf && $type === 'ipcr' ? app(\App\Services\IpcrPdfFormat::class)->data($record, $matrix, $ratedOnly) : [];
        if ($combined && $schoolFormat) {
            $schoolFormat = array_replace($schoolFormat, ['approval_date' => '', 'average' => '', 'adjectival' => '', 'comments' => '']);
        }
        if ($schoolPdf && in_array($type, ['upcr', 'dpcr'], true)) {
            $schoolFormat = app(\App\Services\OrganizationalSchoolFormat::class)->data($record, $targetLines, $matrix);
        }

        return [
            'heading' => $schoolPdf && $type === 'dpcr'
                ? 'DEVELOPMENT PERFORMANCE COMMITMENT AND REVIEW (DPCR)' : $this->formHeading($type),
            'school_format' => $schoolFormat,
            'approved' => ! $combined && $record->isApproved(),
            'linked_pcrs' => $record instanceof Ipcr ? app(\App\Services\ReportTargetContext::class)->linkedPcrs($record->upcr) : [],
            'strategic_program' => app(\App\Services\ReportTargetContext::class)->display($record)['strategic_program'] ?? null,
            'program_outcome' => app(\App\Services\ReportTargetContext::class)->display($record)['program_outcome'] ?? null,
            'success_indicators' => $ratedOnly ? null : $record->success_indicators,
            'commitment' => $this->commitmentStatement($type, $record),
            'evaluation_period' => $this->periodLabel($type, $record),
            'prepared_name' => (string) ($record->preparedBy?->name ?? $this->employeeLabel($type, $record)),
            'prepared_position' => $this->preparedPosition($type, $record),
            'reviewed_by' => $type === 'ipcr' ? ($record->commitmentPlan?->reviewer?->name ?? ($record->office_target_id ? $record->approvedBy?->name ?? 'Reviewer' : $record->upcr?->employee?->name ?? 'Reviewer')) : null,
            'approved_by' => (string) ($record->approvedBy?->name ?? $record->commitmentPlan?->reviewer?->name ?? $this->defaultApprover($type)),
            'approved_position' => $record->commitmentPlan
                ? (($record->approvedBy ?? $record->commitmentPlan->reviewer)?->positionTitle?->title ?? 'Designated reviewer')
                : $this->approvedPosition($type),
            'approval_date' => $record->isApproved() ? $record->approved_at?->format('F j, Y') : null,
            'rating_scale' => ['5 - Outstanding', '4 - Very Satisfactory', '3 - Satisfactory', '2 - Unsatisfactory', '1 - Poor'],
            'rows' => $rows,
            'mov_appendix' => $matrix['appendix'],
        ];
    }

    public function organizationalWorksheet(Upcr|Dpcr $report): array
    {
        $type = $report instanceof Dpcr ? 'dpcr' : 'upcr';
        return ['forms' => [$this->form($type, $report, false, false, false)], 'formHeaders' => $this->formHeaders($type), 'type' => $type];
    }

    /**
     * @return array<int, string>
     */
    private function formHeaders(string $type): array
    {
        return match ($type) {
            'dpcr' => ['Objectives', 'Program/Project/Activity (PPA)', 'Success Indicators (Targets + Measures)', 'Allotted Budget', 'Division/Individuals Accountable', 'Accomplishments', 'Q', 'E', 'T', 'A', 'Remarks'],
            'upcr' => ['MFO/PAP', 'Success Indicators (Targets + Measures)', 'Allotted Budget', 'Division/Individuals Accountable', 'Actual Accomplishment', 'Q', 'E', 'T', 'A', 'Remarks'],
            'ipcr' => ['Success Indicator (Target + Measure)', 'Allotted Budget', 'Actual Accomplishments', 'Q', 'E', 'T', 'A', 'Remarks'],
            default => ['Objectives', 'Program/Project/Activity (PPA)', 'Success Indicators (Targets + Measures)', 'Allotted Budget', 'Office/Individuals Accountable', 'Accomplishments', 'Q', 'E', 'T', 'A', 'Remarks'],
        };
    }

    /**
     * @return array<int, string>
     */
    private function formRow(string $type, object $record, object $target, ?array $summary): array
    {
        $latestAccomplishment = $target->accomplishments->sortByDesc('created_at')->first();
        $latestEvaluation = $target->evaluations->sortByDesc('created_at')->first();
        $quality = $latestEvaluation ? number_format((float) ($latestEvaluation->quality_rating ?? $latestEvaluation->rating), 2) : '';
        $efficiency = $latestEvaluation ? number_format((float) ($latestEvaluation->efficiency_rating ?? $latestEvaluation->rating), 2) : '';
        $timeliness = $latestEvaluation ? number_format((float) ($latestEvaluation->timeliness_rating ?? $latestEvaluation->rating), 2) : '';
        $average = $latestEvaluation ? number_format((float) $latestEvaluation->rating, 2) : '';
        $computed = $latestEvaluation ? number_format((float) $latestEvaluation->computed_rating, 2) : '';
        $remarks = trim(($latestEvaluation?->remarks ?? '').' '.($latestEvaluation?->adjectival_rating ? '['.$latestEvaluation->adjectival_rating.']' : ''));
        $evidenceStatements = $target->movs
            ->when($type === 'ipcr', fn ($files) => $files->where('uploaded_by', $record->employee_id))
            ->map(fn ($mov) => $mov->analysis?->isReady() ? $mov->analysis->statement : null)->filter()->unique()->implode("\n\n");
        $accomplishment = $latestAccomplishment ? 'Reported completion: '.$latestAccomplishment->completion_percentage.'%' : '';
        $details = $evidenceStatements ?: ($latestAccomplishment?->details ?? '');
        if (filled($details)) {
            $accomplishment = trim($accomplishment."\n".$details);
        }
        if ($summary !== null) {
            $outputs = $target->contributes_only ? $summary['outputs']->where('performance_target_id', $target->id) : $summary['outputs'];
            $planningStatements = $outputs->each(fn ($output) => $output->loadMissing('analysis'))->map(fn ($output) => $output->analysis?->isReady() ? $output->analysis->statement : null)->filter()->unique()->implode("\n\n");
            $accomplishment = 'Committed: '.$target->quantity.' '.$target->unit.'; Reported: '.($summary['reported'] ?? 'Unavailable').'; Validated: '.($summary['validated'] ?? 'Unavailable').'; Unallocated: '.($summary['unallocated'] ?? 'Not applicable');
            if ($type === 'ipcr' && $record->commitmentPlan?->isPlannerAssigned() && $target->measurement === 'count') {
                $latest = $outputs->sortByDesc('id')->first();
                $verified = $latest?->analysis?->isReady() ? ($latest->analysis->findings['verified_completed_value'] ?? null) : null;
                $accomplishment .= '; AI-supported: '.($verified ?? 'Not established');
            }
            if ($planningStatements !== '') $accomplishment .= "\n\n".$planningStatements;
            if ($outputs->isEmpty() && ! $latestAccomplishment && ! $latestEvaluation) $accomplishment = '';
            $source = $target->parent_target_id ? '; source #'.$target->parent_target_id : '';
            $remarks = trim($remarks.' Root OPCR target #'.$target->root_target_id.$source.'; revision '.$target->plan_revision.($target->needs_reconciliation ? '; reconciliation required' : ''));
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

    private function commitmentStatement(string $type, object $record): string
    {
        $name = $type === 'opcr' ? $record->preparedBy?->name : $this->employeeLabel($type, $record);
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
            'opcr' => 'Office Head of '.$this->officeLabel($type, $record),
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
