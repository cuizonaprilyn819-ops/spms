<?php

namespace App\Http\Controllers;

use App\Models\CommitmentPlan;
use App\Models\PcrScorecard;
use App\Models\User;
use App\Services\CommitmentPlanning;
use App\Services\PcrScoring;
use App\Services\PcrSignoff;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class PcrScorecardController extends Controller
{
    public function __construct(private CommitmentPlanning $planning, private PcrScoring $scoring) {}

    private function managers()
    {
        return User::role(PcrSignoff::ROLES);
    }

    private function data(Request $request, CommitmentPlan $plan): array
    {
        $user = $request->user();
        abort_unless($this->planning->organization->canView($user, $plan), 403);
        $card = $plan->scorecard;
        $configure = $this->planning->organization->hasGrant($user, $plan->office)
            && $plan->state === 'draft' && $plan->cycle->isOpen() && $plan->report->status !== 'approved';
        $lines = $card?->stage === 'approved' ? $card->assessment['lines'] : $this->scoring->evidence($plan);
        $actors = $configure ? $this->managers()->orderBy('name')->get(['id', 'name']) : collect();
        $sections = $card?->layout['sections'] ?? array_map(fn ($item) => [
            'category' => $item[0], 'name' => $item[1], 'original' => $item[2], 'weight' => $item[2],
        ], $this->scoring->defaults($plan->level));
        $flags = $this->scoring->flags($lines, $plan);
        $labels = PcrSignoff::TITLES[$plan->level];

        return compact('plan', 'card', 'configure', 'lines', 'actors', 'sections', 'flags', 'labels');
    }

    public function show(Request $request, CommitmentPlan $plan)
    {
        return response()->view('scorecards.show', $this->data($request, $plan))->header('Cache-Control', 'private, no-store');
    }

    public function pdf(Request $request, CommitmentPlan $plan)
    {
        $data = $this->data($request, $plan);
        abort_unless($data['card'], 404);
        $document = Pdf::loadView('scorecards.pdf', $data)->setPaper('legal', 'landscape');

        return $document->download($plan->level.'-'.$plan->id.'-r'.$plan->revision.'.pdf')->header('Cache-Control', 'private, no-store');
    }

    public function configure(Request $request, CommitmentPlan $plan)
    {
        DB::transaction(function () use ($request, $plan) {
            $this->planning->lockRoot($plan);
            $plan = CommitmentPlan::lockForUpdate()->findOrFail($plan->id);
            $actor = $request->user();
            abort_unless($this->planning->organization->hasGrant($actor, $plan->office), 403);
            $this->planning->writable($plan);
            abort_unless(in_array($plan->report->status, ['draft', 'returned'], true), 422);
            $card = $plan->scorecard;
            abort_unless($request->integer('revision') === $plan->revision && $request->integer('version') === ($card?->version ?? 0), 409);
            $d = $request->validate([
                'designation' => 'required|string|max:250',
                'reason' => 'nullable|string|max:2000',
                'sections' => 'required|array|min:1|max:60',
                'sections.*' => 'array:category,name,original,weight',
                'sections.*.category' => ['required', Rule::in(array_keys(PcrScoring::CATEGORIES))],
                'sections.*.name' => 'required|string|max:180|distinct:ignore_case',
                'sections.*.weight' => 'required|numeric|gt:0|max:100|decimal:0,2',
                'sections.*.original' => 'required|numeric|min:0|max:100|decimal:0,2',
                'rows' => 'required|array',
                'rows.*' => 'array:section,objective,activity,accountable,budget,local_indicator',
                'rows.*.section' => 'required|integer|min:0',
                'rows.*.objective' => 'required|string|max:500',
                'rows.*.activity' => 'nullable|string|max:500',
                'rows.*.local_indicator' => 'nullable|string|max:1500',
                'rows.*.budget' => 'nullable|numeric|min:0|max:9999999999.99|decimal:0,2',
                'rows.*.accountable' => 'required|string|max:500',
                'commitment_approver_id' => [$plan->level === 'ipcr' ? 'required' : 'nullable', 'integer'],
                'assessor_id' => 'required|integer',
                'reviewer_id' => [$plan->level === 'ipcr' ? 'nullable' : 'required', 'integer'],
                'approver_id' => 'required|integer',
                'confirm' => 'accepted',
            ]);
            $ids = collect(['commitment_approver_id', 'assessor_id', 'reviewer_id', 'approver_id'])
                ->mapWithKeys(fn ($field) => [$field => isset($d[$field]) ? (int) $d[$field] : null]);
            $forbidden = [$plan->prepared_by, $plan->employee_id ?: $plan->office->head_id];
            $final = $ids->except('commitment_approver_id')->filter();
            if ($final->unique()->count() !== $final->count() ||
                $ids['commitment_approver_id'] === $plan->reviewer_id ||
                $ids->filter()->intersect($forbidden)->isNotEmpty() ||
                $ids->filter()->diff($this->managers()->pluck('id'))->isNotEmpty()) {
                throw ValidationException::withMessages(['assessor_id' => 'Assign independent authorized staff. Keep the commitment reviewer separate from the next approver, and choose distinct final signatories.']);
            }
            $layout = collect($d)->only('designation', 'reason', 'sections', 'rows')->all();
            $names = $this->managers()->whereIn('id', $ids->filter())->pluck('name', 'id');
            $layout['names'] = $ids->filter()->map(fn ($id) => $names[$id])->all();
            $this->scoring->checkLayout($layout, $plan->targets()->get());
            $card ??= new PcrScorecard(['commitment_plan_id' => $plan->id, 'revision' => $plan->revision, 'decisions' => [], 'version' => 0]);
            $before = $card->layout;
            $card->fill([...$ids->all(), 'layout' => $layout, 'reviewed_at' => null]);
            $card->record($actor, 'Weights and signatories configured', $d['reason'] ?? null);
            $plan->update(['agreed_at' => null]);
            $this->planning->event($plan, $actor, 'Scorecard configured', ['revision' => $plan->revision, 'previous_layout' => $before, 'layout' => $layout, 'signatories' => $ids->all()]);
        });

        return back()->with('status', 'Scorecard saved. Review commitments and record any required agreement.');
    }

    public function decide(Request $request, CommitmentPlan $plan, string $action, PcrSignoff $workflow)
    {
        $data = $request->validate([
            'revision' => 'required|integer', 'version' => 'required|integer',
            'notes' => [$action === 'return' ? 'required' : 'nullable', 'string', 'max:3000'],
            'ratings' => 'sometimes|array', 'ratings.*' => 'array:q,e,t,status,remarks',
            'ratings.*.status' => 'required|in:rated,na', 'ratings.*.remarks' => 'nullable|string|max:2000',
            'ratings.*.q' => 'nullable|numeric|min:1|max:5|decimal:0,2',
            'ratings.*.e' => 'nullable|numeric|min:1|max:5|decimal:0,2',
            'ratings.*.t' => 'nullable|numeric|min:1|max:5|decimal:0,2',
            'confirm' => 'accepted',
        ]);
        $workflow->act($plan, $request->user(), $action, $data);

        return back()->with('status','Performance review updated.');
    }
}
