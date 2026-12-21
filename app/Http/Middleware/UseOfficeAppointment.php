<?php

namespace App\Http\Middleware;

use App\Models\SecondaryOfficeAppointment;
use Closure;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class UseOfficeAppointment
{
    public function handle(Request $request, Closure $next)
    {
        if (! $request->session()->get('use_secondary_office') || ! ($primary = $request->user())) {
            return $next($request);
        }

        $appointment = $primary->secondaryOfficeAppointment()->with(['office', 'role'])->first();
        if (! $appointment?->office?->is_active || $request->session()->get('use_secondary_office') !== [$appointment->office_id, $appointment->role_id]
            || ! in_array($appointment->role?->name, SecondaryOfficeAppointment::ROLES, true)
            || (int) $primary->office_id === (int) $appointment->office_id) {
            $request->session()->forget('use_secondary_office');
            abort_if(! $request->isMethodSafe(), 403, 'Your office appointment changed. Reload the page.');

            return $next($request);
        }

        // Keep the original identity available to the office switcher only for this request.
        $request->attributes->set('primary_office_user', $primary);
        $actor = clone $primary;
        $actor->setAttribute('office_id', $appointment->office_id)->syncOriginalAttribute('office_id');
        $actor->setRelation('office', $appointment->office);
        $actor->setRelation('secondaryOfficeAppointment', $appointment);
        $actor->setRelation('roles', new Collection([$appointment->role]));
        $actor->setRelation('permissions', new Collection);
        Auth::guard()->setUser($actor);
        try {
            return $next($request);
        } finally {
            Auth::guard()->setUser($primary);
        }
    }
}
