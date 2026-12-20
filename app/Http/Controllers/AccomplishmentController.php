<?php

namespace App\Http\Controllers;

use App\Models\{Accomplishment, PerformanceTarget, ReportGeneration};
use App\Services\{AccomplishmentTracking, PcrCompliance};
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\{RedirectResponse, Request};
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class AccomplishmentController extends Controller
{
    public function __construct(private AccomplishmentTracking $tracking) {}

    private function data(Request $request, bool $personal = false): array
    {
        $filters = $request->validate([
            'period' => ['nullable', 'string', 'regex:/^(all|[1-9][0-9]{0,17})$/D'],
            'status' => ['nullable', Rule::in(['all', 'overdue', 'rated', ...array_keys(AccomplishmentTracking::STATES)])],
            'q' => ['nullable', 'string', 'max:120'],
            'page' => ['nullable', 'integer', 'min:1', 'max:1000000'],
        ]);

        return $this->tracking->dashboard($request->user(), $filters, $personal);
    }

    public function mine(Request $request): View
    {
        return $this->listing($request, true);
    }

    public function index(Request $request): View
    {
        return $this->listing($request, false);
    }

    private function listing(Request $request, bool $personal): View
    {
        $data = $this->data($request, $personal);
        $rows = $data['rows'];
        $page = min(max(1, (int) ceil($rows->count() / 10)), max(1, $request->integer('page')));
        $data['rows'] = new LengthAwarePaginator($rows->forPage($page, 10)->values(), $rows->count(), 10, $page, [
            'path' => route($personal ? 'my-targets.index' : 'accomplishments.index'), 'query' => $data['params'], 'fragment' => 'assignments',
        ]);

        return view($personal ? 'accomplishments.mine' : 'accomplishments.index', $data);
    }

    public function pdf(Request $request)
    {
        $data = $this->data($request);
        $pdf = Pdf::loadView('accomplishments.pdf', $data)->setPaper('a4', 'landscape')
            ->download('accomplishments-'.now('Asia/Manila')->toDateString().'.pdf');
        ReportGeneration::create(['generated_by' => $request->user()->id, 'report_type' => 'progress',
            'format' => 'pdf', 'record_ids' => $data['rows']->pluck('key')->all(),
            'snapshot' => ['filters' => $data['params'], 'counts' => $data['counts']], 'ip_address' => $request->ip()]);

        return $pdf;
    }

    public function create(Request $request): View
    {
        abort_if($request->user()->hasRole('Administrator'), 403);
        return view('accomplishments.create', [
            'targets' => $this->tracking->legacyTargets($request->user(), true)->with('targetable')->latest()->get(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $this->validatedData($request);
        $accomplishment = Accomplishment::create([...$data, 'submitted_by' => $request->user()->id]);

        return redirect()->route('accomplishments.show', $accomplishment)
            ->with('status', 'Accomplishment submitted successfully.');
    }

    public function show(Request $request, Accomplishment $accomplishment): View
    {
        $target = $this->tracking->legacyTargets($request->user())->findOrFail($accomplishment->performance_target_id);
        $accomplishment->setRelation('performanceTarget', $target);
        return view('accomplishments.show', [
            'accomplishment' => $accomplishment->load('submittedBy'),
            'canEdit' => $request->user()->id === $accomplishment->submitted_by
                && ! $request->user()->hasRole('Administrator')
                && $this->tracking->legacyTargets($request->user(), true)->whereKey($target->id)->exists()
                && (app(PcrCompliance::class)->cycle($target->targetable)?->isOpen() ?? true),
        ]);
    }

    public function edit(Request $request, Accomplishment $accomplishment): View
    {
        abort_unless($request->user()->id === $accomplishment->submitted_by, 403);
        $target = $this->editable($request, $accomplishment->performance_target_id);
        return view('accomplishments.edit', ['accomplishment' => $accomplishment, 'targets' => collect([$target])]);
    }

    public function update(Request $request, Accomplishment $accomplishment): RedirectResponse
    {
        abort_unless($request->user()->id === $accomplishment->submitted_by, 403);
        $data = $this->validatedData($request);
        abort_unless((int) $data['performance_target_id'] === $accomplishment->performance_target_id, 403);
        $accomplishment->update($data);

        return redirect()->route('accomplishments.show', $accomplishment)
            ->with('status', 'Accomplishment updated successfully.');
    }

    private function editable(Request $request, int $id): PerformanceTarget
    {
        abort_if($request->user()->hasRole('Administrator'), 403);
        $target = $this->tracking->legacyTargets($request->user(), true)->findOrFail($id);
        \App\Services\ReportCorrection::assertEvidenceEditable($target->targetable);
        abort_if(app(PcrCompliance::class)->cycle($target->targetable)?->isOpen() === false, 422, 'This period is closed.');

        return $target;
    }

    private function validatedData(Request $request): array
    {
        $data = $request->validate([
            'performance_target_id' => ['required', 'integer', Rule::exists('performance_targets', 'id')],
            'details' => ['required', 'string', 'max:5000'],
            'completion_percentage' => ['required', 'numeric', 'min:0', 'max:100'],
        ]);
        $this->editable($request, $data['performance_target_id']);

        return $data;
    }
}
