<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;
use App\Services\TargetDeadlines;
use App\Models\EvaluationCycle;
use Database\Seeders\EvaluationCycleSeeder;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('spms:prepare-periods {--set-current : Make July-December 2026 the current open period}', function (): int {
    (new EvaluationCycleSeeder)->run((bool) $this->option('set-current'));

    $this->info('Evaluation periods for 2025-2028 are ready.');
    $this->table(['Period', 'Status'], EvaluationCycle::whereBetween('year', [2025, 2028])
        ->orderBy('year')->orderBy('semester')->get()
        ->map(fn (EvaluationCycle $cycle) => [$cycle->label, $cycle->isOpen() ? 'Current / Open' : 'Closed'])
        ->all());

    return self::SUCCESS;
})->purpose('Add the eight half-year periods without replacing existing records.');

Artisan::command('spms:send-deadline-reminders {--days=7}', function (): int {
    $days = filter_var($this->option('days'), FILTER_VALIDATE_INT);
    if ($days === false || $days < 0) {
        $this->error('Use a non-negative number of days.');

        return self::FAILURE;
    }

    $sent = app(TargetDeadlines::class)->send($days);
    $this->info($sent.' deadline reminder notification(s) sent.');

    return self::SUCCESS;
})->purpose('Remind users about targets due soon that still need submission for approval.');

Schedule::command('spms:send-deadline-reminders')->timezone(TargetDeadlines::TIMEZONE)->dailyAt('08:00')->withoutOverlapping(30);

Artisan::command('spms:send-pcr-reminders {--dry-run : Count pending reminders without delivering notifications}', function (): int {
    $service = app(\App\Services\PcrReminders::class);
    $counts = $service->send((bool) $this->option('dry-run'));
    $this->info('Pending tasks: '.$counts['pending'].'; in-app reminders: '.$counts['database'].'; emails: '.$counts['mail'].'; failed deliveries: '.$counts['failed'].'.');
    if (! $service->emailAvailable()) $this->warn('Real email delivery is disabled or the mailer is log/array. Configure SMTP and SPMS_PCR_EMAIL_REMINDERS for outgoing email.');
    return $counts['failed'] ? self::FAILURE : self::SUCCESS;
})->purpose('Remind responsible heads and personnel about missing PCRs and pending submissions, once per day per channel.');

Schedule::command('spms:send-pcr-reminders')->dailyAt(config('spms.pcr.reminder_time', '08:00'))->withoutOverlapping(30);
