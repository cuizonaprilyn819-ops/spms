<?php

namespace App\Services;

use App\Models\{Ipcr, Mov, PlanningOutput, TargetMov, WorkflowAudit};
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** Keep report wording separate from the evidence, AI findings and agreed target. */
class ReportCorrection
{
    public const REASONS = [
        'wording' => 'Report wording correction only',
        'mov' => 'MOV revision required',
        'both' => 'Both report and MOV correction',
    ];

    public static function context(Model $report): array
    {
        return json_decode($report->getRawOriginal('target_context') ?? 'null', true) ?? [];
    }

    public static function current(Model $report): ?array
    {
        return self::context($report)['correction'] ?? null;
    }

    public static function wordingOnly(Model $report): bool
    {
        return $report->status === 'returned' && (self::current($report)['type'] ?? null) === 'wording';
    }

    public static function fields(Model $report, string $key): array
    {
        return self::context($report)['pcr_wording'][$key] ?? [];
    }

    public static function restrictEdit(Model $report): void
    {
        abort_if($report->status === 'returned' && self::current($report), 422, 'Use the correction form on the returned report.');
    }

    public static function assertEvidenceEditable(Model $report): void
    {
        abort_if(self::current($report) && ($report->status !== 'returned' || self::wordingOnly($report)), 422,
            'The submitted MOV and analysis are locked. Use the correction form for returned wording.');
    }

    public static function evidenceLocked(Mov|PlanningOutput|TargetMov $file): bool
    {
        if ($file instanceof TargetMov) {
            return app(TargetMovReview::class)->uploadsLocked($file->office_target_id, $file->user_id);
        }
        $target = $file instanceof Mov ? $file->performanceTarget : $file->target;
        $report = $target?->plan?->report ?? $target?->targetable;

        return $report && (self::wordingOnly($report) || (self::current($report) && $report->status !== 'returned'));
    }

    public function start(Model $report, string $type, string $remarks, ?int $revision): void
    {
        $context = self::context($report);
        $details = ['type' => $type, 'remarks' => $remarks, 'version' => (string) Str::uuid()];
        if ($type !== 'mov') {
            $details['before'] = app(PcrForm::class)->form(strtolower(class_basename($report)), $report, false, false, false, forCorrection: true);
            if ($report instanceof Ipcr && $report->office_target_id) {
                $details['before'] = array_intersect_key($details['before'], ['office-'.$report->office_target_id => true]);
            }
            if (!$details['before']) {
                throw ValidationException::withMessages(['remarks' => 'No editable report lines were found. Check the report before returning it.']);
            }
        }
        // Direct office IPCR and organizational source revisions have their own pinned MOV checks.
        if ($type !== 'wording' && !$revision && !($report instanceof Ipcr && app(TargetMovReview::class)->required($report->officeTarget))) {
            $details['files'] = $this->files($report);
        }
        $context['correction'] = $details;
        WorkflowAudit::record($report, 'Requested PCR correction', self::current($report), $details);
        $this->write($report, $context);
    }

    public function save(Model $report, array $input): void
    {
        $context = self::context($report);
        $request = $context['correction'] ?? null;
        abort_unless($report->status === 'returned' && isset($request['before']), 422);
        $data = Validator::make($input, [
            'version' => 'required|uuid',
            'lines' => ['required', 'array:'.implode(',', array_keys($request['before']))],
            'lines.*' => 'required|array:statement,indicator',
            'lines.*.statement' => 'sometimes|nullable|string|max:5000',
            'lines.*.indicator' => 'sometimes|nullable|string|max:5000',
            'matches_evidence' => 'accepted',
        ])->validate();
        if ($data['version'] !== $request['version']) {
            throw ValidationException::withMessages(['lines' => 'This report has changed. Reopen the latest correction request.']);
        }
        $changes = $request['changes'] ?? [];
        foreach ($data['lines'] as $key => $fields) {
            foreach ($fields as $field => $value) {
                $old = trim(str_replace("\r\n", "\n", (string) $request['before'][$key][$field]));
                $value = str_replace("\r\n", "\n", (string) $value);
                if ($old === (string) $value) {
                    unset($changes[$key][$field]);
                    continue;
                }
                if (blank($value)) {
                    throw ValidationException::withMessages(['lines' => 'Enter the corrected wording instead of removing the text.']);
                }
                if ($field === 'indicator' && $this->numbers($old) !== $this->numbers($value)) {
                    throw ValidationException::withMessages(['lines' => 'Keep all numbers in the success indicator unchanged. Use an amendment to change a commitment.']);
                }
                $changes[$key][$field] = $value;
            }
        }
        $changes = array_filter($changes);
        if (!$changes || $changes === ($request['changes'] ?? [])) {
            throw ValidationException::withMessages(['lines' => 'Revise the incorrect wording before saving.']);
        }
        $request['prior'] ??= $context['pcr_wording'] ?? [];
        $context['pcr_wording'] = array_replace_recursive($request['prior'], $changes);
        $context['correction'] = [...$request, 'changes' => $changes, 'version' => (string) Str::uuid()];
        $this->write($report, $context);
        WorkflowAudit::record($report, 'Saved report wording correction', $request['changes'] ?? $request['before'], $changes);
    }

    public function issues(Model $report): array
    {
        $request = self::current($report);
        if (!$request || $report->status !== 'returned') return [];
        $issues = [];
        if (isset($request['before']) && empty($request['changes'])) $issues[] = 'Save the requested wording changes before resubmitting.';
        if (isset($request['files']) && !array_diff_assoc($this->files($report), $request['files'])) {
            $issues[] = 'Add revised MOV for the affected target before resubmitting. For consolidated targets the responsible person supplies the new evidence.';
        }
        return $issues;
    }

    public static function revisedFiles(Model $report, \Illuminate\Support\Collection $files): \Illuminate\Support\Collection
    {
        $old = self::current($report)['files'] ?? null;
        if ($report->status !== 'returned' || $old === null) return $files;
        $new = $files->filter(fn ($file) => !isset($old[$file->id])
            || ($file instanceof PlanningOutput && count($file->evidence['attachments'] ?? []) > $old[$file->id]));

        return $new->isEmpty() ? $files : $new;
    }

    private function files(Model $report): array
    {
        if ($report instanceof Ipcr && $report->office_target_id) {
            return TargetMov::where('office_target_id', $report->office_target_id)->where('user_id', $report->employee_id)
                ->get(['id'])->mapWithKeys(fn ($file) => [$file->id => 1])->all();
        }
        if ($plan = $report->commitmentPlan) {
            return app(CommitmentPlanning::class)->summaries($plan->targets)
                ->flatMap(fn ($line) => $line['outputs'])->unique('id')
                ->mapWithKeys(fn (PlanningOutput $out) => [$out->id => count($out->evidence['attachments'] ?? [])])->all();
        }
        return Mov::whereIn('performance_target_id', $report->performanceTargets()->select('id'))
            ->when($report instanceof Ipcr, fn ($q) => $q->where('uploaded_by', $report->employee_id))
            ->get(['id'])->mapWithKeys(fn ($file) => [$file->id => 1])->all();
    }

    private function numbers(string $value): array
    {
        preg_match_all('/\d+(?:[.,]\d+)?%?/', $value, $matches);
        sort($matches[0]);
        return $matches[0];
    }

    private function write(Model $report, array $context): void
    {
        $report->forceFill(['target_context' => json_encode($context, JSON_THROW_ON_ERROR)])->save();
    }
}
