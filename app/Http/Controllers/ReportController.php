<?php

namespace App\Http\Controllers;

use App\Models\Dpcr;
use App\Models\Ipcr;
use App\Models\Opcr;
use App\Models\ReportGeneration;
use App\Models\Upcr;
use App\Services\ApprovedPcrRatings;
use App\Services\PcrCompliance;
use App\Services\PcrForm;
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
        $myReports = collect($myReportTypes)->mapWithKeys(function ($label, $type) use ($user) {
            $query = $this->personalRecords($type);
            if ($user->hasRole('Administrator')) {
                $query->where(fn ($own) => $own->where('prepared_by', $user->id)
                    ->when($type === 'ipcr', fn ($q) => $q->orWhere('employee_id', $user->id)));
            }

            return [$type => $query->latest('updated_at')->paginate(10, ['*'], $type.'_page')->withQueryString()];
        });

        // Access to an existing finished copy is independent of generating a new PCR.
        $reports = $user->usesMyReports() ? ['ipcr' => 'My IPCR Report'] : $this->titles;
        $generationTypes = array_filter($this->titles, $user->canGeneratePcr(...), ARRAY_FILTER_USE_KEY);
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
            'generationTypes' => $generationTypes,
            'officePlans' => $user->canUseOfficePlanForUpcr()
                ? app(PcrCompliance::class)->officePlanForUpcr($user)->with('commitmentPlan.cycle')->get()
                : collect(),
            'myReportTypes' => $myReportTypes,
            'myReports' => $myReports,
            'finishedCounts' => $finishedCounts,
            'finishedReports' => $finishedReports,
            'selectedType' => $selectedType,
            'canExport' => $this->canExport(),
            'periodCopies' => \App\Services\PeriodClose::ready() ? \App\Models\PeriodPcrArchive::listing($user)->limit(4)->get() : collect(),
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
                    'office' => app(PcrForm::class)->officeLabel($type, $record),
                    'period' => app(PcrForm::class)->cycleLabel($type, $record),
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
        if (in_array($type, ['upcr', 'dpcr'], true) || ($type === 'opcr' && $data['mode'])) {
            $data['ipcrEvidenceImages'] = app(\App\Services\IpcrPdfFormat::class)->evidenceImages($data['forms'], request()->user());
            return Pdf::loadView('reports.exports.organizational', $data)->setPaper('legal', 'landscape');
        }
        if ($type !== 'ipcr') {
            if ($data['ratedOnly']) $data['ipcrEvidenceImages'] = app(\App\Services\IpcrPdfFormat::class)->evidenceImages($data['forms'], request()->user());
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
        if ($report['ratedOnly'] || in_array($type, ['ipcr', 'upcr', 'dpcr'], true)) {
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
        $viewer = request()->user();
        if ($finishedId === null) {
            abort_unless($viewer->canGeneratePcr($type), 403);
        } else {
            abort_if($viewer->usesMyReports() && $type !== 'ipcr', 403);
        }

        $query = $finishedId === null ? $this->personalRecords($type) : $this->records($type);
        $selectedPlan = null;
        if ($finishedId === null && request()->filled('plan')) {
            $selectedPlan = request()->query('plan');
            abort_unless(is_scalar($selectedPlan) && ctype_digit((string) $selectedPlan) && (int) $selectedPlan > 0, 404);
            $query->whereHas('commitmentPlan', fn ($q) => $q->whereKey((int) $selectedPlan));
        }
        if ($finishedId !== null) {
            $model = self::MODELS[$type];
            $query->whereKey($finishedId)->whereIn('status', $model::finishedStatuses());
        }
        $records = $query->with('commitmentPlan')->get()->toBase();
        if ($finishedId === null && $type === 'upcr' && $viewer->canUseOfficePlanForUpcr()) {
            // Render the active office commitment with UPCR columns. Keep the original plan and approval history.
            $direct = app(PcrCompliance::class)->officePlanForUpcr($viewer)->with('commitmentPlan')
                ->when($selectedPlan, fn ($q) => $q->whereHas('commitmentPlan', fn ($p) => $p->whereKey($selectedPlan)))
                ->get();
            $records = $records->concat($direct);
        }
        $records = $records->filter(fn ($record) => ! $record->commitmentPlan || app(PlanningOrganization::class)->canView(request()->user(), $record->commitmentPlan));
        abort_if(($finishedId !== null || request()->filled('plan')) && $records->isEmpty(), 404);
        $combineAssignedTargets = $type === 'ipcr' && $finishedId === null;
        // Explicit exports share the same filtered rows; older progress and archive links stay intact.
        $mode = $finishedId === null ? request()->query('mode')
            : ($records->first()->status === Opcr::STATUS_FINALIZED ? 'final' : null);
        abort_unless(in_array($mode, [null, 'draft', 'final'], true), 404);
        $ratedOnly = $mode === 'final';
        $draft = $mode === 'draft';
        $formRecords = $combineAssignedTargets ? $records->unique(function (Ipcr $report) {
            $periodId = app(\App\Services\PcrCompliance::class)->cycle($report)?->id;
            $officeId = $report->responsibleOffice()?->id;

            return $report->office_target_id && ! $report->commitmentPlan && $periodId && $officeId
                ? "assigned:{$report->employee_id}:{$officeId}:{$periodId}" : "report:{$report->id}";
        }) : $records;
        $forms = $formRecords->map(fn ($record): array => app(PcrForm::class)->form($type, $record, $schoolPdf, $combineAssignedTargets, $ratedOnly, draft: $draft));
        if ($ratedOnly) {
            $forms = $forms->filter(fn (array $form) => $form['rows'] !== []);
            $formRecords = $formRecords->filter(fn ($record, $key) => $forms->has($key));
        }
        $headers = $this->headers();
        if ($type === 'opcr') $headers[7] = 'Reviewer';
        if ($mode) {
            // The summary must never read raw totals for targets excluded by this export.
            $headers = ['Form', 'Cycle', 'Office', 'Employee', 'Targets'];
            $rows = $formRecords->map(fn ($record, $key) => [
                strtoupper($type), $forms[$key]['evaluation_period'], app(PcrForm::class)->officeLabel($type, $record),
                app(PcrForm::class)->employeeLabel($type, $record), (string) count($forms[$key]['rows']),
            ])->values()->all();
        } else {
            $rows = $formRecords->map(fn ($record): array => $this->row($type, $record))->values()->all();
        }
        if ($finishedId !== null && !$mode && request()->user()->hasRole('Administrator')) {
            $rating = app(ApprovedPcrRatings::class)->summary($records->first());
            $headers[array_key_last($headers)] = $rating['label'] ?? 'Rating';
            $rows[0][array_key_last($rows[0])] = $rating
                ? $rating['value'].' · '.$rating['description'] : 'Not rated';
        }
        $data = [
            'type' => $type,
            'mode' => $mode,
            'canExport' => $finishedId !== null || ($this->canExport() && (!$mode || $forms->isNotEmpty())),
            'archiveId' => $finishedId,
            'title' => ($mode ? ucfirst($mode).' ' : '').$this->titles[$type],
            'generatedAt' => now(),
            'headers' => $headers,
            'rows' => $rows,
            'forms' => $forms->values()->all(),
            'formHeaders' => app(PcrForm::class)->formHeaders($type),
            'ratedOnly' => $ratedOnly,
        ];

        ReportGeneration::create([
            'generated_by' => request()->user()->id,
            'report_type' => $type,
            'format' => ! $export ? 'preview' : (request()->routeIs('reports.word', 'reports.finished.word') ? 'word' : (request()->routeIs('reports.*.pdf', 'reports.pdf') ? 'pdf' : 'excel')),
            'record_ids' => ($ratedOnly ? $formRecords : $records)
                ->map(fn ($record) => $type === 'upcr' && $record instanceof Dpcr ? 'dpcr:'.$record->id : $record->id)
                ->values()->all(),
            'snapshot' => $data,
            'ip_address' => request()->ip(),
        ]);

        return $data;
    }

    /** Reviewer visibility and personal generation are separate. Always retain the underlying access scopes. */
    private function personalRecords(string $type): Builder
    {
        $viewer = request()->user();
        $query = $this->records($type);
        if ($viewer->hasRole('Administrator')) return $query;
        if ($type === 'ipcr') {
            return $query->where('employee_id', $viewer->id)
                ->when($viewer->secondaryOfficeAppointment, fn ($q) => $q->forReportOffices([$viewer->office_id]));
        }

        $officeId = $viewer->office_id ?? 0;
        return $query->where(function ($reports) use ($officeId, $type) {
            $reports->whereHas('commitmentPlan', fn ($plan) => $plan->where('office_id', $officeId))
                ->orWhere(function ($legacy) use ($officeId, $type) {
                    $legacy->whereDoesntHave('commitmentPlan');
                    if ($type === 'opcr') $legacy->where('office_id', $officeId);
                    else $legacy->forReportOffices([$officeId]);
                });
        });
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
            ->whereIn('status', $model::finishedStatuses())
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
            'approved_by' => $record->approvedBy?->name ?? ($record->status === Opcr::STATUS_FINALIZED ? 'Not required' : 'Not recorded'),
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
            $type === 'upcr' && $record instanceof Dpcr ? 'UPCR · '.$record->commitmentPlan->office->name : (string) $record->title,
            app(PcrForm::class)->cycleLabel($type, $record),
            app(PcrForm::class)->officeLabel($type, $record),
            app(PcrForm::class)->employeeLabel($type, $record),
            (string) ($record->status ?? 'active'),
            (string) ($record->preparedBy?->name ?? 'Not recorded'),
            $type === 'opcr' ? ($record->internalReviewer()?->name ?? '—') : (string) ($record->approvedBy?->name ?? 'Not approved'),
            (string) $targets->count(),
            (string) ($outputCount ?? $accomplishments->count()),
            $record->commitmentPlan ? 'See individual measures' : ($accomplishments->count() > 0 ? number_format((float) $accomplishments->avg('completion_percentage'), 2).'%' : '0.00%'),
            $evaluations->count() > 0 ? number_format((float) $evaluations->avg('computed_rating'), 2) : ($record->commitmentPlan ? 'Not rated' : '0.00'),
        ];
    }

    private function filename(string $type, string $extension, ?int $report = null): string
    {
        $mode = $report === null ? request()->query('mode') : null;
        return $type.($mode ? '-'.$mode : '').'-report'.($report === null ? '' : '-'.$report).'-'.now()->format('Y-m-d').'.'.$extension;
    }

    public function organizationalWorksheet(Upcr|Dpcr $report): array
    {
        $type = $report instanceof Dpcr ? 'dpcr' : 'upcr';
        return ['forms' => [app(PcrForm::class)->form($type, $report, false, false, false)], 'formHeaders' => app(PcrForm::class)->formHeaders($type), 'type' => $type];
    }
}
