<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\Department;
use App\Models\Module;
use App\Models\Role;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
 | The System Administrator's on/off switches.
 |
 |   Role        off: accounts holding it cannot sign in, and open sessions end.
 |   Department  off: accounts posted to it cannot sign in; a farm department's pages close too.
 |   Module      off: its pages close for everyone and leave the menus.
 |
 | Nothing is deleted; switching back on restores everything as it was. The System
 | Administrator can always sign in, and Users, Settings and the audit trail never close.
 |
 | Registered as a scoped singleton, so the list is read once per request.
 */
class SystemSwitches
{
    /** code => [name, page addresses, addresses left open, permission keys] */
    private const MODULES = [
        'finance' => ['Finance', ['finance', 'finance/*', 'department/weekly-budget*', 'production/finance-draft-budget*'], ['finance/administration/audit'],
            ['finance', 'data-entry', 'expenses', 'payments', 'transactions', 'journal-entries', 'chart-of-accounts', 'general-ledger', 'cash-book', 'bank-book', 'bank-reconcile', 'receivables', 'payables', 'assets', 'budget', 'money-in', 'money-out', 'the-books', 'statements', 'trial-balance', 'profit-loss', 'balance-sheet', 'cash-flow', 'finance-periods', 'finance-accounts', 'payment-methods', 'document-numbering', 'tax-settings', 'budget-settings', 'finance-imports', 'suppliers', 'purchases', 'purchase-orders']],
        'payroll' => ['Payroll', ['payroll*', 'my-salary-balance*'], [], ['payroll']],
        'sales' => ['Sales & customers', ['sales*', 'customer-accounts/*', 'owner/customers*'], [], ['sales', 'customers', 'invoices', 'receipts', 'returns', 'customer-ledger']],
        'hr' => ['Human Resources', ['hr', 'hr/*', 'poultry/performance*'], ['hr/fleet*', 'hr/vehicles*'],
            ['hr', 'staff', 'attendance', 'leave', 'overtime', 'contracts', 'welfare', 'employee-medical', 'discipline', 'training', 'staff-performance', 'my-performance', 'loans', 'advances']],
        'fleet' => ['Fleet & vehicles', ['hr/fleet*', 'hr/vehicles*'], [], ['fleet']],
        'visitors' => ['Visitors', ['visitors*'], [], ['visitors']],
        'inventory' => ['Inventory & stores', ['inventory*'], [], ['inventory', 'stores', 'goods-received', 'goods-issued', 'stock-transfers', 'stock-adjustments', 'reorder-levels']],
        'feed' => ['Feed stock & mixing', ['operations/feed-*', 'poultry/feed-types*'], [], ['feedmill', 'feed-received', 'feed-types']],
        'animal-health' => ['Animal health', ['monitor/health*', 'monitor/sick-bay*', 'vaccination-*', 'poultry/health*', 'poultry/assess*'], [],
            ['veterinary', 'health', 'medications', 'vaccination', 'vaccination-due', 'mortality-assess']],
        'construction' => ['Construction', ['construction*'], [], []],
        'farm-tasks' => ['Farm tasks', ['farm-tasks*', 'my-tasks*'], [], []],
        'farm-registers' => ['Farm registers', ['farm-registers*'], [], []],
        'approvals' => ['Approvals', ['approvals*'], [], ['approvals']],
        'messages' => ['Messages', ['messages*', 'executive/messages*'], [], ['messages', 'notifications']],
        'reports' => ['Reports', ['report-centre*', 'finance/reports*', 'operations/reports*', 'hr/reports*', 'poultry/report*', 'executive/reports*'], [],
            ['reports', 'analytics', 'kpi-dashboards', 'scheduled-reports', 'trial-balance', 'profit-loss', 'balance-sheet', 'cash-flow', 'statements']],
    ];

    /** Farm departments that have pages of their own: permission keys closed with them. */
    private const FARM = [
        'poultry' => ['poultry', 'flocks', 'batches', 'breeds', 'egg-entry', 'egg-inventory', 'bird-consumption', 'feed-consumption', 'mortality-entry', 'biosecurity', 'hatchery', 'assign-tasks', 'pen-cleaning', 'litter-removal'],
        'goats' => ['goats', 'breeding', 'milk-record'],
        'rabbits' => ['rabbits', 'kindling-record'],
        'dogs' => ['dogs', 'dog-care'],
        'garden' => ['garden'],
    ];

    private const POULTRY_PAGES = ['poultry', 'poultry/*', 'monitor/health/poultry-deaths*', 'litter*'];

    /** Shared with other departments: everyone's daily work screen, and staff performance. */
    private const POULTRY_OPEN = ['poultry/today', 'poultry/performance*', 'poultry/feed-types*'];

    private ?array $off = null;

    /** @return array{modules: list<string>, farm: list<string>} codes switched off */
    private function off(): array
    {
        return $this->off ??= [
            'modules' => DB::table('switched_off_areas')->pluck('code')->intersect(array_keys(self::MODULES))->values()->all(),
            'farm' => Department::whereIn('code', array_keys(self::FARM))->where('is_active', false)->pluck('code')->all(),
        ];
    }

    /** Permission keys nobody holds while their area is off. */
    public function closedKeys(): array
    {
        $keys = [];
        foreach ($this->off()['modules'] as $code) $keys = [...$keys, ...self::MODULES[$code][3]];
        foreach ($this->off()['farm'] as $code) $keys = [...$keys, ...self::FARM[$code]];

        return array_values(array_unique($keys));
    }

