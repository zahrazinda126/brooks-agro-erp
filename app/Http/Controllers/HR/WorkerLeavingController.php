<?php

namespace App\Http\Controllers\HR;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Employee;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

/**
 * When a worker leaves: what they still have, what came back, and the bed set free. The same page opens
 * before a worker is removed (?remove=1) and for someone who has already left but still has farm items.
 */
class WorkerLeavingController extends Controller
{
    /** How an item can come back. Anything else stays listed as still with the worker. */
    public const CONDITIONS = ['Good', 'Damaged'];

    public function show(Request $request, Employee $employee): View|RedirectResponse
    {
        $removing = $request->boolean('remove') && ! $employee->trashed();
        if ($removing) {
            EmployeeController::assertMayRemove($request->user(), $employee);
        } else {
            $this->authorizeHr($request);
            if ($employee->status !== 'terminated') return redirect()->route('employees.show', $employee);
        }

        $room = WorkerIssueController::room($employee->id);

        return view('hr.leaving', [
            'employee' => $employee, 'removing' => $removing, 'room' => $room, 'given' => WorkerIssueController::given($employee->id),
            // Someone long gone who brings an item back later: their last day is already known.
            'askLastDay' => $removing || $room || ! $employee->end_date,
            'lastDay' => ($employee->end_date && $employee->end_date->lte(today()) ? $employee->end_date : today())->toDateString(),
        ]);
    }

    public function store(Request $request, Employee $employee): RedirectResponse
    {
        $this->authorizeHr($request);
        abort_unless($employee->status === 'terminated', 422, 'This worker has not left.');
        $data = self::validated($request, $employee);

        DB::transaction(function () use ($employee, $data) {
            if (! empty($data['left_on'])) $employee->forceFill(['end_date' => $data['left_on']])->save();
            self::settle($employee, $data['returned'] ?? [], 'Worker left');
        });

        return redirect()->route('employees.show', $employee)->with('status', 'Saved.'.self::stillWith($employee));
    }

    public static function validated(Request $request, Employee $employee): array
    {
        return $request->validate([
            'left_on' => array_filter(['nullable', 'date', 'before_or_equal:today', $employee->hire_date ? 'after_or_equal:'.$employee->hire_date->toDateString() : null]),
            'returned' => ['nullable', 'array'],
            'returned.*' => ['nullable', 'in:'.implode(',', self::CONDITIONS)],
        ], ['left_on.before_or_equal' => 'The last day cannot be after today.', 'left_on.after_or_equal' => 'The last day cannot be before they were hired.']);
    }

    /** Free the bed and mark the items that came back. $returned is item id => condition. */
    public static function settle(Employee $employee, array $returned, string $reason): void
    {
        $lastDay = $employee->end_date && $employee->end_date->lte(today()) ? $employee->end_date : today();
        $room = WorkerIssueController::room($employee->id);
        if ($room) {
            DB::table('staff_accommodation_allocations')->where('employee_id', $employee->id)->whereNull('checked_out_on')->update([
                'checked_out_on' => $lastDay->max(Carbon::parse($room->checked_in_on))->toDateString(), 'checkout_reason' => $reason, 'updated_at' => now(),
            ]);
        }
        $back = [];
        foreach (WorkerIssueController::given($employee->id) as $item) {
            if (empty($returned[$item->id])) continue;
            DB::table('staff_accommodation_items')->where('id', $item->id)->update(['returned_on' => today()->toDateString(), 'condition_on_return' => $returned[$item->id], 'updated_at' => now()]);
            $back[] = [$item->item_name, (float) $item->quantity, $returned[$item->id]];
        }
        if ($room || $back) {
            AuditLog::record('worker_room_and_items_settled', $employee, "Room and items settled for {$employee->fullName()}.", null, ['room_id' => $room->room_id ?? null, 'returned' => $back], 'hr');
        }
    }

    /** A closing sentence naming what has not come back, or nothing. */
    public static function stillWith(Employee $employee): string
    {
        $items = WorkerIssueController::given($employee->id);

        return $items->isEmpty() ? '' : ' Not returned yet: '.$items->groupBy('item_name')->map(fn ($rows, $name) => (float) $rows->sum('quantity').' '.$name)->join(', ').'.';
    }

    private function authorizeHr(Request $request): void
    {
        abort_unless($request->user()->canDo('hr', 'create') || $request->user()->canDo('hr', 'edit'), 403);
    }
}
