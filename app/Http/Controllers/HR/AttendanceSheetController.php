<?php

namespace App\Http\Controllers\HR;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Employee;
use App\Models\EmployeeRecord;
use App\Services\AttendanceRecorder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/** Everyone on one page for a day: present, late, absent, on leave or off. */
class AttendanceSheetController extends Controller
{
    /** Opened through EmployeeRecordController::index, which checks who may see attendance. */
    public function show(Request $request): View
    {
        $asked = (string) $request->query('date');
        $day = Carbon::hasFormat($asked, 'Y-m-d') && $asked <= today()->toDateString() ? $asked : today()->toDateString();
        $records = $this->records($day);
        $staff = $this->staff($day, $records);

        return view('hr.attendance.sheet', [
            'day' => Carbon::parse($day),
            'staff' => $staff,
            'records' => $records,
            'leave' => EmployeeRecord::onLeaveOn($day)->orderBy('ends_on')->get()->keyBy('employee_id'),
            'departments' => $staff->pluck('department.name')->filter()->unique()->sort()->values(),
            'counts' => $records->countBy(fn (EmployeeRecord $record) => $record->attendanceMark()),
            'mayMark' => $request->user()->canDo('attendance', 'create'),
        ]);
    }

    public function save(Request $request): RedirectResponse
    {
        abort_unless($request->user()->canDo('attendance', 'create'), 403);
        $data = $request->validate([
            'date' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'marks' => ['nullable', 'array'],
            'marks.*' => [Rule::in(array_keys(EmployeeRecord::ATTENDANCE_MARKS))],
            'was' => ['nullable', 'json'],
        ], ['date.before_or_equal' => 'Attendance cannot be marked for a day that has not come yet.']);

        $day = $data['date'];
        $was = (array) json_decode($data['was'] ?? '{}', true);
        [$old, $new] = DB::transaction(function () use ($data, $day, $was, $request) {
            $records = $this->records($day);
            $old = $new = [];
            foreach ($this->staff($day, $records) as $person) {
                $mark = $data['marks'][$person->id] ?? null;
                $current = $records->get($person->id)?->attendanceMark();
                // Only what was changed on this page, so a mark someone else saved meanwhile is not undone.
                if ($mark === null || $mark === ($was[$person->id] ?? null) || $mark === $current) {
                    continue;
                }
                AttendanceRecorder::mark($person->id, $day, $mark, $request->user()->id);
                $old[$person->staff_no] = $current ?? 'not marked';
                $new[$person->staff_no] = $mark;
            }

            return [$old, $new];
        });

        if ($new) {
            AuditLog::record('updated', null, 'Marked attendance for '.count($new).' staff for '.Carbon::parse($day)->format('j M Y').'.', $old, $new, 'attendance');
        }

        return redirect()->route('hr.records.index', ['module' => 'attendance', 'date' => $day])
            ->with('status', $new ? 'Attendance saved for '.count($new).' '.str('person')->plural(count($new)).'.' : 'Nothing was changed.');
    }

    /** One record per person: the first one, which is also the one AttendanceRecorder updates. */
    private function records(string $day): Collection
    {
        return EmployeeRecord::where('type', 'attendance')->whereDate('recorded_on', $day)->orderBy('id')->get()->unique('employee_id')->keyBy('employee_id');
    }

    /** Active staff who had started by that day, and anyone already marked for it. */
    private function staff(string $day, Collection $records): Collection
    {
        return Employee::with('department')
            ->where(fn ($people) => $people
                ->where(fn ($active) => $active->active()->where(fn ($started) => $started->whereNull('hire_date')->orWhereDate('hire_date', '<=', $day)))
                ->orWhereIn('id', $records->keys()))
            ->orderBy('first_name')->orderBy('last_name')->get();
    }
}
