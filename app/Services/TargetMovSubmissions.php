<?php

namespace App\Services;

use App\Models\OfficeTarget;
use App\Models\TargetMov;
use App\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Collection;

class TargetMovSubmissions
{
    public function forTarget(OfficeTarget $target, User $viewer, bool $isDirector, bool $canReview, array $managed): LengthAwarePaginator
    {
        $visible = TargetMov::where('office_target_id', $target->id)
            ->when(! $isDirector, fn ($query) => $canReview
                ? $query->whereIn('office_id', $managed)
                : $query->where('user_id', $viewer->id));

        // Select only the latest visible submission per employee before paginating.
        $submissions = (clone $visible)->with('employee:id,name,office_id')
            ->whereIn('target_movs.id', (clone $visible)->selectRaw('max(id)')->groupBy('user_id'))
            ->latest()->orderByDesc('id')->paginate(10, ['*'], 'target_mov_page')
            ->withQueryString()->fragment('target-movs');

        if ($submissions->isEmpty()) {
            return $submissions;
        }

        $batchIds = $submissions->getCollection()->map(fn (TargetMov $file) => $file->submission_context['batch_id'] ?? null)->filter()->unique()->all();
        $filesByBatch = $batchIds === [] ? collect() : (clone $visible)
            ->whereIn('submission_context->batch_id', $batchIds)->orderBy('id')->get()
            ->groupBy(fn (TargetMov $file) => $this->batchKey($file));
        $submissions->through(function (TargetMov $file) use ($filesByBatch) {
            $files = $filesByBatch->get($this->batchKey($file), collect([$file]));

            return [
                'file' => $file,
                'files' => $files,
                'review' => $files->first(),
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
