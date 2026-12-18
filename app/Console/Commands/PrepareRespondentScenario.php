<?php

namespace App\Console\Commands;

use App\Services\RespondentTestingScenario;
use Illuminate\Console\Command;

class PrepareRespondentScenario extends Command
{
    protected $signature = 'spms:prepare-respondent-scenario {source : Sample planning PDF} {approval : Simulated test approval PDF} {--sample-approvals : Confirm these are simulated testing approvals} {--survey : Use the isolated Railway survey SQLite installation}';

    protected $description = 'Prepare linked office commitments and six personal IPCR drafts using explicitly simulated test approvals.';

    public function handle(RespondentTestingScenario $scenario): int
    {
        $survey = $this->option('survey') && config('database.default') === 'sqlite'
            && config('database.connections.sqlite.database') === '/data/survey.sqlite';
        if ((! app()->environment(['local', 'testing']) && ! $survey) || ! $this->option('sample-approvals')) {
            $this->error('Use a local/test installation or the isolated survey database, and explicitly confirm --sample-approvals.');

            return self::FAILURE;
        }
        $pdfs = [];
        foreach (['source', 'approval'] as $argument) {
            $path = realpath($this->argument($argument));
            if (! $path || ! is_file($path) || filesize($path) > 20 * 1024 * 1024) {
                $this->error('Supply two existing sample PDFs under 20 MB.');

                return self::FAILURE;
            }
            $pdf = file_get_contents($path);
            if (! str_starts_with($pdf, '%PDF-')) {
                $this->error('Both sample documents must be PDFs.');

                return self::FAILURE;
            }
            $pdfs[] = $pdf;
        }
        $root = $scenario->prepare(...$pdfs);
        $this->info('Sample scenario ready: 1 planning document, 5 approved organizational commitments and 6 personal IPCR drafts.');
        $this->line('Root OPCR #'.$root->id.'. All recorded approvals are explicitly simulated testing fixtures.');

        return self::SUCCESS;
    }
}
