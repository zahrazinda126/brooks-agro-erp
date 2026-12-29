<?php

namespace App\Http\Controllers\Operations;

use App\Http\Controllers\Controller;
use App\Http\Controllers\InventoryController;
use App\Models\AuditLog;
use App\Models\InventoryItem;
use App\Models\InventoryMovement;
use App\Models\User;
use App\Services\CommunicationService;
use App\Services\InventoryStock;
use App\Services\NewLitter;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * New litter: the Production Manager orders, Finance approves and buys, the store receives and sends
 * it to a house, and the attendant (or a farm task) records it laid.
 */
class LitterOrderController extends Controller
{
    private static function has(User $user, string ...$codes): bool
    {
        return $user->roles->pluck('code')->push($user->role?->code)->intersect($codes)->isNotEmpty();
    }

    public static function mayView(User $user): bool
    {
        return $user->isSuperuser() || self::has($user, 'production-manager', 'finance-manager', 'store-keeper', 'inventory-officer', 'ceo', 'director', ...User::PA_ROLES);
    }

    /** The person's rights in the store that keeps new litter. The store does this step, not the manager who ordered. */
    private static function store(User $user): array
    {
        $rights = ($user->isSuperuser() || self::has($user, 'store-keeper', 'inventory-officer')) && $user->canDo('inventory', 'create') ? InventoryController::storesFor($user)->firstWhere('id', NewLitter::storeId())?->access : null;

        return ['receive' => (bool) ($rights['can_receive'] ?? false), 'issue' => (bool) ($rights['can_issue'] ?? false)];
    }

    public function index(Request $request): View
    {
        $user = $request->user();
        abort_unless(self::mayView($user), 403);
        $store = self::store($user);

        return view('operations.litter.new', [
            'orders' => NewLitter::orders(), 'houses' => NewLitter::houses(), 'inStore' => NewLitter::inStore(), 'types' => NewLitter::TYPES,
            'houseChoices' => DB::table('poultry_houses')->where('is_active', true)->get(['id', 'house_number'])->sortBy('house_number', SORT_NATURAL),
            'mayOrder' => self::has($user, 'production-manager'), 'mayApprove' => InventoryController::isFinanceApprover($user),
            'mayBuy' => $user->canDo('transactions', 'create'), 'mayReceive' => $store['receive'], 'mayIssue' => $store['issue'],
        ]);
    }

