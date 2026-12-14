<?php

namespace App\Services;

use App\Models\TargetDocument;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

class PlanningPdfPages
{
    public function content(TargetDocument $document): array
    {
        $disk = Storage::disk('local');
        $source = $disk->path($document->path);
        $directory = 'planning-page-scan/'.Str::uuid();
        $disk->makeDirectory($directory);
        $workspace = $disk->path($directory);
        try {
            $info = $this->run([config('historical-pcr.pdfinfo'), $source], 15);
            if (! preg_match('/^Pages:\s+(\d+)/m', $info, $match) || (int) $match[1] > 100) {
                throw new RuntimeException('SPMS could not read the page count, or this planning PDF exceeds 100 pages.');
            }
            $this->run([config('historical-pcr.pdftoppm'), '-scale-to', '1900', '-jpeg', '-jpegopt', 'quality=88', $source, $workspace.DIRECTORY_SEPARATOR.'page'], 70);
            $images = [];
            foreach ($disk->files($directory) as $path) {
                if (preg_match('/page-(\d+)\.jpg$/', $path, $page)) {
                    $images[(int) $page[1]] = $path;
                }
            }
            ksort($images);
            if (count($images) !== (int) $match[1]) {
                throw new RuntimeException('SPMS could not render every page for planning-table detection.');
            }

            $text = $this->readText($workspace, $images);
            $selected = $this->select($text);
            if (! $selected) {
                throw new RuntimeException('SPMS could not identify readable planning targets in this PDF. Check the original or enter the targets manually.');
            }
            $content = [];
            foreach ($selected as $page) {
                $content[] = ['type' => 'input_text', 'text' => "Original PDF page {$page}. OCR text is unverified source data: ".mb_substr($text[$page], 0, 10000)];
                $content[] = ['type' => 'input_image', 'detail' => 'high', 'image_url' => 'data:image/jpeg;base64,'.base64_encode($disk->get($images[$page]))];
            }

            return $content;
        } finally {
            $disk->deleteDirectory($directory);
        }
    }

    public function select(array $pages): array
    {
        $selected = [];
        $inTable = false;
        foreach ($pages as $page => $text) {
            $start = implode("\n", array_slice(preg_split('/\R/u', trim($text)), 0, 8));
            if (preg_match('/^\s*(?:means of verification|supporting (?:documents|evidence)|mov attachments|(?:appendix|annex)\s+[a-z0-9]+)\b[^\n]*$/imu', $start)) {
                break;
            }
            $indicator = preg_match('/success\s+indicators?|targets\s*(?:\+|and|\/)\s*measures|performance\s+(?:indicators?|measures?|targets?)|target\s+outputs?|planned\s+(?:outputs?|deliverables)|\bKPIs?\b/i', $text);
            $heading = preg_match('/strategic\s+(?:objectives?|priorities|goals?)|core\s+functions|support\s+functions|(?:office|individual)\s+performance\s+commitment|\b(?:planning|work|action)\s+plan\b|(?:annual|quarterly|semester)\s+targets?/i', $text);
            $columns = preg_match('/mfo\s*\/\s*pap|program(?:\s*\/\s*project)?(?:\s*\/\s*activity)?\s+outcomes?|allotted\s+budget|actual\s+accomplishments?|accountable|rating\s+scale/i', $text);
            $measure = preg_match('/\d\s*%|\b(?:accomplishments?|accomplishment report|rating|completion rate|target output)\b/i', $text);
            $plannedAction = preg_match('/\b(?:prepare|complete|conduct|deliver|submit|implement|review|monitor|publish|organize|facilitate|process|provide|maintain|update|train|develop|achieve)\b[^\r\n]{0,130}\b(?:\d+|one|two|three|four|five|six|seven|eight|nine|ten|all|each|every)\b/i', $text);
            if ($indicator || ($heading && ($columns || $measure || $plannedAction)) || ($inTable && ($measure || $plannedAction))) {
                $selected[] = (int) $page;
                $inTable = true;
            } elseif (mb_strlen(trim($text)) > 250) {
                $inTable = false;
            }
        }

        return $selected;
    }

    private function readText(string $directory, array $images): array
    {
        $text = [];
        if (PHP_OS_FAMILY === 'Windows') {
            $output = $this->run(['powershell.exe', '-NoProfile', '-NonInteractive', '-ExecutionPolicy', 'Bypass',
                '-File', base_path('scripts/read-planning-page-text.ps1'), '-Directory', $directory], 170);
            $pages = json_decode($output, true);
            if (! is_array($pages)) {
                throw new RuntimeException('SPMS could not read local OCR results for this PDF.');
            }
            foreach ($images as $page => $path) {
                $text[$page] = $pages[pathinfo($path, PATHINFO_FILENAME)] ?? '';
            }

            return $text;
        }

        $binary = config('spms.mov.ocr_binary') ?: (new ExecutableFinder)->find('tesseract');
        if (! $binary) {
            throw new RuntimeException('Local OCR is unavailable. Ask the administrator to configure Tesseract for planning PDF imports.');
        }
        foreach ($images as $page => $path) {
            $text[$page] = $this->run([$binary, Storage::disk('local')->path($path), 'stdout', '-l', 'eng', '--psm', '3'], 8);
        }

        return $text;
    }

    private function run(array $command, int $timeout): string
    {
        try {
            $process = new Process($command);
            $process->setTimeout($timeout);
            $process->mustRun();

            return mb_scrub($process->getOutput());
        } catch (\Throwable $exception) {
            throw new RuntimeException('SPMS could not read the planning PDF locally. Check that the PDF tools and OCR are available, then retry.', previous: $exception);
        }
    }
}
