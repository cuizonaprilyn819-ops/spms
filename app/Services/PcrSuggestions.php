<?php

namespace App\Services;

use App\Jobs\PreparePcrSuggestions;
use App\Models\CommitmentPlan;
use App\Models\PerformanceTarget;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

class PcrSuggestions
{
    public static function enabled(): bool
    {
        return config('spms.ai.enabled') && config('spms.ai.api_key') && config('spms.ai.model');
    }

    public function onAssignment(int $rootId): void
    {
        try {
            $lines = PerformanceTarget::currentPlanningRevision()->where('root_target_id', $rootId)
                ->with('plan.office')->get();
            $root = $lines->find($rootId);
            $inputs = [];
            foreach ($lines as $target) {
                if (! $target->plan || $target->needs_reconciliation || $target->contributes_only) {
                    continue;
                }
                [$phrase, $locked] = $this->measure($target, $root);
                if ($locked) {
                    $inputs[$target->id] = ['level' => $target->plan->level, 'indicator' => $phrase, 'protected_text' => $locked];
                }
            }
            $this->fetch($inputs, false, true);
        } catch (\Throwable $exception) {
            report($exception);
        }
    }

    public function onValidation(PerformanceTarget $target): void
    {
        try {
            $lines = [];
            while ($target && ! isset($lines[$target->id])) {
                $lines[$target->id] = $target;
                $target = $target->parentTarget;
            }
            $summaries = app(CommitmentPlanning::class)->summaries(collect($lines));
            $files = new \Illuminate\Database\Eloquent\Collection($summaries->flatMap(fn ($s) => $s['outputs'])->unique('id')->all());
            $files->loadMissing('analysis');
            $this->reviews(collect($lines)->map(fn ($line) => ['target' => $line, 'summary' => $summaries[$line->id]]));
        } catch (\Throwable $exception) {
            report($exception);
        }
    }

    public static function validate(array $input, array $row, bool $review): array
    {
        if ($review) {
            $rule = ['present', 'nullable', 'numeric', 'min:1', 'max:5', 'decimal:0,2'];
            $check = Validator::make($row, [
                'q' => $rule, 'e' => $rule, 't' => $rule, 'reason' => 'required|string|max:1500',
            ]);

            if ($check->fails()) {
                return [];
            }
            $valid = $check->validated();
            if (empty($input['deadline'])) {
                $valid['t'] = null;
            }
            if ($input['validated'] === null || $input['validated'] < $input['allocation']) {
                // Do not suggest an efficiency score or a completion claim for a shortfall.
                $valid['e'] = null;
                $valid['reason'] = 'Check efficiency against the validated total and the assigned standard.';
            }

            return $valid;
        }

        $phrase = $row['wording'] ?? null;
        // A model may include the example subject. Always use the actual plan's owner.
        if (is_string($phrase)) {
            $phrase = preg_replace('/^(?:I|we|(?:the )?(?:office|unit|division|campus))\s+(?:will|shall)\s+/i', '', trim($phrase));
        }
        if (! is_string($phrase) || ! preg_match('/^[a-z]/i', $phrase) || mb_strlen($phrase) > 1200) {
            return [];
        }
        preg_match_all('/\[M\d+\]/', $input['indicator'], $expected);
        preg_match_all('/\[M\d+\]/', $phrase, $actual);
        $rest = str_replace($actual[0], '', $phrase);
        if ($expected[0] !== $actual[0] || preg_match('/[\d\[\]<>]|\b(will|shall|approved|achieved|completed|rated|one|two|three|four|five|six|seven|eight|nine|ten|eleven|twelve)\b/i', $rest)) {
            return [];
        }

        return ['wording' => trim($phrase)];
    }

