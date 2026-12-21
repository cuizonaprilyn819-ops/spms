<?php

namespace App\Http\Controllers;

use App\Models\SecondaryOfficeAppointment;
use Illuminate\Http\Request;

class OfficeAppointmentController extends Controller
{
    public function update(Request $request)
    {
        $data = $request->validate(['secondary' => ['required', 'boolean']]);
        if ($data['secondary']) {
            $primary = $request->attributes->get('primary_office_user', $request->user());
            $appointment = $primary->secondaryOfficeAppointment()->with(['office', 'role'])->first();
            abort_unless($appointment?->office?->is_active
                && (int) $primary->office_id !== (int) $appointment->office_id
                && in_array($appointment->role?->name, SecondaryOfficeAppointment::ROLES, true), 403);
            $request->session()->put('use_secondary_office', [$appointment->office_id, $appointment->role_id]);
        } else {
            $request->session()->forget('use_secondary_office');
        }
        $request->session()->regenerateToken();

        return redirect()->route('dashboard')->with('office_switched', true);
    }
}
