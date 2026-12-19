<?php

namespace App\Support;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

class PlanningEvidenceUpload
{
    public const MAX_FILES = 20;

    public const MAX_BYTES = 32 * 1024 * 1024;

    public function files(Request $request): array
    {
        if (array_key_exists('files', $request->all())) {
            abort_unless($request->user()->usesTestingWorkspace(), 422, 'Multiple-file planning MOV uploads are available in the testing system only.');
            $request->validate(['files' => ['required', 'array', 'min:1', 'max:'.self::MAX_FILES],
                'files.*' => ['required', ...MovUpload::IMAGE_RULES], 'evidence' => ['prohibited']]);

            return $request->file('files');
        }
        $request->validate(['evidence' => ['required', ...MovUpload::IMAGE_RULES]]);

        return [$request->file('evidence')];
    }

    public function assertFits(array $incoming, array $existing = []): void
    {
        if (count($incoming) + count($existing) > self::MAX_FILES) {
            throw ValidationException::withMessages(['files' => 'Use at most 20 MOV images in one accomplishment, including previously uploaded files.']);
        }
        $bytes = array_sum(array_map(fn ($file) => $file->getSize(), $incoming));
        foreach ($existing as $file) {
            if (! Storage::disk('local')->exists($file['path'])) {
                throw ValidationException::withMessages(['files' => 'An existing MOV file is missing. Ask the administrator to check it before adding evidence.']);
            }
            $bytes += Storage::disk('local')->size($file['path']);
        }
        if ($bytes > self::MAX_BYTES) {
            throw ValidationException::withMessages(['files' => 'Keep all MOV images for this accomplishment within 32 MB, including previously uploaded files.']);
        }
    }

    public function store(array $files): array
    {
        $stored = [];
        try {
            foreach ($files as $file) {
                $path = $file->store('planning-outputs', 'local');
                if (! $path) {
                    throw new \RuntimeException('The MOV files could not be saved. Please retry.');
                }
                $stored[] = ['path' => $path, 'name' => $file->getClientOriginalName()];
            }

            return $stored;
        } catch (\Throwable $error) {
            Storage::disk('local')->delete(array_column($stored, 'path'));
            throw $error;
        }
    }
}
