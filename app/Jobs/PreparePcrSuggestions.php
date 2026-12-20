<?php

namespace App\Jobs;

use App\Services\PcrSuggestions;
use App\Services\TargetDocumentAi;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;

class PreparePcrSuggestions implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 75;

    public function __construct(public array $inputs, public bool $review)
    {
        $this->onConnection('target-assistance')->onQueue('target-assistance');
    }

    public function handle(TargetDocumentAi $ai): void
    {
        $batch = [];
        foreach ($this->inputs as $key => $input) {
            if (! Cache::has($key)) {
                $batch[] = ['key' => $key, ...$input];
            }
        }
        if (! $batch) {
            return;
        }

        try {
            $rows = $ai->pcrSuggestions($batch, $this->review);
        } catch (\RuntimeException) {
            // Keep the verified values available. Reopening after the cooldown may retry.
            $rows = [];
        }
        foreach ($batch as $input) {
            $key = $input['key'];
            $safe = PcrSuggestions::validate($input, $rows[$key] ?? [], $this->review);
            Cache::put($key, $safe ?: [], $safe ? now()->addDays(30) : now()->addMinutes(10));
            Cache::forget($key.'-pending');
        }
    }
}
