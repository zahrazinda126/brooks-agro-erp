<?php

namespace App\Services;

use App\Models\EmployeeRecord;
use App\Models\User;

class AttendanceRecorder
{
    private const AUTOMATIC = 'Automatically marked present';

    private const SHEET = ' on the daily sheet.';

    /**
     * A login or saved system record is evidence the employee was working
     * that day. One row per employee per day keeps repeated activity from
     * inflating attendance, while preserving manually entered attendance.
     */
    public static function markPresent(User $user, string $source): void
    {
        if (! $user->employee_id) {
            return;
        }

        if (self::recordFor($user->employee_id, now()->toDateString())) {
            return;
        }

        EmployeeRecord::create([
            'employee_id' => $user->employee_id,
            'type' => 'attendance',
            'recorded_on' => now()->toDateString(),
            'status' => 'recorded',
            'details' => self::AUTOMATIC." from {$source}.",
            'created_by' => $user->id,
        ]);
    }

    /** The person's attendance record for a day, if there is one. */
    public static function recordFor(int $employeeId, string $day): ?EmployeeRecord
    {
        return EmployeeRecord::where('employee_id', $employeeId)->where('type', 'attendance')
            ->whereDate('recorded_on', $day)->oldest('id')->first();
    }

    /** Saves a mark from the daily sheet. A note HR wrote is kept; an automatic one is replaced. */
    public static function mark(int $employeeId, string $day, string $mark, int $by): void
    {
        $record = self::recordFor($employeeId, $day);
        $note = 'Marked '.strtolower(EmployeeRecord::ATTENDANCE_MARKS[$mark]).self::SHEET;

        if (! $record) {
            EmployeeRecord::create(['employee_id' => $employeeId, 'type' => 'attendance', 'category' => $mark, 'recorded_on' => $day, 'status' => 'recorded', 'details' => $note, 'created_by' => $by]);

            return;
        }

        $ownNote = ! str_starts_with((string) $record->details, self::AUTOMATIC) && ! str_ends_with((string) $record->details, self::SHEET);
        $record->update(['category' => $mark, 'details' => $ownNote && filled($record->details) ? $record->details : $note]);
    }

    /** The note HR wrote, without the lines the system writes itself. */
    public static function note(?EmployeeRecord $record): ?string
    {
        $details = (string) $record?->details;

        return $details === '' || str_starts_with($details, self::AUTOMATIC) || str_ends_with($details, self::SHEET) ? null : $details;
    }

    /** What HR writes replaces the automatic note, or is added below an earlier note by HR. */
    public static function addNote(EmployeeRecord $record, string $details): void
    {
        $record->update(['details' => self::note($record) === null ? $details : trim($record->details."\n".$details)]);
    }
}