    /** Only the actor and prose vary. Numbers, units, dates and weights come from the assignment. */
    public function indicators(CommitmentPlan $plan, Collection $targets, bool $enqueue = true): array
    {
        $inputs = $templates = $result = [];
        $subject = $plan->level === 'ipcr' ? 'I' : $plan->office->name;
        $roots = PerformanceTarget::whereKey($targets->pluck('root_target_id')->filter()->unique()->values()->all())
            ->get(['id', 'quantity'])->keyBy('id');
        foreach ($targets as $target) {
            $root = $roots->get($target->root_target_id);
            [$phrase, $locked] = $this->measure($target, $root);
            $templates[$target->id] = [$phrase, $locked];
            if ($locked && ! $target->contributes_only && ! $target->needs_reconciliation) {
                $inputs[$target->id] = ['level' => $plan->level, 'indicator' => $phrase, 'protected_text' => $locked];
            }
        }

        $suggestions = $this->fetch($inputs, false, $enqueue);
        foreach ($targets as $target) {
            [$phrase, $locked] = $templates[$target->id];
            $ai = $suggestions[$target->id]['wording'] ?? null;
            $text = strtr($ai ?: $phrase, $locked);
            if ($locked) {
                $text = $ai || preg_match('/^(conduct|prepare|process|deliver|submit|complete|review|monitor|provide|organize|perform|publish|maintain|develop|implement|verify|facilitate|coordinate|support|assist|ensure)\b/i', $text)
                    ? $subject.' will '.lcfirst(rtrim($text, '.')).'.'
                    : $subject.' — '.$text;
            }
            $result[$target->id] = $text;
        }

        return $result;
    }

    private function measure(PerformanceTarget $target, ?PerformanceTarget $root): array
    {
        $text = trim($target->success_indicator ?: $target->target);
        if (! in_array($target->measurement, ['count', 'rate'], true) || ! is_numeric($target->quantity)) {
            return [$text, []];
        }
        $unit = trim($target->measurement === 'rate' ? '%' : (string) $target->unit);
        $quantity = $this->number($target->quantity);
        $amount = trim($quantity.($unit === '%' ? '' : ' ').$unit);
        $original = $this->number($root?->quantity ?? $target->quantity);
        $source = preg_quote($original, '/');
        if (! str_contains($original, '.')) {
            $source .= '(?:\.0+)?';
        }
        $date = $target->deadline?->format('F j, Y');
        $unitPattern = preg_quote($unit, '/');
        // Indicators may say "12 training sessions" even when the unit is "sessions".
        $pattern = '/(?<![\d.,])'.$source.'(?![\d.,])(?:\s+[\pL-]+){0,5}?\s*'.$unitPattern.'(?!\pL)/iu';
        $matched = 0;
        if ($unit !== '') {
            $text = preg_replace_callback($pattern, fn ($m) => preg_replace('/^[\d.]+/', $quantity, $m[0]), $text, -1, $matched);
        }
        if (! $matched && $original !== $quantity) {
            // Never display an inherited total as a child's commitment.
            $text = preg_replace('/(?<![\d.,])'.$source.'(?![\d.,])/u', $quantity, $target->target);
            $text = str_contains($text, $amount) ? $text : $text.' — '.$amount;
        } elseif (! $matched) {
            $text = rtrim($text, '.').' ('.$amount.')';
        }
        if ($date && ! str_contains($text, $date) && ! str_contains($text, $target->deadline->toDateString())) {
            $text = rtrim($text, '.').' by '.$date.'.';
        }

        if ((float) $quantity === 1.0 && preg_match('/(sessions|reports|requests|meetings|checks|workshops|activities|documents|summaries|trainings|students|cases|deployments)$/i', $unit)) {
            $singular = Str::singular($unit);
            $text = preg_replace('/\b1((?:\s+[\pL-]+){0,5}?\s+)'.$unitPattern.'\b/iu', '1$1'.$singular, $text);
            $unitPattern = preg_quote($singular, '/');
        }
        $locked = [];
        $patterns = ['\b(?:January|February|March|April|May|June|July|August|September|October|November|December)\s+\d{1,2},?\s+\d{4}', '\d{4}-\d{2}-\d{2}'];
        if ($unit !== '') {
            $patterns[] = '\d+(?:\.\d+)?(?:\s+[\pL-]+){0,5}?\s*'.$unitPattern.'(?!\pL)';
        }
        $patterns[] = '\d+(?:[.,]\d+)*%?';
        $template = preg_replace_callback('/'.implode('|', $patterns).'/iu', function ($m) use (&$locked) {
            $key = '[M'.count($locked).']';
            $locked[$key] = $m[0];

            return $key;
        }, $text);

        return [$template, $locked];
    }

