<?php

namespace App\Http\Controllers\HR;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreEmployeeRequest;
use App\Http\Requests\UpdateEmployeeRequest;
use App\Models\AuditLog;
use App\Models\Department;
use App\Models\Employee;
use App\Models\EmployeeRecord;
use App\Models\Role;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

/*
 | The staff register.
 |
 | An employee here is a person on the farm's payroll. Whether they can
 | sign in is a separate question, handled by EmployeeAccountController —
 | most casual workers never get a login at all.
 */
class EmployeeController extends Controller
{
    public function index(Request $request): View
    {
        $query = Employee::with(['department', 'user'])
            ->orderBy('last_name')
            ->orderBy('first_name');

        if ($term = trim((string) $request->query('q'))) {
            $query->where(function ($q) use ($term) {
                $q->whereLike('first_name', "%{$term}%")
                  ->orWhereLike('last_name', "%{$term}%")
                  ->orWhereLike('staff_no', "%{$term}%")
                  ->orWhereLike('phone', "%{$term}%");
            });
        }

        if ($dept = $request->query('department')) {
            $query->where('department_id', $dept);
        }

        // Filter by kind of worker — permanent, casual, intern and so on.
        if ($type = $request->query('type')) {
            $query->where('employment_type', $type);
        }
        $hiredFrom = $request->query('from');
        $hiredTo = $request->query('to');
        if ($hiredFrom) $query->whereDate('hire_date', '>=', $hiredFrom);
        if ($hiredTo) $query->whereDate('hire_date', '<=', $hiredTo);

        // Default to active staff. Leavers are still here, just not shown.
        $status = $request->query('status', 'active');

        // Removed workers stay findable: they are in the Left list, marked "Removed".
        if (in_array($status, ['terminated', 'all'], true)) $query->withTrashed();
        if ($status !== 'all') {
            $query->where('status', $status);
        }

        return view('hr.index', [
            'employees'   => $query->paginate(25)->withQueryString(),
            'departments' => Department::where('level', 'department')
                                ->where('is_active', true)
                                ->orderBy('name')->get(),
            'filters'     => [
                'q'          => $request->query('q'),
                'department' => $dept,
                'status'     => $status,
                'type'       => $type,
                'from'       => $hiredFrom,
                'to'         => $hiredTo,
            ],
            'counts'      => [
                'active'     => Employee::where('status', 'active')->count(),
                'suspended'  => Employee::where('status', 'suspended')->count(),
                'terminated' => Employee::withTrashed()->where('status', 'terminated')->count(),
            ],
        ]);
    }

    public function create(): View
    {
        return view('hr.create', [
            'departments' => $this->departments(),
            'roles'       => $this->roles(),
            'rooms'       => TemporaryWorkerController::rooms(),
            // Shown as a guide; a blank number is allocated on save.
            'nextStaffNo' => $this->nextStaffNo(),
        ]);
    }

    public function store(StoreEmployeeRequest $request): RedirectResponse
    {
        $data = $request->validated();
        unset($data['national_id_photo']);
        $roomId = $data['staff_hostel_room_id'] ?? null;
        unset($data['staff_hostel_room_id']);

        $data['staff_no'] = ($data['staff_no'] ?? null) ?: $this->nextStaffNo();
        $data['created_by'] = $request->user()->id;
        if (($data['employment_type'] ?? null) === 'temporary') {
            $data['on_payroll'] = false;
            $data['base_salary'] = 0;
            $data['pay_frequency'] = 'daily';
            $data['payment_method'] = null;
        }

        $employee = DB::transaction(function () use ($data, $roomId, $request) {
            $employee = Employee::create($data);
            if ($roomId && $employee->employment_type === 'temporary') {
                $room = DB::table('staff_hostel_rooms')->where('id', $roomId)->where('is_active', true)->lockForUpdate()->first();
                abort_if(!$room || $room->condition === 'unavailable', 422, 'Choose an available room for this temporary worker.');
                $occupied = DB::table('staff_accommodation_allocations')->where('staff_hostel_room_id', $room->id)->whereNull('checked_out_on')->count();
                abort_if($occupied >= $room->bed_spaces, 422, 'That room has no free bed space.');
                DB::table('staff_accommodation_allocations')->insert([
                    'staff_hostel_room_id' => $room->id, 'employee_id' => $employee->id,
                    'checked_in_on' => $employee->hire_date ?: today()->toDateString(),
                    'expected_checkout_on' => $employee->expected_end_date,
                    'recorded_by' => $request->user()->id, 'created_at' => now(), 'updated_at' => now(),
                ]);
            }
            return $employee;
        });
        $this->saveNationalIdPhoto($request, $employee);

        AuditLog::record(
            'created', $employee,
            "Registered {$employee->fullName()} ({$employee->staff_no}).",
            null, $employee->only(['staff_no', 'first_name', 'last_name', 'department_id']),
            'hr'
        );

        return redirect()
            ->route('employees.issue', ['employee' => $employee, 'new' => 1])
            ->with('status', "{$employee->fullName()} has been added to the register.");
    }

