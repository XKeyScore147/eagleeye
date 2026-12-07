<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Support\Audit;
use App\Support\GeneralSettings;
use Illuminate\Http\Request;
use Inertia\Inertia;

class GeneralSettingsController extends Controller
{
    public function index()
    {
        return Inertia::render('Admin/Settings/General', ['settings' => GeneralSettings::all()]);
    }

    public function save(Request $request)
    {
        $data = $request->validate([
            'registrations_open' => ['required', 'boolean'],
            'registrations_closed_message' => ['required', 'string', 'max:300'],
            'customer_notice' => ['nullable', 'string', 'max:500'],
            'support_email' => ['nullable', 'email', 'max:190'],
            'support_phone' => ['nullable', 'string', 'max:30', 'regex:/^\+?[\d\s\-]{6,20}$/'],
        ]);
        GeneralSettings::save(array_map(fn ($v) => $v ?? '', $data));
        Audit::record('settings.general_saved', null, $data);

        return back()->with('success', 'Settings saved.');
    }
}
