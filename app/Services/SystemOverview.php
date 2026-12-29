<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\Employee;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** The System Administrator's dashboard: is the system up, secure and in use? */
class SystemOverview
{
    /** Audit events shown as security events, with plain labels. */
    public const SECURITY_EVENTS = [
        'login_failed' => 'Wrong password',
        'login_blocked' => 'Refused sign-in',
        'account_locked' => 'Account locked',
        'account_disabled' => 'Account disabled',
        'password_reset' => 'Password reset',
        'role_permissions_updated' => 'Permissions changed',
        'system_switch' => 'Switch changed',
        'setting_updated' => 'Settings changed',
    ];

    private const REFUSED = ['login_failed', 'login_blocked', 'account_locked'];

    public function build(): array
    {
        $users = User::with(['role', 'roles'])->orderBy('name')->get();
        $active = $users->where('is_active', true);
        $attention = $this->needingAttention($users);
        $refused = AuditLog::whereIn('event', self::REFUSED)->where('created_at', '>=', now()->subDay())->count();
        $signedIn = config('session.driver') === 'database'
            ? DB::table(config('session.table', 'sessions'))->whereNotNull('user_id')->where('last_activity', '>=', now()->subMinutes(30)->timestamp)->distinct()->count('user_id')
            : null;
        $withoutLogin = Employee::where('status', 'active')->whereDoesntHave('user')->count();
        $changes = AuditLog::whereDate('created_at', today())->whereNotIn('event', ['login', 'logout', ...self::REFUSED])->count();
        $emailOn = ! in_array(config('mail.default'), ['log', 'array', null], true);

        return [
            'cards' => [
                ['label' => 'Database', 'value' => 'Online', 'note' => match (DB::getDriverName()) { 'pgsql' => 'PostgreSQL', 'mysql', 'mariadb' => 'MySQL', default => 'SQLite (this computer only)' }, 'tone' => 'ok'],
                ['label' => 'Refused sign-ins · 24 h', 'value' => number_format($refused), 'note' => $refused ? 'Wrong password, locked or disabled' : 'None in the last day', 'tone' => $refused >= 10 ? 'danger' : ($refused ? 'warn' : 'ok')],
                ['label' => 'Signed in now', 'value' => $signedIn === null ? 'Not tracked' : number_format($signedIn), 'note' => $signedIn === null ? 'Sessions are not kept in the database' : 'Active in the last 30 minutes', 'tone' => 'info'],
                ['label' => 'Active accounts', 'value' => number_format($active->count()), 'note' => 'of '.number_format($users->count()).' accounts', 'tone' => 'info'],
                ['label' => 'Accounts needing attention', 'value' => number_format($attention->count()), 'note' => 'Locked, unused or temporary password', 'tone' => $attention->isEmpty() ? 'ok' : 'warn'],
                ['label' => 'Staff without a login', 'value' => number_format($withoutLogin), 'note' => 'Active workers on the HR list', 'tone' => 'info'],
                ['label' => 'Changes recorded today', 'value' => number_format($changes), 'note' => 'Saved in the audit trail', 'tone' => 'ok'],
                ['label' => 'Email messages', 'value' => $emailOn ? 'On' : 'Not set up', 'note' => $emailOn ? 'Messages are also sent by email' : 'Messages stay inside the app', 'tone' => $emailOn ? 'ok' : 'warn'],
            ],
            'attention' => $attention,
            'security' => AuditLog::whereIn('event', array_keys(self::SECURITY_EVENTS))->latest('created_at')->latest('id')->limit(6)->get(),
            'activity' => AuditLog::with('user.role')->latest('created_at')->latest('id')->limit(8)->get(),
            'use' => $this->signInsPerDay(14),
            'roles' => $active->groupBy(fn (User $user) => $user->role?->name ?? $user->roles->first()?->name ?? 'No role')
                ->map->count()->sortDesc(),
        ];
    }

    /** Active accounts someone should look at, with the reason. */
    private function needingAttention(Collection $users): Collection
    {
        return $users->where('is_active', true)->map(function (User $user) {
            $reason = match (true) {
                $user->isLocked() => 'Locked after wrong passwords',
                ! $user->last_login_at => 'Never signed in',
                (bool) $user->must_change_password => 'Still on a temporary password',
                default => null,
            };

            return $reason ? ['user' => $user, 'reason' => $reason] : null;
        })->filter()->values();
    }

    /** @return Collection<int, array{label: string, count: int}> */
    private function signInsPerDay(int $days): Collection
    {
        $from = today()->subDays($days - 1);
        $counts = AuditLog::where('event', 'login')->where('created_at', '>=', $from)->pluck('created_at')
            ->countBy(fn ($at) => \Illuminate\Support\Carbon::parse($at)->toDateString());

        return collect(range(0, $days - 1))->map(fn (int $i) => [
            'label' => $from->copy()->addDays($i)->format('j M'),
            'count' => (int) ($counts[$from->copy()->addDays($i)->toDateString()] ?? 0),
        ]);
    }
}
