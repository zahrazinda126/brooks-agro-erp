<?php

namespace App\Http\Controllers\HR;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Employee;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * The page after "Save employee": the worker's room and what they were given for it. It writes the same
 * room allocations and items as Staff Accommodation, and can be opened again from the worker's page.
 */
class WorkerIssueController extends Controller
{
    /** What a worker is usually given; anything else is typed in. */
    public const ITEMS = [
        'Bedding' => ['Bed', 'Mattress', 'Pillow', 'Pair of bedsheets', 'Blanket', 'Mosquito net'],
        'Room' => ['Room key', 'Chair', 'Table', 'Curtain', 'Basin', 'Bucket'],
    ];

    public function show(Request $request, Employee $employee): View
    {
        $this->authorizeHr($request);
        $rooms = DB::table('staff_hostel_rooms as r')->join('staff_hostels as h', 'h.id', '=', 'r.staff_hostel_id')
            ->where('r.is_active', true)->where('h.is_active', true)->where('r.condition', '!=', 'unavailable')
            ->orderBy('h.name')->get(['r.id', 'r.room_number', 'r.bed_spaces', 'h.name as hostel']);
        $taken = DB::table('staff_accommodation_allocations')->whereNull('checked_out_on')->selectRaw('staff_hostel_room_id, count(*) as people')->groupBy('staff_hostel_room_id')->pluck('people', 'staff_hostel_room_id');
        // Things that belong to the room itself, whoever sleeps there.
        $inRooms = DB::table('staff_accommodation_items')->whereNull('employee_id')->whereNotNull('staff_hostel_room_id')->whereNull('returned_on')->where('is_returnable', true)
            ->get(['staff_hostel_room_id', 'item_name', 'quantity'])->groupBy('staff_hostel_room_id')
            ->map(fn ($items) => $items->map(fn ($item) => (float) $item->quantity.' '.$item->item_name)->join(', '));

        return view('hr.issue', [
            'employee' => $employee, 'isNew' => $request->boolean('new'), 'room' => self::room($employee->id), 'given' => self::given($employee->id), 'items' => self::ITEMS,
            'rooms' => $rooms->each(fn ($room) => $room->free = $room->bed_spaces - ($taken[$room->id] ?? 0))->where('free', '>', 0)->sortBy(fn ($room) => $room->hostel.' '.$room->room_number, SORT_NATURAL)->values(),
            'inRooms' => $inRooms, 'anyRooms' => $rooms->isNotEmpty(),
        ]);
    }

    public function store(Request $request, Employee $employee): RedirectResponse
    {
        $this->authorizeHr($request);
        $names = array_merge(...array_values(self::ITEMS));
        $data = $request->validate([
            'staff_hostel_room_id' => ['nullable', 'integer', 'exists:staff_hostel_rooms,id'],
            'given_on' => ['required', 'date', 'before_or_equal:today'],
            'given' => ['nullable', 'array'], 'given.*' => ['nullable', 'integer', 'min:0', 'max:1000'],
            'other' => ['nullable', 'array', 'max:5'],
            'other.*.name' => ['nullable', 'required_with:other.*.quantity', 'string', 'max:120'],
            'other.*.quantity' => ['nullable', 'required_with:other.*.name', 'integer', 'min:1', 'max:1000'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ], ['other.*.name.required_with' => 'Write what the other item is.', 'other.*.quantity.required_with' => 'Enter how many of the other item.', 'given.*.integer' => 'Enter whole numbers for the items.']);
        $items = collect($names)->mapWithKeys(fn ($name, $key) => [$name => (int) ($data['given'][$key] ?? 0)])->filter()
            ->map(fn ($quantity, $name) => [$name, $quantity])->values()
            ->concat(collect($data['other'] ?? [])->filter(fn ($row) => ! empty($row['name']))->map(fn ($row) => [trim($row['name']), (int) $row['quantity']]));
        if ($items->isEmpty() && empty($data['staff_hostel_room_id'])) {
            throw ValidationException::withMessages(['given' => 'Choose a room or enter what was given, or press "Skip for now".']);
        }

        DB::transaction(function () use ($data, $items, $employee, $request) {
            Employee::whereKey($employee->id)->lockForUpdate()->first();
            $current = self::room($employee->id);
            $roomId = $current->room_id ?? null;
            $row = ['recorded_by' => $request->user()->id, 'created_at' => now(), 'updated_at' => now()];
            if (! empty($data['staff_hostel_room_id'])) {
                if ($current) throw ValidationException::withMessages(['staff_hostel_room_id' => $employee->first_name.' already has a room. Check them out under Staff Accommodation before giving another.']);
                $room = DB::table('staff_hostel_rooms')->where('id', $data['staff_hostel_room_id'])->lockForUpdate()->first();
                $people = DB::table('staff_accommodation_allocations')->where('staff_hostel_room_id', $room->id)->whereNull('checked_out_on')->count();
                if (! $room->is_active || $room->condition === 'unavailable' || $people >= $room->bed_spaces) throw ValidationException::withMessages(['staff_hostel_room_id' => 'That room has no free bed. Choose another.']);
                DB::table('staff_accommodation_allocations')->insert(['staff_hostel_room_id' => $room->id, 'employee_id' => $employee->id, 'checked_in_on' => $data['given_on'], 'expected_checkout_on' => $employee->expected_end_date, 'notes' => $data['notes'] ?? null] + $row);
                $roomId = $room->id;
            }
            foreach ($items as [$name, $quantity]) {
                DB::table('staff_accommodation_items')->insert(['staff_hostel_room_id' => $roomId, 'employee_id' => $employee->id, 'item_name' => $name, 'quantity' => $quantity, 'is_returnable' => true, 'issued_on' => $data['given_on'], 'notes' => $data['notes'] ?? null] + $row);
            }
            AuditLog::record('worker_items_given', $employee, "Room and items recorded for {$employee->fullName()}.", null, ['room_id' => $roomId, 'items' => $items->all(), 'given_on' => $data['given_on']], 'hr');
        });

        return redirect()->route('employees.show', $employee)->with('status', "Room and items saved for {$employee->fullName()}.");
    }

    /** The room the worker sleeps in now, or null. */
    public static function room(int $employeeId): ?object
    {
        return DB::table('staff_accommodation_allocations as a')->join('staff_hostel_rooms as r', 'r.id', '=', 'a.staff_hostel_room_id')->join('staff_hostels as h', 'h.id', '=', 'r.staff_hostel_id')
            ->where('a.employee_id', $employeeId)->whereNull('a.checked_out_on')->first(['r.id as room_id', 'r.room_number', 'h.name as hostel', 'a.checked_in_on']);
    }

    /** Things the worker still has. */
    public static function given(int $employeeId): Collection
    {
        return DB::table('staff_accommodation_items')->where('employee_id', $employeeId)->where('is_returnable', true)->whereNull('returned_on')->orderBy('issued_on')->orderBy('id')->get(['id', 'item_name', 'quantity', 'issued_on']);
    }

    private function authorizeHr(Request $request): void
    {
        abort_unless($request->user()->canDo('hr', 'create') || $request->user()->canDo('hr', 'edit'), 403);
    }
}
