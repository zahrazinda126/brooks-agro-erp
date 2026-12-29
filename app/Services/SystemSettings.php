<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\Setting;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/** What the System Administrator can see and change on the Settings page. */
class SystemSettings
{
    /** Farm details: field => label. Saved as settings "farm.name" and so on; config/farm.php holds the built-in values. */
    public const IDENTITY = ['name' => 'Farm name', 'phone' => 'Telephone', 'address' => 'Address', 'email' => 'Email'];

    /**
     * Settings the application really obeys: key => [label, explanation, lowest, highest, built-in value].
     * Add a line here only when code reads the setting.
     */
    public const EDITABLE = [
        'security.max_login_attempts' => ['Wrong passwords before an account locks', 'The account then waits before it can try again.', 3, 20, 5],
        'security.lockout_minutes' => ['Minutes a locked account waits', 'It opens again by itself after this time.', 1, 1440, 15],
        'security.password_min_length' => ['Shortest password allowed', 'Applies the next time someone chooses a password. Letters and numbers are always required.', 8, 64, 8],
        'security.password_expiry_days' => ['Days before a password must be changed', 'Counts from the next password change. 0 means never.', 0, 730, 90],
        'security.password_history' => ['Old passwords that cannot be used again', '0 means an old password may be reused.', 0, 24, 3],
    ];

    public function applyIdentity(): void
    {
        // Only a name on the page: if it cannot be read, the built-in details are used and the page still opens.
        try {
            $saved = DB::table('settings')->whereIn('key', array_map(fn ($field) => "farm.$field", array_keys(self::IDENTITY)))->pluck('value', 'key')->filter();
        } catch (\Illuminate\Database\QueryException) {
            $saved = collect();
        }
        config(['farm.saved_name' => $saved['farm.name'] ?? null]);
        foreach ($saved as $key => $value) config([$key => $value]);
    }

    /** Current value of every editable setting. */
    public function configuration(): array
    {
        return collect(self::EDITABLE)->map(fn ($rule, $key) => (int) Setting::get($key, $rule[4]))->all();
    }

    /** Settings on record that no screen reads yet, so changing them would do nothing. */
    public function notInUse(): Collection
    {
        return DB::table('settings')->whereNotIn('key', array_keys(self::EDITABLE))
            ->where('key', 'not like', 'farm.%')->where('key', '!=', 'poultry.batch_prefix')->orderBy('key')->get();
    }

    /** @param array<string, string|int|null> $values setting key => new value. Returns how many changed. */
    public function save(array $values, string $group, string $type, string $reason): int
    {
        $old = $new = [];
        DB::transaction(function () use ($values, $group, $type, $reason, &$old, &$new) {
            $before = DB::table('settings')->whereIn('key', array_keys($values))->pluck('value', 'key');
            foreach ($values as $key => $value) {
                if ((string) ($before[$key] ?? '') === (string) $value) continue;
                $old[$key] = $before[$key] ?? null;
                $new[$key] = $value;
                Setting::updateOrCreate(['key' => $key], ['value' => $value === null ? null : (string) $value, 'updated_by' => auth()->id()]
                    + ($before->has($key) ? [] : ['group' => $group, 'type' => $type, 'label' => self::IDENTITY[substr($key, 5)] ?? self::EDITABLE[$key][0] ?? null]));
            }
            if ($new) AuditLog::record('setting_updated', null, 'Settings changed: '.implode(', ', array_keys($new)).'. Reason: '.$reason, $old, $new, 'settings');
        });
        foreach (array_keys($new) as $key) Cache::forget("setting.$key");

        return count($new);
    }

    /** How the system numbers things, with the latest number given. */
    public function numbering(): array
    {
        $latest = fn (string $table, string $column, ?string $like = null) => DB::table($table)->whereNotNull($column)
            ->when($like, fn ($query) => $query->where($column, 'like', $like))->latest('id')->value($column);
        $year = now()->format('y');
        $batch = Setting::get('poultry.batch_prefix', 'B');

        return [
            ['Staff number', 'BAF + 3 digits', 'BAF 042', $latest('employees', 'staff_no', 'BAF %'), 'Given when HR adds the person. It is also their sign-in name, and is not reused when they leave.'],
            ['Poultry batch', $batch.' + 3 digits / year', "{$batch}001/$year", $latest('animal_groups', 'code'), 'Starts again at 001 each year.'],
            ['Goat, rabbit and dog groups', 'G, R or D - 3 digits / year', "G-001/$year", $latest('livestock_groups', 'group_code'), 'Each kind has its own count, starting again each year.'],
            ['Sale', 'SAL- 4 digits / year', "SAL-0001/$year", $latest('sales', 'invoice_number'), 'Starts again each year.'],
            ['Customer receipt', 'Product letters -RCT- 6 digits', 'EGG-RCT-000001', $latest('sales_payments', 'receipt_number'), 'The first letters show what was sold.'],
            ['Payroll', 'PAY- 4 digits / year', "PAY-0001/$year", $latest('payroll_runs', 'payroll_number'), 'Starts again each year.'],
            ['Stock request', 'SR + 3 digits / year', "SR001/$year", $latest('inventory_requests', 'number'), 'Starts again each year.'],
            ['Feed mixing', 'MIX- year - 4 digits', "MIX-$year-0001", $latest('feed_mixings', 'reference'), 'One count for all years.'],
        ];
    }
}
