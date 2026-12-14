<?php

namespace App\Services;

use App\Models\CommitmentPlan;
use App\Models\Evaluation;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

class PcrScoring
{
    public const CATEGORIES = ['strategic' => 'Strategic priorities', 'core' => 'Core functions', 'support' => 'Support functions'];

    // Suggestions are editable. Only explicitly confirmed percentages enter the computation.
    public function defaults(string $level): array
    {
        return match ($level) {
            'dpcr' => [['strategic', 'Strategic objectives', 70], ['core', 'Core functions', 20], ['support', 'Support functions', 10]],
            'upcr' => [['strategic', 'Strategic priorities', 15], ['core', 'Program chair', 35], ['core', 'Teaching faculty', 30], ['support', 'Support functions', 10]],
            'ipcr' => [['strategic', 'Strategic priorities', 15], ['core', 'Research', 10], ['core', 'Extension', 10], ['core', 'Instruction', 15], ['core', 'Administration', 40], ['support', 'Support functions', 10]],
            default => [['strategic', 'Strategic goal', 50], ['core', 'Core functions', 30], ['support', 'Support functions', 10]],
        };
    }

    public function checkLayout(array $layout, Collection $targets): void
    {
        $sections = collect($layout['sections']);
        if ($sections->keys()->contains(fn ($id) => ! is_int($id) || $id < 0)) {
            $this->fail('Invalid section identifier.');
        }
        $total = $sections->sum(fn ($s) => (int) round($s['weight'] * 100));
        if ($total !== 10000) {
            $this->fail('Confirmed section weights must total 100%. Current total is '.($total / 100).'%.');
        }
        if ($sections->contains(fn ($s) => (float) $s['weight'] !== (float) $s['original']) && blank($layout['reason'] ?? null)) {
            $this->fail('Explain the change from the original weights.');
        }
        $rows = collect($layout['rows']);
        if ($targets->isEmpty() || $targets->count() !== $rows->count() || $targets->pluck('id')->diff($rows->keys())->isNotEmpty()) {
            $this->fail('Assign each current indicator to a section. Refresh the scorecard after adding or amending targets.');
        }
        $used = $rows->pluck('section')->unique();
        if ($used->diff($sections->keys())->isNotEmpty() || $sections->keys()->diff($used)->isNotEmpty()) {
            $this->fail('Every section must have an indicator and each indicator must use a listed section.');
        }
    }

    public function evidence(CommitmentPlan $plan): array
    {
        $lines = [];
        foreach ($plan->targets()->orderBy('id')->get() as $target) {
            $s = app(CommitmentPlanning::class)->summary($target);
            $outputs = $s['outputs']->sortBy('id');
            $lines[$target->id] = [
                ...($target->contributes_only ? ['contributor' => true] : []),
                'title' => $target->target, 'indicator' => $target->success_indicator,
                'measure' => $target->measurement, 'target' => $target->quantity, 'unit' => $target->unit,
                'deadline' => $target->deadline->toDateString(), 'standards' => $target->standards,
                'duty' => $target->allocation_basis['duty_reason'] ?? null,
                'source' => $target->source_evidence, 'root' => $target->root_target_id,
                'parent' => $target->parent_target_id, 'reported' => $s['reported'], 'validated' => $s['validated'],
                'extra' => $s['extra'], 'unallocated' => $s['unallocated'],
                'pending' => $outputs->whereNull('validated_at')->count(),
                'outputs' => $outputs->map(fn ($out) => [
                    ...($target->contributes_only ? ['contribution' => $s['contributions']->get($out->id)] : []),
                    'id' => $out->id, 'reference' => $out->reference, 'details' => $out->details,
                    'quantity' => $out->quantity, 'numerator' => $out->numerator, 'denominator' => $out->denominator,
                    'validated_by' => $out->validated_by, 'mode' => $out->submission_mode, 'target' => $out->performance_target_id,
                    'evidence_hash' => hash('sha256', json_encode($out->evidence, JSON_THROW_ON_ERROR)),
                    'validated_at' => $out->validated_at?->toIso8601String(),
                ])->values()->all(),
            ];
        }

        return $lines;
    }

