<?php

namespace App\Providers;

use App\Jobs\EmailStoredNotification;
use App\Models\EvaluationCycle;
use App\Models\SecondaryOfficeAppointment;
use App\Notifications\TargetConflictNotification;
use Illuminate\Notifications\Events\NotificationSent;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        foreach ([\App\Models\Office::class, \App\Models\PositionTitle::class] as $model) {
            $invalidate = function ($record) {
                app(\App\Services\ReferenceData::class)->clear();
                // Other requests can rebuild while a write transaction is open.
                // Invalidate again only after that transaction commits.
                if ($record->getConnection()->transactionLevel() > 0) {
                    $record->getConnection()->afterCommit(fn () => app(\App\Services\ReferenceData::class)->clear());
                }
            };
            $model::saved($invalidate);
            $model::deleted($invalidate);
        }
        Event::listen(NotificationSent::class, function ($event) {
            if ($event->channel !== 'database' || ! config('spms.email_notifications') || $event->notification instanceof TargetConflictNotification) {
                return;
            }
            // Database delivery succeeds independently of optional email delivery.
            try {
                EmailStoredNotification::dispatch($event->notification->id)->onConnection('database')->afterCommit();
            } catch (\Throwable $exception) {
                Log::warning('Email notification could not be queued; dashboard notification is available.', ['notification_id' => $event->notification->id]);
            }
        });
        // One live query for the shared header. Keep the count available even
        // when no period is open. Nothing is shared between requests.
        View::composer(['dashboard', 'layouts.navigation', 'components.account-menu', 'components.period-reference'], function ($view) {
            $request = request();
            $user = $request->user();
            $key = 'workspace.header.'.$user?->id.'.'.$user?->office_id;
            if (!$request->attributes->has($key)) {
                $period = EvaluationCycle::where('status', EvaluationCycle::STATUS_OPEN)
                    ->latest('opened_at')->latest('id')->limit(1);
                $header = DB::query()->fromSub(DB::query()->selectRaw('1 as marker'), 'workspace')
                    ->leftJoinSub($period, 'period', fn ($join) => $join->where('workspace.marker', 1))
                    ->select('period.*');
                $primary = $request->attributes->get('primary_office_user');
                if ($user) {
                    $header->selectSub($user->unreadNotifications()->getQuery()->reorder()->selectRaw('count(*)'), 'unread');
                    if (! $primary) {
                        $secondary = $user->secondaryOfficeAppointment()->getQuery()
                            ->join('offices', 'offices.id', '=', 'secondary_office_appointments.office_id')
                            ->join('roles', 'roles.id', '=', 'secondary_office_appointments.role_id')
                            ->where('offices.is_active', true)->where('offices.id', '!=', (int) $user->office_id)
                            ->whereIn('roles.name', SecondaryOfficeAppointment::ROLES)
                            ->select('offices.name as office', 'roles.name as role')->limit(1);
                        $header->leftJoinSub($secondary, 'appointment', fn ($join) => $join->where('workspace.marker', 1))
                            ->addSelect('appointment.office as secondary_name', 'appointment.role as secondary_role');
                    }
                }
                $data = $header->first();
                $request->attributes->set($key, [
                    'unreadCount' => (int) ($data->unread ?? 0),
                    'officeMode' => $primary ? 'Secondary' : (isset($data->secondary_name) ? 'Primary' : null),
                    'switchOffice' => $primary ? $primary->office?->name : ($data->secondary_name ?? null),
                    'switchRole' => $primary ? $primary->roles->pluck('name')->join(', ') : ($data->secondary_role ?? null),
                    'currentPeriod' => $data->id ? (new EvaluationCycle)->newFromBuilder((array) $data) : null,
                ]);
            }
            $view->with($request->attributes->get($key));
        });
        // Pagination in API-rendered screens should still support opening a new browser tab.
        Paginator::currentPathResolver(function () {
            return request()->routeIs('api.*')
                ? url(preg_replace('#^api/#', '', request()->path()))
                : request()->url();
        });
    }
}
