<?php

namespace App\Services;

use App\Models\OfficeTarget;
use App\Models\TargetMov;
use App\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Query\Builder;

class TargetMovSubmissions
{
    public function forTarget(OfficeTarget $target, User $viewer, bool $isDirector, bool $canReview, array $managed): LengthAwarePaginator
    {
        $visible = TargetMov::where('office_target_id', $target->id)
            ->when(! $isDirector, fn ($query) => $canReview
                ? $query->whereIn('office_id', $managed)
                : $query->where('user_id', $viewer->id));

        // Keep the newest file as the batch's pagination key. Files without a batch
        // ID were uploaded independently and retain their own review records.
        $submissions = (clone $visible)->with('employee:id,name,office_id')
            ->whereNotExists(fn (Builder $newer) => $newer->from('target_movs as newer')
                ->whereColumn('newer.office_target_id', 'target_movs.office_target_id')
                ->whereColumn('newer.user_id', 'target_movs.user_id')
                ->whereColumn('newer.office_id', 'target_movs.office_id')
                ->whereColumn('newer.submission_context->batch_id', 'target_movs.submission_context->batch_id')
                ->whereColumn('newer.id', '>', 'target_movs.id'))
            ->latest()->orderByDesc('id')->paginate(10, ['*'], 'target_mov_page')
            ->withQueryString()->fragment('target-movs');

        if ($submissions->isEmpty()) {
            return $submissions;
        }

        $batchIds = $submissions->getCollection()->map(fn (TargetMov $file) => $file->submission_context['batch_id'] ?? null)->filter()->unique()->all();
        $filesByBatch = $batchIds === [] ? collect() : (clone $visible)
            ->whereIn('submission_context->batch_id', $batchIds)->orderBy('id')->get()
            ->groupBy(fn (TargetMov $file) => $this->batchKey($file));
        $latestIds = (clone $visible)->whereIn('user_id', $submissions->getCollection()->pluck('user_id')->unique()->all())
            ->selectRaw('user_id, max(id) as latest_id')->groupBy('user_id')->pluck('latest_id', 'user_id');

        $submissions->through(function (TargetMov $file) use ($filesByBatch, $latestIds) {
            $files = $filesByBatch->get($this->batchKey($file), collect([$file]));

            return [
                'file' => $file,
                'files' => $files,
                'review' => $files->first(),
                'latest' => $file->id === (int) $latestIds[$file->user_id],
            ];
        });
        (new Collection($submissions->getCollection()->pluck('review')->all()))->load(['analysis', 'planningReview']);

        return $submissions;
    }

    private function batchKey(TargetMov $file): string
    {
        return $file->user_id.':'.$file->office_id.':'.($file->submission_context['batch_id'] ?? '');
    }
}