    /** Open the employee's national ID picture (private file, HR access only). */
    public function nationalIdPhoto(Employee $employee): \Symfony\Component\HttpFoundation\StreamedResponse
    {
        abort_unless(\App\Support\Uploads::exists($employee->national_id_photo, 'local'), 404, 'No ID picture has been uploaded.');

        return \App\Support\Uploads::response($employee->national_id_photo, 'local');
    }

    /** Store an uploaded ID picture privately, replacing any earlier one. */
    private function saveNationalIdPhoto(Request $request, Employee $employee): void
    {
        if (! $request->hasFile('national_id_photo')) return;
        $old = $employee->national_id_photo;
        $path = \App\Support\Uploads::store($request->file('national_id_photo'), 'employee-ids', 'local');
        $employee->forceFill(['national_id_photo' => $path])->save();
        if ($old && $old !== $path) \Illuminate\Support\Facades\Storage::disk(\App\Support\Uploads::disk('local'))->delete($old);
        AuditLog::record('national_id_photo_uploaded', $employee, ($old ? 'Replaced' : 'Uploaded')." the national ID picture for {$employee->fullName()}.", null, null, 'hr');
    }

    public function show(Request $request, Employee $employee): View
    {
        $employee->load(['department', 'role', 'user.role']);

        // Only the kinds of record this viewer may open. Attendance is a daily entry, so it is a single line, not a list.
        $kinds = EmployeeRecordController::screensFor($request->user());
        $records = fn (array $types) => EmployeeRecord::where('employee_id', $employee->id)->whereIn('type', $types)->latest('recorded_on')->latest('id');

        return view('hr.show', [
            'employee' => $employee,
            'removedLogin' => $employee->trashed() && User::onlyTrashed()->where('employee_id', $employee->id)->exists(),
            'recordKinds' => $kinds,
            'room' => WorkerIssueController::room($employee->id),
            'given' => WorkerIssueController::given($employee->id),
            'addKinds' => $employee->status === 'active' ? EmployeeRecordController::screensFor($request->user(), 'create') : [],
            'records' => $records(array_keys(array_diff_key($kinds, ['attendance' => 1])))->limit(8)->get(),
            'lastAttendance' => isset($kinds['attendance']) ? $records(['attendance'])->attended()->first() : null,
        ]);
    }

    public function edit(Employee $employee): View
    {
        return view('hr.edit', [
            'employee'    => $employee,
            'departments' => $this->departments(),
            'roles'       => $this->roles($employee->role_id),
        ]);
    }

    public function update(UpdateEmployeeRequest $request, Employee $employee): RedirectResponse
    {
        $data = $request->validated();
        unset($data['national_id_photo']);
        $before = $employee->only(array_keys($data));

        // Suspending someone, or marking them as having left, also switches off their login.
        $actor = $request->user();
        $account = $data['status'] !== 'active' ? $employee->user : null;
        if ($account?->is_active) {
            if ($account->id === $actor->id) {
                return back()->withInput()->withErrors(['status' => 'You cannot suspend yourself or mark yourself as left: it would disable your own login.']);
            }
            if (! $actor->isSuperuser() && $account->effectiveRank() <= $actor->effectiveRank()) {
                return back()->withInput()->withErrors(['status' => 'This would disable a login at or above your own level. Ask someone more senior to change this status.']);
            }
        }

        $leaving = $data['status'] === 'terminated' && $employee->status !== 'terminated';
        if ($leaving && empty($data['end_date'])) $data['end_date'] = today()->toDateString();

        $loginDisabled = DB::transaction(function () use ($employee, $data) {
            $employee->update($data);

            return $data['status'] !== 'active' && $employee->disableLogin('worker marked as '.($data['status'] === 'suspended' ? 'suspended' : 'left').'.');
        });
        $this->saveNationalIdPhoto($request, $employee);

        AuditLog::record(
            'updated', $employee,
            "Updated {$employee->fullName()}.",
            $before, $employee->only(array_keys($data)),
            'hr'
        );

        // Someone who has just left: settle their room and items before moving on.
        $toSettle = $leaving && (WorkerIssueController::room($employee->id) || WorkerIssueController::given($employee->id)->isNotEmpty());

        return redirect()
            ->route($toSettle ? 'employees.leaving' : 'employees.show', $employee)
            ->with('status', match (true) {
                $loginDisabled => 'Changes saved. Their login has been disabled.',
                $data['status'] === 'active' && ($before['status'] ?? null) !== 'active' && $employee->user && ! $employee->user->is_active
                    => 'Changes saved. Their login is still disabled: use Enable login if they should sign in again.',
                default => 'Changes saved.',
            });
    }