    public function flags(array $lines, CommitmentPlan $plan): array
    {
        $flags = [];
        $seen = [];
        foreach ($lines as $key => $line) {
            $flag = function ($message) use (&$flags, $key) {
                $flags[] = "#$key — ".$message;
            };
            $date = Carbon::parse($line['deadline']);
            if (! $date->betweenIncluded($plan->cycle->periodStart(), $plan->cycle->periodEnd())) {
                $flag('Deadline outside the rating period.');
            }
            if (preg_match_all('/\b20\d{2}\b/', $line['indicator'].' '.$line['title'], $years)
                && array_diff($years[0], [(string) $plan->cycle->year])) {
                $flag('A different year appears in the target. Check the reference period.');
            }
            if ($line['extra'] > 0) {
                $flag('Reported quantity exceeds the commitment. Check scope and unique outputs.');
            }
            if ($line['unallocated'] > 0) {
                $flag('Part of the commitment is unallocated.');
            }
            $origins = [];
            foreach ($line['outputs'] as $output) {
                $origins[$output['target']] = true;
                $ref = mb_strtolower(trim($output['reference']));
                if (isset($seen[$ref]) && $seen[$ref] !== $key) {
                    $flag('Output reference also appears under #'.$seen[$ref].'. Confirm the scope.');
                }
                $seen[$ref] = $key;
            }
            if (isset($origins[$key]) && count($origins) > 1) {
                $flag('Direct and subordinate outputs coexist. Check for overlapping totals.');
            }
        }

        return array_unique($flags);
    }

    public function calculate(array $layout, array $lines, array $ratings): array
    {
        $groups = [];
        foreach ($lines as $id => $line) {
            $r = $ratings[$id] ?? [];
            $section = $layout['rows'][$id]['section'];
            if ($line['pending']) {
                $this->fail("Validate all supporting outputs for #$id before assessment.");
            }
            if (($r['status'] ?? '') === 'na') {
                if (blank($r['remarks'] ?? null)) {
                    $this->fail("Explain the N/A exclusion for #$id.");
                }
                $lines[$id] += ['average' => null, 'remarks' => $r['remarks'], 'status' => 'na'];

                continue;
            }
            foreach (['q', 'e', 't'] as $key) {
                if (! isset($r[$key]) || ! is_numeric($r[$key]) || $r[$key] < 1 || $r[$key] > 5) {
                    $this->fail("Enter Q, E and T from 1 to 5 for #$id or explain N/A.");
                }
            }
            if (($line['contributor'] ?? false) && ! collect($line['outputs'])->contains(
                fn ($out) => filled($out['contribution'] ?? null) && filled($out['validated_at'] ?? null)
            )) {
                $this->fail("Record the contribution for #$id against validated owner evidence before rating it.");
            }
            if (! $line['outputs']) {
                $this->fail("Attach and validate evidence for #$id, including evidence of non-completion.");
            }
            $avg = Evaluation::computeAverage($r['q'], $r['e'], $r['t']);
            $lines[$id] += ['average' => $avg, 'q' => $r['q'], 'e' => $r['e'], 't' => $r['t'], 'remarks' => $r['remarks'] ?? null, 'status' => 'rated'];
            $groups[$section][] = $avg;
        }
        $sections = $layout['sections'];
        $total = 0;
        foreach ($sections as $key => &$section) {
            if (empty($groups[$key])) {
                $this->fail('No applicable rows in '.$section['name'].'. Review the weights through an amendment.');
            }
            $mean = array_sum($groups[$key]) / count($groups[$key]);
            $section['mean'] = round($mean, 4);
            $section['points'] = round($mean * $section['weight'] / 100, 3);
            $total += $section['points'];
        }
        $total = round($total, 3);

        return ['lines' => $lines, 'sections' => $sections, 'total' => $total, 'adjective' => Evaluation::adjectivalRating($total)];
    }

    private function fail(string $message): never
    {
        throw ValidationException::withMessages(['scorecard' => $message]);
    }
}
