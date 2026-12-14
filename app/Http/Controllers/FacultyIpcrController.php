<?php

namespace App\Http\Controllers;

use App\Models\CommitmentPlan;
use App\Models\EvaluationCycle;
use App\Services\AiAssistant;
use App\Services\FacultyIpcr;
use App\Services\IpcrIndicatorReview;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class FacultyIpcrController extends Controller
{
    public function generate(Request $request, EvaluationCycle $cycle, FacultyIpcr $generator)
    {
        $input = $request->validate([
            'token' => 'required|string|size:64',
            'shares' => 'array', 'shares.*' => 'required|numeric|gt:0|decimal:0,2|max:9999999999.99',
            'reasons' => 'array', 'reasons.*' => 'required|string|max:2000',
            'shared' => 'array', 'shared.*' => 'required|in:owner,contributor',
            'with_ai' => 'boolean',
        ]);
        [$plan, $added] = $generator->generate($request->user(), $cycle, $input);
        $response = redirect()->route('planning.show', $plan);
        if (! $added) {
            return $response->with('status', 'Opened your existing IPCR. No targets were added.');
        }
        if ($request->boolean('with_ai')) {
            $response->with('suggest_for_ipcr', $plan->id);
        }

        return $response->with('status', count($added).' UPCR '.Str::plural('target', count($added)).' added to your draft. Review your commitments before submitting.');
    }

    public function suggest(Request $request, CommitmentPlan $plan, IpcrIndicatorReview $review, AiAssistant $ai)
    {
        $data = $request->validate(['signature' => 'required|string|size:64']);
        $actions = $review->suggestions($request->user(), $plan, $data['signature'], $ai);

        return response()->json(['actions' => $actions]);
    }

    public function save(Request $request, CommitmentPlan $plan, IpcrIndicatorReview $review)
    {
        $data = $request->validate(['signature' => 'required|string|size:64', 'actions' => 'required|array', 'actions.*' => ['nullable', 'string', 'max:250', 'not_regex:/[\pN<>\r\n%]/u']]);
        $review->save($request->user(), $plan, $data['signature'], $data['actions']);

        return redirect()->route('planning.show', $plan)->with('status', 'Your reviewed indicators are saved. The IPCR is still a draft.');
    }
}
