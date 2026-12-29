<?php

namespace App\Http\Controllers;

use App\Services\SystemSettings;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class SystemSettingsController extends Controller
{
    public function identity(Request $request, SystemSettings $settings): RedirectResponse
    {
        abort_unless($request->user()->isSystemAdministrator(), 403);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:80'],
            'phone' => ['nullable', 'string', 'max:40', 'regex:/^[0-9+()\/, -]+$/'],
            'address' => ['nullable', 'string', 'max:160'],
            'email' => ['nullable', 'email', 'max:160'],
            'reason' => ['required', 'string', 'max:255'],
        ], ['phone.regex' => 'Use only digits, spaces and + in the telephone number.']);

        $values = [];
        foreach (array_keys(SystemSettings::IDENTITY) as $field) $values["farm.$field"] = isset($data[$field]) ? trim($data[$field]) : null;

        return $this->done('identity', $settings->save($values, 'farm', 'string', $data['reason']));
    }

    public function configuration(Request $request, SystemSettings $settings): RedirectResponse
    {
        abort_unless($request->user()->isSystemAdministrator(), 403);
        $rules = ['reason' => ['required', 'string', 'max:255']];
        $names = [];
        foreach (SystemSettings::EDITABLE as $key => [$label, , $lowest, $highest]) {
            $field = str_replace('.', '_', $key);
            $rules[$field] = ['required', 'integer', "between:$lowest,$highest"];
            $names[$field] = strtolower($label);
        }
        $data = $request->validate($rules, [], $names);

        $values = [];
        foreach (array_keys(SystemSettings::EDITABLE) as $key) $values[$key] = (int) $data[str_replace('.', '_', $key)];

        return $this->done('configuration', $settings->save($values, 'security', 'int', $data['reason']));
    }

    private function done(string $tab, int $changed): RedirectResponse
    {
        return redirect()->route('executive.index', ['screen' => 'settings', 'tab' => $tab])
            ->with('status', $changed ? 'Saved. The change is in the audit trail.' : 'Nothing was changed.');
    }
}
