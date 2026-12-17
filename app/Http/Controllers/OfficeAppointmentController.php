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
            $appointment = $request->user()->secondaryOfficeAppointment()->with(['office', 'role'])->first();
            abort_unless($appointment?->office?->is_active && in_array($appointment->role?->name, SecondaryOfficeAppointment::ROLES, true), 403);
            $request->session()->put('use_secondary_office', [$appointment->office_id, $appointment->role_id]);
        } else {
            $request->session()->forget('use_secondary_office');
        }
        $request->session()->regenerateToken();

        return redirect()->route('dashboard');
    }
}
