<?php

namespace Tests\Feature;

use App\Models\TargetDocument;
use App\Services\PlanningPdfPages;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tests\TestCase;

class HybridPlanningPdfTest extends TestCase
{
    public function test_missing_pdf_tools_preserve_the_original_for_native_vision_input(): void
    {
        $disk = Storage::fake('local');
        config(['historical-pcr.pdfinfo' => 'missing-pdfinfo-tool']);
        $document = new TargetDocument(['path' => 'plans/source.pdf']);
        $original = "%PDF-1.4\nsample\n%%EOF";
        $disk->put($document->path, $original);
        $parts = (new PlanningPdfPages)->content($document);
        $this->assertCount(1, $parts);
        $this->assertSame('input_file', $parts[0]['type']);
        $this->assertSame('data:application/pdf;base64,'.base64_encode($original), $parts[0]['file_data']);
        $this->assertSame([$document->path], $disk->allFiles());
    }

    public function test_fallback_refuses_non_pdf_bytes(): void
    {
        Storage::fake('local')->put('invalid.pdf', 'wrong file');
        config(['historical-pcr.pdfinfo' => 'missing-pdfinfo-tool']);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('valid PDF');
        (new PlanningPdfPages)->content(new TargetDocument(['path' => 'invalid.pdf']));
    }
}