    public function place(Request $request, CommunicationService $messages): RedirectResponse
    {
        abort_unless(self::has($request->user(), 'production-manager'), 403);
        $data = $request->validate([
            'litter_type' => ['required', Rule::in(array_keys(NewLitter::TYPES))],
            'bags' => ['required', 'integer', 'min:1', 'max:100000'],
            'needed_on' => ['nullable', 'date', 'after_or_equal:today'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);
        $id = DB::table('litter_orders')->insertGetId($data + ['status' => 'waiting', 'ordered_by' => $request->user()->id, 'created_at' => now(), 'updated_at' => now()]);
        $what = $data['bags'].' bags of '.strtolower(NewLitter::TYPES[$data['litter_type']][1]);
        AuditLog::record('litter_order', null, NewLitter::number($id).": {$what} ordered.", null, ['id' => $id] + $data, 'production');
        $messages->toRole('finance-manager', 'New litter to approve: '.NewLitter::number($id), "{$request->user()->displayName()} ordered {$what}.".(! empty($data['needed_on']) ? ' Needed on '.$data['needed_on'].'.' : ''),
            $request->user()->id, route('litter.new', [], false));

        return redirect()->route('litter.new')->with('status', NewLitter::number($id).' sent to Finance to approve.');
    }

    public function decide(Request $request, CommunicationService $messages, int $order): RedirectResponse
    {
        $user = $request->user();
        abort_unless(InventoryController::isFinanceApprover($user), 403);
        $data = $request->validate(['decision' => ['required', Rule::in(['approved', 'rejected'])], 'decision_note' => ['nullable', 'required_if:decision,rejected', 'string', 'max:1000']],
            ['decision_note.required_if' => 'Say why the order is refused.']);
        $row = DB::transaction(function () use ($order, $data, $user) {
            $row = $this->locked($order, ['waiting']);
            abort_if((int) $row->ordered_by === $user->id, 403, 'Someone else must approve your own order.');
            DB::table('litter_orders')->where('id', $order)->update(['status' => $data['decision'], 'decided_by' => $user->id, 'decided_at' => now(), 'decision_note' => $data['decision_note'] ?? null, 'updated_at' => now()]);
            AuditLog::record('litter_order_'.$data['decision'], null, NewLitter::number($order).' '.($data['decision'] === 'approved' ? 'approved.' : 'refused.'), ['status' => 'waiting'], ['id' => $order] + $data, 'finance');

            return $row;
        });
        $done = $data['decision'] === 'approved' ? 'approved' : 'refused';
        $messages->toUser((int) $row->ordered_by, 'New litter order '.NewLitter::number($order).' '.$done, "{$user->displayName()} {$done} your order for {$row->bags} bags.".(! empty($data['decision_note']) ? ' '.$data['decision_note'] : ''),
            'workflow', $user->id, route('litter.new', [], false));

        return redirect()->route('litter.new')->with('status', NewLitter::number($order).' '.$done.'.');
    }

    /** Until something is bought. */
    public function cancel(Request $request, int $order): RedirectResponse
    {
        abort_unless(self::has($request->user(), 'production-manager'), 403);
        DB::transaction(function () use ($order) {
            $row = $this->locked($order, ['waiting', 'approved']);
            if (NewLitter::leftToBuy($row) < $row->bags) throw ValidationException::withMessages(['order' => 'Finance already bought bags for this order, so it cannot be cancelled.']);
            DB::table('litter_orders')->where('id', $order)->update(['status' => 'cancelled', 'updated_at' => now()]);
            AuditLog::record('litter_order_cancelled', null, NewLitter::number($order).' cancelled.', ['status' => $row->status], ['id' => $order, 'status' => 'cancelled'], 'production');
        });

        return redirect()->route('litter.new')->with('status', NewLitter::number($order).' cancelled.');
    }

    /** The store sends bags to a house: an ordinary store issue. */
    public function send(Request $request): RedirectResponse
    {
        $user = $request->user();
        abort_unless(self::store($user)['issue'], 403);
        $data = $request->validate([
            'litter_type' => ['required', Rule::in(array_keys(NewLitter::TYPES))],
            'poultry_house_id' => ['required', Rule::exists('poultry_houses', 'id')->where('is_active', true)],
            'bags' => ['required', 'integer', 'min:1', 'max:100000'],
            'sent_on' => ['required', 'date', 'before_or_equal:today'],
        ], ['poultry_house_id.required' => 'Choose the house the bags went to.']);
        $house = DB::table('poultry_houses')->where('id', $data['poultry_house_id'])->value('house_number');
        DB::transaction(function () use ($data, $user, $house) {
            $item = InventoryItem::where('code', NewLitter::TYPES[$data['litter_type']][0])->lockForUpdate()->first();
            $left = $item ? InventoryStock::itemBalance($item->id) : 0;
            if ($data['bags'] > $left) throw ValidationException::withMessages(['bags' => 'Only '.\App\Support\MixedFeedStock::kg($left).' bags of '.strtolower(NewLitter::TYPES[$data['litter_type']][1]).' are in the store.']);
            $movement = InventoryMovement::create(['inventory_item_id' => $item->id, 'inventory_store_id' => $item->inventory_store_id, 'poultry_house_id' => $data['poultry_house_id'], 'movement_date' => $data['sent_on'],
                'movement_type' => 'issued', 'receipt_status' => 'confirmed', 'location' => $item->default_location, 'quantity' => $data['bags'], 'supplier_or_recipient' => $house, 'recorded_by' => $user->id]);
            AuditLog::record('inventory_movement', $movement, "Issued {$data['bags']} bags of {$item->name} to {$house}.", null, $data, 'inventory');
        });

        return redirect()->route('litter.new')->with('status', "{$data['bags']} bags sent to {$house}.");
    }

    private function locked(int $order, array $statuses): object
    {
        $row = DB::table('litter_orders')->where('id', $order)->lockForUpdate()->first();
        abort_unless($row, 404);
        if (! in_array($row->status, $statuses, true)) throw ValidationException::withMessages(['order' => 'This order has already changed. Look at it again.']);

        return $row;
    }
}
