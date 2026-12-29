<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Collection;

class User extends Authenticatable
{
    use HasFactory, Notifiable, SoftDeletes;

    /** Every login linked to a staff record signs in with that staff number (the admin account has none). */
    protected static function booted(): void
    {
        static::saving(function (User $user) {
            if (! $user->employee_id) return;
            $staffNo = Employee::withTrashed()->whereKey($user->employee_id)->value('staff_no');
            if ($staffNo) $user->username = $staffNo;
        });
    }

    protected $fillable = [
        'username', 'name', 'email', 'password',
        'employee_id', 'role_id', 'department_id',
        'is_active', 'must_change_password',
    ];

    protected $hidden = [
        'password', 'remember_token',
        'two_factor_secret', 'two_factor_recovery_codes',
    ];

    protected function casts(): array
    {
        return [
            'password'             => 'hashed',
            'is_active'            => 'boolean',
            'must_change_password' => 'boolean',
            'last_login_at'        => 'datetime',
            'password_changed_at'  => 'datetime',
            'password_expires_at'  => 'datetime',
            'locked_until'         => 'datetime',
        ];
    }

    /* Primary posting — what shows on a badge. */
    public function role(): BelongsTo
    {
        return $this->belongsTo(Role::class);
    }

    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class);
    }

    /* The full set — what permissions are computed from. */
    public function roles(): BelongsToMany
    {
        return $this->belongsToMany(Role::class)
            ->withPivot(['is_primary', 'assigned_by'])
            ->withTimestamps();
    }

    public function departments(): BelongsToMany
    {
        return $this->belongsToMany(Department::class)
            ->withPivot(['is_primary', 'assigned_by'])
            ->withTimestamps();
    }

    /**
     * After the primary role or department changes, drop the one it replaced so it stops granting access.
     * Additional roles and departments are kept unless $dropAdditional is set.
     */
    public function dropReplacedAccess(?int $oldRoleId, ?int $oldDepartmentId, bool $dropAdditional = false): void
    {
        foreach ([[$this->roles(), 'role_id', $oldRoleId], [$this->departments(), 'department_id', $oldDepartmentId]] as [$relation, $column, $oldId]) {
            $relation->newPivotStatement()->where('user_id', $this->id)
                ->when($this->$column, fn ($query, $current) => $query->where($column, '!=', $current))
                ->when(! $dropAdditional, fn ($query) => $query->where(fn ($old) => $old->where('is_primary', true)->orWhere($column, $oldId)))
                ->delete();
        }
        $this->unsetRelation('role')->unsetRelation('department')->unsetRelation('roles')->unsetRelation('departments');
        $this->abilityCache = null;
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function isLocked(): bool
    {
        return $this->locked_until !== null && $this->locked_until->isFuture();
    }

    public function passwordHasExpired(): bool
    {
        return $this->password_expires_at !== null
            && $this->password_expires_at->isPast();
    }

    public function isSuperuser(): bool
    {
        return $this->roles->contains('is_superuser', true)
            || (bool) ($this->role?->is_superuser);
    }

    /** Seniority is the most senior role held — lower rank is more senior. */
    public function effectiveRank(): int
    {
        $ranks = $this->roles->pluck('rank')->filter()->all();

        if ($this->role?->rank) {
            $ranks[] = $this->role->rank;
        }

        return $ranks ? (int) min($ranks) : 999;
    }

    private ?array $abilityCache = null;

    /**
     * The union of every grant from every role held and every department
     * posted to. A worker in both Rabbits and Goats sees Kindling Record
     * and Milk Record; a worker in Poultry alone sees neither.
     */
    public function abilities(): array
    {
        if ($this->abilityCache !== null) {
            return $this->abilityCache;
        }

        $abilities = [];

        if ($this->isSuperuser()) {
            foreach (Module::where('is_active', true)->pluck('key') as $key) {
                $abilities[$key] = [
                    'view' => true, 'create' => true, 'edit' => true,
                    'delete' => true, 'approve' => true,
                ];
            }

            return $this->abilityCache = array_diff_key($abilities, array_flip(app(\App\Services\SystemSwitches::class)->closedKeys()));
        }

        $merge = function (Collection $rows) use (&$abilities) {
            foreach ($rows as $row) {
                $current = $abilities[$row->key] ?? [
                    'view' => false, 'create' => false, 'edit' => false,
                    'delete' => false, 'approve' => false,
                ];

                $abilities[$row->key] = [
                    'view'    => $current['view']    || $row->can_view,
                    'create'  => $current['create']  || $row->can_create,
                    'edit'    => $current['edit']    || $row->can_edit,
                    'delete'  => $current['delete']  || $row->can_delete,
                    'approve' => $current['approve'] || $row->can_approve,
                ];
            }
        };

        $roleIds = $this->roleIds();
        $deptIds = $this->departmentIds();

        if ($roleIds) {
            $merge(
                Module::query()
                    ->join('module_role', 'modules.id', '=', 'module_role.module_id')
                    ->whereIn('module_role.role_id', $roleIds)
                    ->where('modules.is_active', true)
                    ->select('modules.key', 'module_role.can_view', 'module_role.can_create',
                             'module_role.can_edit', 'module_role.can_delete', 'module_role.can_approve')
                    ->get()
            );
        }

        if ($deptIds) {
            $merge(
                Module::query()
                    ->join('department_module', 'modules.id', '=', 'department_module.module_id')
                    ->whereIn('department_module.department_id', $deptIds)
                    ->where('modules.is_active', true)
                    ->select('modules.key', 'department_module.can_view', 'department_module.can_create',
                             'department_module.can_edit', 'department_module.can_delete',
                             'department_module.can_approve')
                    ->get()
            );
        }

        return $this->abilityCache = array_diff_key($abilities, array_flip(app(\App\Services\SystemSwitches::class)->closedKeys()));
    }

    public function roleIds(): array
    {
        $ids = $this->roles->pluck('id')->all();

        if ($this->role_id) {
            $ids[] = $this->role_id;
        }

        return array_values(array_unique($ids));
    }

    public function departmentIds(): array
    {
        $ids = $this->departments->pluck('id')->all();

        if ($this->department_id) {
            $ids[] = $this->department_id;
        }

        return array_values(array_unique($ids));
    }

    /** Direct postings plus the operating units beneath those postings. */
    public function operationalDepartmentIds(): array
    {
        $direct = $this->departmentIds();
        if ($direct === []) return [];

        $children = Department::whereIn('parent_id', $direct)->pluck('id')->all();

        return array_values(array_unique(array_merge($direct, $children)));
    }

    public function isProductionUser(): bool
    {
        return $this->roles->pluck('code')->push($this->role?->code)->contains('production-manager')
            || $this->departments->pluck('code')->push($this->department?->code)
                ->intersect(['production', 'div-production'])->isNotEmpty();
    }

    public function canAccess(string $moduleKey): bool
    {
        return (bool) ($this->abilities()[$moduleKey]['view'] ?? false);
    }

    /** Personal Assistants may read every report needed for Director briefings. */
    /** The PA: the role is "pa" (original) or "personal-assistant". */
    public const PA_ROLES = ['pa', 'personal-assistant'];

    /** Farm workers who only record their own work (My Work): casual workers and poultry attendants. */
    public const DATA_ENTRY_ROLES = ['casual-worker', 'poultry-attendant'];

    public function isPersonalAssistant(): bool
    {
        return $this->roles->pluck('code')->push($this->role?->code)->intersect(self::PA_ROLES)->isNotEmpty();
    }

    /** Looks after accounts, access and settings, and has the administrator's dashboard and menu. */
    public function isSystemAdministrator(): bool
    {
        return $this->roles->pluck('code')->push($this->role?->code)->contains('system-admin');
    }

    public function canViewAllReports(): bool
    {
        $codes = $this->roles->pluck('code')->push($this->role?->code)->filter();

        return $this->canAccess('reports')
            || $codes->intersect(['personal-assistant', 'pa'])->isNotEmpty();
    }

    /**
     * The Production Manager sees only what relates to production: no financial, HR or
     * sales reports, even though the role holds the general "reports" permission.
     * Anyone who also holds a management, finance, HR or sales role is not limited.
     */
    public function seesOnlyProductionReports(): bool
    {
        $codes = $this->roles->pluck('code')->push($this->role?->code)->filter();

        return $codes->contains('production-manager')
            && ! $this->isSuperuser()
            && $codes->intersect(['system-admin', 'ceo', 'director', 'personal-assistant', 'pa',
                'finance-manager', 'hr-manager', 'sales-manager'])->isEmpty();
    }

    public function canDo(string $moduleKey, string $action): bool
    {
        // The company owners may maintain junior worker records and logins.
        // Seniority checks in the HR controllers still prevent self-management
        // or changing another account at or above the owner's own rank.
        if ($moduleKey === 'hr' && in_array($action, ['edit', 'delete'], true)) {
            $codes = $this->roles->pluck('code')->push($this->role?->code)->filter();
            if ($codes->contains(fn ($code) => in_array($code, ['ceo', 'director'], true))) {
                return true;
            }
        }

        return (bool) ($this->abilities()[$moduleKey][$action] ?? false);
    }

    /** Casual workers are restricted to the farm units HR explicitly posts them to. */
    public function assignedFarmUnits(): array
    {
        $codes = $this->departments->pluck('code')->all();
        if ($this->department?->code) {
            $codes[] = $this->department->code;
        }

        return array_values(array_diff(array_intersect(array_unique($codes), ['poultry', 'goats', 'rabbits', 'dogs', 'garden']),
            app(\App\Services\SystemSwitches::class)->closedFarmUnits()));
    }

    public function canAccessFarmUnit(string $unit): bool
    {
        if ($this->isDataEntryOnly()) {
            return in_array($unit, $this->assignedFarmUnits(), true);
        }

        return $this->canAccess($unit);
    }

    public function sidebarModules(): Collection
    {
        $allowed = array_keys(array_filter(
            $this->abilities(),
            fn ($a) => $a['view'] === true
        ));

        return Module::whereIn('key', $allowed)
            ->where('is_active', true)
            ->get()
            // Containers are legacy finance headings. Every role now sees
            // one consistent business-area menu instead.
            ->filter(fn (Module $module) => $module->key !== 'dashboard' && ! $module->is_container)
            // Seeded modules with no screen yet stay out of the menu until they are built.
            ->filter(fn (Module $module) => $module->isBuilt())
            // Several seeded modules open the same screen; list each screen once, under its first menu entry.
            ->sortBy(fn (Module $module) => sprintf('%03d-%05d',
                Module::navigationGroupOrder($module->navigationGroup()), $module->key === 'hr' ? 0 : $module->sort_order))
            ->unique(fn (Module $module) => $module->url())
            ->sortBy(fn (Module $module) => sprintf('%03d-%05d',
                Module::navigationGroupOrder($module->navigationGroup()), $module->key === 'hr' ? 0 : $module->sort_order))
            ->groupBy(fn (Module $module) => $module->navigationGroup());
    }

        /*
     | Where this person lands after signing in.
     |
     | A dashboard is a management tool — it summarises so that someone can
     | decide. A worker is not deciding anything; they are recording what
     | happened in their house. Sending them to a screen of totals puts a
     | step between signing in and doing the job.
     |
     | Checked by role rather than by grant, because a worker's DEPARTMENT
     | may still carry the dashboard and we do not want to strip it from
     | supervisors in the same section.
     */
    public function isDataEntryOnly(): bool
    {
        if ($this->isSuperuser()) {
            return false;
        }

        $codes = $this->roles->pluck('code')->all();

        if ($this->role?->code) {
            $codes[] = $this->role->code;
        }

        $codes = array_unique($codes);

        // Only if EVERY role they hold is a data-entry role.
        return $codes !== [] && empty(array_diff($codes, self::DATA_ENTRY_ROLES));
    }

    /** The route name this person should be sent to on sign-in. */
    public function homeRoute(): string
    {
        if ($this->isDataEntryOnly()) {
            return 'daily.index';
        }

        return $this->canAccess('dashboard') ? 'dashboard' : 'daily.index';
    }

    /** [label, tone] for the accounts list: why someone cannot sign in, or that they can. */
    public function accountStatus(): array
    {
        return match (true) {
            $this->employee && ($this->employee->trashed() || $this->employee->status === 'terminated') => ['Left the farm', 'pending'],
            $this->employee?->status === 'suspended' => ['Suspended', 'pending'],
            ! $this->is_active => ['Disabled', 'inactive'],
            (bool) app(\App\Services\SystemSwitches::class)->refusal($this) => ['Switched off', 'inactive'],
            $this->isLocked() => ['Locked', 'inactive'],
            default => ['Active', 'active'],
        };
    }

    public function displayName(): string
    {
        return $this->employee
            ? trim($this->employee->first_name . ' ' . $this->employee->last_name)
            : $this->name;
    }

    public function firstName(): string
    {
        return explode(' ', trim($this->displayName()))[0];
    }

    /** "Production Manager + 1 more" for the top bar. */
    public function roleSummary(): string
    {
        $names = $this->roles->pluck('name');

        if ($names->isEmpty()) {
            return $this->role?->name ?? 'No role';
        }

        $primary = $this->roles->firstWhere('pivot.is_primary', true) ?? $this->roles->first();
        $extra   = $names->count() - 1;

        return $extra > 0 ? "{$primary->name} + {$extra} more" : $primary->name;
    }

    public function departmentSummary(): string
    {
        $names = $this->departments->pluck('name');

        if ($names->isEmpty()) {
            return $this->department?->name ?? 'No department';
        }

        return $names->implode(', ');
    }
}