    public function closedFarmUnits(): array
    {
        return $this->off()['farm'];
    }

    /** @return list<array{name: string, closed: list<string>, open: list<string>}> */
    public function closedPages(): array
    {
        $areas = array_map(fn ($code) => ['name' => self::MODULES[$code][0], 'closed' => self::MODULES[$code][1], 'open' => self::MODULES[$code][2]], $this->off()['modules']);
        foreach ($this->off()['farm'] as $code) {
            $areas[] = [
                'name' => Str::headline($code),
                'closed' => ["farm-units/$code", "operations/units/$code", "operations/units/$code/*", "operations/livestock/$code", "operations/livestock/$code/*", ...($code === 'poultry' ? self::POULTRY_PAGES : [])],
                'open' => $code === 'poultry' ? self::POULTRY_OPEN : [],
            ];
        }

        return $areas;
    }

    /** Name of the switched-off area this request belongs to, or null when the page is open. */
    public function closedArea(Request $request): ?string
    {
        foreach ($this->closedPages() as $area) {
            if ($request->is(...$area['closed']) && ! ($area['open'] && $request->is(...$area['open']))) return $area['name'];
        }
        // Shared pages told which farm unit to work on, e.g. a register entry for goats.
        $unit = $request->input('unit');

        return is_string($unit) && in_array($unit, $this->off()['farm'], true) ? Str::headline($unit) : null;
    }

    /** Why this account may not sign in, or null when it may. */
    public function refusal(User $user): ?string
    {
        if ($user->isSystemAdministrator()) return null;

        $role = $user->roles->concat([$user->role])->filter()->first(fn (Role $role) => ! $role->is_active);
        if ($role) return "The {$role->name} role is switched off. Contact the System Administrator.";
        if ($user->department && ! $user->department->is_active) return "The {$user->department->name} department is switched off. Contact the System Administrator.";

        return null;
    }

    /** @return Collection<string, array{title: string, note: string, rows: Collection}> */
    public function board(): Collection
    {
        $people = User::with(['role', 'roles'])->where('is_active', true)->get()->reject->isSystemAdministrator();
        $offModules = $this->off()['modules'];

        return collect([
            'role' => ['title' => 'Roles', 'note' => 'Accounts with a switched-off role cannot sign in, and open sessions end.',
                'rows' => Role::orderBy('rank')->orderBy('name')->get()->map(fn (Role $role) => [
                    'code' => $role->code, 'name' => $role->name, 'on' => $role->is_active, 'locked' => $this->isLocked('role', $role->code),
                    'people' => $people->filter(fn (User $user) => in_array($role->id, $user->roleIds(), true))->count()])],
            'department' => ['title' => 'Departments', 'note' => 'Its staff cannot sign in. Poultry, Goats, Rabbits, Dogs and Garden pages close too.',
                'rows' => Department::where('level', 'department')->orderBy('name')->get()->map(fn (Department $department) => [
                    'code' => $department->code, 'name' => $department->name, 'on' => $department->is_active, 'locked' => $this->isLocked('department', $department->code),
                    'people' => $people->where('department_id', $department->id)->count()])],
            'module' => ['title' => 'Modules', 'note' => 'Its pages close for everyone and leave the menus.',
                'rows' => collect(self::MODULES)->map(fn ($module, $code) => [
                    'code' => $code, 'name' => $module[0], 'on' => ! in_array($code, $offModules, true), 'locked' => false, 'people' => null])->values()],
        ]);
    }

    /** The administrator's own role and the company-wide department stay on. */
    private function isLocked(string $kind, string $code): bool
    {
        return match ($kind) {
            'role' => $code === 'system-admin' || (bool) Role::where('code', $code)->value('is_superuser'),
            'department' => $code === 'all',
            default => false,
        };
    }

    /** Turn one switch and record it. Returns the sentence shown to the administrator. */
    public function turn(string $kind, string $code, bool $on): string
    {
        $subject = match ($kind) {
            'role' => Role::where('code', $code)->firstOrFail(),
            'department' => Department::where('level', 'department')->where('code', $code)->firstOrFail(),
            default => null,
        };
        abort_if($kind === 'module' && ! isset(self::MODULES[$code]), 404);
        abort_if(! $on && $this->isLocked($kind, $code), 422, 'This one always stays on.');

        $name = $subject?->name ?? self::MODULES[$code][0];
        $was = $subject ? $subject->is_active : ! in_array($code, $this->off()['modules'], true);
        $state = $on ? 'on' : 'off';
        if ($was === $on) return "$name is already $state.";

        DB::transaction(function () use ($kind, $code, $on, $subject, $name, $was, $state) {
            if ($subject) {
                $subject->update(['is_active' => $on]);
            } elseif ($on) {
                DB::table('switched_off_areas')->where('code', $code)->delete();
            } else {
                DB::table('switched_off_areas')->insertOrIgnore(['code' => $code, 'switched_off_by' => auth()->id(), 'created_at' => now()]);
            }
            AuditLog::record('system_switch', $subject, Str::ucfirst($kind)." \"$name\" switched $state.", ['on' => $was], ['on' => $on]);
        });
        $this->off = null;

        return "$name is switched $state.";
    }
}
