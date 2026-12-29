<?php

namespace App\Http\Controllers;

use App\Services\SystemSwitches;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class SystemSwitchController extends Controller
{
    public function update(Request $request, SystemSwitches $switches, string $kind, string $code): RedirectResponse
    {
        abort_unless($request->user()->isSystemAdministrator(), 403);
        $data = $request->validate(['on' => ['required', 'boolean']]);

        return redirect()->back(fallback: route('dashboard'))->withFragment('switches')->with('status', $switches->turn($kind, $code, (bool) $data['on']));
    }
}