    public function destroy(Request $request, Employee $employee): RedirectResponse
    {
        self::assertMayRemove($request->user(), $employee);
        $data = WorkerLeavingController::validated($request, $employee);
        $account = $employee->user;

        DB::transaction(function () use ($employee, $account, $data) {
            if ($account) {
                $account->forceFill(['is_active' => false, 'failed_login_attempts' => 0, 'locked_until' => null])->save();
                $account->delete();
            }
            $employee->update(['status' => 'terminated', 'end_date' => $data['left_on'] ?? $employee->end_date ?? today()]);
            WorkerLeavingController::settle($employee, $data['returned'] ?? [], 'Worker removed');
            $employee->delete();
        });

        AuditLog::record('worker_removed', $employee, "Removed {$employee->fullName()} ({$employee->staff_no}) and disabled their login.", null, ['login_disabled' => (bool) $account], 'hr');

        return redirect()->route('employees.index')->with('status', "{$employee->fullName()} removed. Their records are kept in the Left list.".WorkerLeavingController::stillWith($employee));
    }

    /** Undo a removal. The login comes back switched off, so HR decides whether they may sign in again. */
    public function restore(Request $request, Employee $employee): RedirectResponse
    {
        abort_unless($employee->trashed(), 422, 'This worker has not been removed.');
        $account = $employee->user()->withTrashed()->latest('deleted_at')->first();
        self::assertMayRemove($request->user(), $employee, $account);

        DB::transaction(function () use ($employee, $account) {
            $employee->restore();
            $employee->update(['status' => 'active', 'end_date' => null]);
            if ($account?->trashed()) {
                $account->forceFill(['is_active' => false])->save();
                $account->restore();
            }
        });
        AuditLog::record('worker_restored', $employee, "Brought back {$employee->fullName()} ({$employee->staff_no}).", null, ['login_restored_disabled' => (bool) $account], 'hr');

        return redirect()->route('employees.show', $employee)->with('status', "{$employee->first_name} is back on the register.".($account ? ' Their login is still off: use Enable login if they should sign in.' : ''));
    }

    /** Removing or bringing back needs the delete right, and only reaches people below the person doing it. */
    public static function assertMayRemove(User $actor, Employee $employee, ?User $account = null): void
    {
        abort_unless($actor->canDo('hr', 'delete'), 403);
        $account ??= $employee->user;
        abort_if($account?->id === $actor->id, 403, 'You cannot remove your own worker record or login.');
        $targetRank = $account?->effectiveRank() ?? ($employee->role?->rank ?? 999);
        abort_if($targetRank <= $actor->effectiveRank(), 403, 'You cannot remove or bring back a worker at or above your own access level.');
    }

    /* ---------------------------------------------------------------- */

    private function departments()
    {
        return Department::where('level', 'department')
            ->where('is_active', true)
            ->orderBy('name')
            ->get();
    }

    /** Roles in use, plus the one already held so saving the form never drops a switched-off role. */
    private function roles(?int $held = null)
    {
        return Role::where(fn ($q) => $q->where('is_active', true)->orWhere('id', $held))->orderBy('rank')->orderBy('name')->get();
    }

    /** One BAF series for all staff, including previously deleted records. */
    private function nextStaffNo(): string
    {
        $highest = Employee::withTrashed()->where('staff_no', 'like', 'BAF %')->pluck('staff_no')
            ->filter(fn ($number) => preg_match('/^BAF [0-9]+$/', $number))
            ->map(fn ($number) => (int) substr($number, 4))->max() ?? 0;

        return sprintf('BAF %03d', $highest + 1);
    }
}