    private function number(float $value): string
    {
        return rtrim(rtrim(number_format($value, 2, '.', ''), '0'), '.');
    }

    public function reviews(Collection $lines, bool $enqueue = true, ?int $retryId = null): array
    {
        $inputs = [];
        $states = [];
        foreach ($lines as $line) {
            $target = $line['target'];
            $summary = $line['summary'];
            $outputs = $summary['outputs'];
            if ($target->needs_reconciliation || $target->contributes_only || $outputs->isEmpty()
                || $outputs->contains(fn ($out) => ! $out->validated_at)) {
                $states[$target->id] = ['status' => 'waiting'];
                continue;
            }
            if (! self::enabled()) {
                $states[$target->id] = ['status' => 'disabled'];
                continue;
            }
            if ($outputs->contains(fn ($out) => ! $out->analysis?->isReady()
                || ($out->analysis->findings['supported'] ?? false) !== true
                || ($out->analysis->findings['reported_quantity_supported'] ?? true) === false)) {
                $states[$target->id] = ['status' => 'evidence'];
                continue;
            }

            $limit = max(60, min(1500, intdiv(10000, $outputs->count())));
            $inputs[$target->id] = [
                'level' => $target->plan->level, 'target' => $target->target, 'standards' => mb_substr((string) $target->standards, 0, 800),
                'success_indicator' => mb_substr((string) $target->success_indicator, 0, 1000),
                'allocation' => $target->quantity, 'measure' => $target->measurement, 'unit' => $target->unit,
                'deadline' => $target->deadline?->toDateString(), 'validated' => $summary['validated'],
                'findings' => $outputs->sortBy('id')->map(fn ($out) => mb_substr(implode("\n", array_filter([
                    $out->analysis->evidenceRemarks(), $out->analysis->statement,
                    $out->analysis->findings['target_assessment'] ?? null,
                    implode(' ', array_filter((array) ($out->analysis->findings['source_excerpts'] ?? []), 'is_string')),
                ])), 0, $limit))->values()->all(),
            ];
        }

        return $states + $this->fetch($inputs, true, $enqueue, $retryId);
    }

    private function fetch(array $inputs, bool $review, bool $enqueue, ?int $retryId = null): array
    {
        if (! $inputs || ! self::enabled()) {
            return [];
        }
        $keys = [];
        foreach ($inputs as $id => $input) {
            $keys[$id] = 'pcr-'.hash('sha256', json_encode([$review ? 4 : 3, config('spms.ai.model'), $review ? $id : null, $input], JSON_THROW_ON_ERROR));
        }
        $cached = Cache::many(array_values(array_unique($keys)));
        $missing = $results = [];
        foreach ($keys as $id => $key) {
            $retry = $review && $id === $retryId && empty($cached[$key]);
            if (isset($cached[$key]) && ! $retry) {
                $results[$id] = $cached[$key];
            } elseif (($enqueue || $retry) && ! isset($missing[$key]) && Cache::add($key.'-pending', true, 600)) {
                if ($retry && Cache::get($key) === []) {
                    Cache::forget($key);
                }
                $missing[$key] = $inputs[$id];
            }
        }
        foreach (array_chunk($missing, $review ? 5 : 12, true) as $batch) {
            try {
                PreparePcrSuggestions::dispatch($batch, $review);
            } catch (\Throwable $e) {
                foreach ($batch as $key => $_) {
                    Cache::forget($key.'-pending');
                }
                report($e);
            }
        }

        if ($review) {
            // Polling reads the existing batch. It must never start another paid request.
            $pendingKeys = array_map(fn ($key) => $key.'-pending', array_diff_key($keys, $results));
            $pending = $pendingKeys ? Cache::many(array_values($pendingKeys)) : [];
            foreach ($keys as $id => $key) {
                $row = $results[$id] ?? null;
                if ($row === null && ! empty($pending[$key.'-pending'])) {
                    $results[$id] = ['status' => 'pending'];
                    continue;
                }
                // A synchronous worker or a worker finishing between cache reads may already be done.
                $row ??= Cache::get($key);
                $results[$id] = $row ? ['status' => 'ready', ...$row] : ['status' => 'failed'];
            }
        }

        return $results;
    }
}
