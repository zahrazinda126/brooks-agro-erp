<?php

namespace App\Http\Controllers\Operations;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\User;
use App\Services\CommunicationService;
use App\Services\LitterStock;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * Poultry litter: what each house gave, what was sold, what the farm used and what is left.
 * Sales records the bags the farm uses and someone else confirms they arrived: the agronomist or the
 * Production Manager for a garden, the Production Manager for any other place.
 */
class LitterController extends Controller
{
    public const STATUSES = ['waiting' => 'Waiting to be confirmed', 'confirmed' => 'Confirmed', 'returned' => 'Sent back', 'cancelled' => 'Cancelled'];

    private static function codes(User $user): Collection
    {
        return $user->roles->pluck('code')->push($user->role?->code)->filter();
    }

    public static function mayRecord(User $user): bool
    {
        return self::codes($user)->intersect(['sales-manager', 'cashier'])->isNotEmpty() && $user->canDo('sales', 'create');
    }

    public static function mayView(User $user): bool
    {
        return $user->isSuperuser() || self::mayRecord($user)
            || self::codes($user)->intersect(['production-manager', 'agronomist', 'ceo', 'director', 'finance-manager', ...User::PA_ROLES])->isNotEmpty();
    }

    /** Never the person who recorded it. */
    public static function mayConfirm(User $user, object $use): bool
    {
        if ((int) $use->recorded_by === $user->id) return false;
        $codes = self::codes($user);

        return $codes->contains('production-manager') || ($use->garden_location_id && $codes->contains('agronomist'));
    }

    public function index(Request $request): View
    {
        $user = $request->user();
        abort_unless(self::mayView($user), 403);
        $data = $request->validate(['from' => ['nullable', 'date'], 'to' => ['nullable', 'date']]);
        $from = \Illuminate\Support\Carbon::parse($data['from'] ?? now()->startOfMonth())->toDateString();
        $to = \Illuminate\Support\Carbon::parse($data['to'] ?? now())->toDateString();
        if ($from > $to) [$from, $to] = [$to, $from];

        // Unfinished ones always show, whatever the dates.
        $uses = DB::table('litter_farm_uses as u')->leftJoin('users as r', 'r.id', '=', 'u.recorded_by')->leftJoin('users as d', 'd.id', '=', 'u.decided_by')
            ->where(fn ($q) => $q->whereIn('u.status', ['waiting', 'returned'])
                ->orWhere(fn ($q) => $q->whereDate('u.used_on', '>=', $from)->whereDate('u.used_on', '<=', $to)))
            ->orderByRaw("case u.status when 'returned' then 0 when 'waiting' then 1 else 2 end")->orderByDesc('u.used_on')->orderByDesc('u.id')
            ->limit(300)->get(['u.*', 'r.name as recorder', 'd.name as decider']);

        return view('operations.litter.index', [
            'from' => $from, 'to' => $to, 'balance' => LitterStock::balance(), 'totals' => LitterStock::totals($from, $to),
            'houses' => LitterStock::byHouse($from, $to), 'uses' => $uses,
            'gardens' => DB::table('garden_locations')->where('is_active', true)->orderBy('name')->get(['id', 'name']),
            'mayRecord' => self::mayRecord($user), 'mayAssign' => self::codes($user)->contains('production-manager'),
        ]);
    }

    public function store(Request $request, CommunicationService $messages): RedirectResponse
    {
        abort_unless(self::mayRecord($request->user()), 403);
        $data = $this->validated($request);
        DB::transaction(function () use ($data, $request) {
            $this->checkStock($data['bags']);
            $id = DB::table('litter_farm_uses')->insertGetId($data + ['status' => 'waiting', 'recorded_by' => $request->user()->id, 'created_at' => now(), 'updated_at' => now()]);
            AuditLog::record('litter_farm_use', null, "{$data['bags']} bags of litter used at {$data['place']}.", null, ['id' => $id] + $data, 'sales');
        });
        $this->askToConfirm($messages, $data, $request->user());

        return redirect()->route('litter.index')->with('status', "{$data['bags']} bags for {$data['place']} saved. It now waits to be confirmed.");
    }

    /** Sales corrects a record that was sent back. */
    public function update(Request $request, CommunicationService $messages, int $use): RedirectResponse
    {
        abort_unless(self::mayRecord($request->user()), 403);
        $data = $this->validated($request);
        DB::transaction(function () use ($data, $use) {
            $old = $this->locked($use, 'returned');
            $this->checkStock($data['bags'], $old->bags);
            // decided_by stays: the person who sent it back is still part of its history.
            DB::table('litter_farm_uses')->where('id', $use)->update($data + ['status' => 'waiting', 'recorded_by' => auth()->id(), 'updated_at' => now()]);
            AuditLog::record('litter_farm_use_corrected', null, 'Litter used by the farm corrected.', (array) $old, ['id' => $use] + $data, 'sales');
        });
        $this->askToConfirm($messages, $data, $request->user());

        return redirect()->route('litter.index')->with('status', 'Corrected. It waits to be confirmed again.');
    }

    /** Only a record that was sent back can be cancelled, so bags never return to stock on one person's word. */
    public function cancel(Request $request, int $use): RedirectResponse
    {
        abort_unless(self::mayRecord($request->user()), 403);
        DB::transaction(function () use ($use) {
            $old = $this->locked($use, 'returned');
            DB::table('litter_farm_uses')->where('id', $use)->update(['status' => 'cancelled', 'updated_at' => now()]);
            AuditLog::record('litter_farm_use_cancelled', null, "{$old->bags} bags for {$old->place} cancelled and put back in stock.", (array) $old, ['id' => $use, 'status' => 'cancelled'], 'sales');
        });

        return redirect()->route('litter.index')->with('status', 'Cancelled. The bags are back in stock.');
    }

    public function decide(Request $request, CommunicationService $messages, int $use): RedirectResponse
    {
        $data = $request->validate([
            'decision' => ['required', Rule::in(['confirmed', 'returned'])],
            'decision_note' => ['nullable', 'required_if:decision,returned', 'string', 'max:1000'],
        ], ['decision_note.required_if' => 'Say what is wrong, for example how many bags arrived.']);
        $row = DB::transaction(function () use ($use, $data, $request) {
            $row = $this->locked($use, 'waiting');
            abort_unless(self::mayConfirm($request->user(), $row), 403);
            DB::table('litter_farm_uses')->where('id', $use)->update(['status' => $data['decision'], 'decided_by' => $request->user()->id, 'decided_at' => now(),
                'decision_note' => $data['decision_note'] ?? null, 'updated_at' => now()]);
            AuditLog::record('litter_farm_use_'.$data['decision'], null, "{$row->bags} bags for {$row->place}: ".self::STATUSES[$data['decision']].'.', ['status' => 'waiting'], ['id' => $use] + $data, 'production');

            return $row;
        });
        if ($data['decision'] === 'returned') {
            $messages->toUser((int) $row->recorded_by, 'Litter record sent back', "{$row->bags} bags for {$row->place} were sent back by {$request->user()->displayName()}. Reason: {$data['decision_note']} Please correct or cancel the record.",
                'workflow', $request->user()->id, route('litter.index', [], false));
        }

        return redirect()->route('litter.index')->with('status', $data['decision'] === 'confirmed' ? 'Confirmed.' : 'Sent back to Sales to correct.');
    }

    private function validated(Request $request): array
    {
        $data = $request->validate([
            'used_on' => ['required', 'date', 'before_or_equal:today'],
            'bags' => ['required', 'integer', 'min:1', 'max:100000'],
            'garden' => ['required', Rule::in([...DB::table('garden_locations')->where('is_active', true)->pluck('id')->map(fn ($id) => (string) $id), 'other'])],
            'other_place' => ['nullable', 'required_if:garden,other', 'string', 'max:160'],
            'taken_by' => ['required', 'string', 'max:160'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ], ['garden.required' => 'Choose where the bags went.', 'other_place.required_if' => 'Write where the bags went.', 'taken_by.required' => 'Write who took the bags.']);
        $garden = $data['garden'] === 'other' ? null : (int) $data['garden'];

        return ['used_on' => $data['used_on'], 'bags' => (int) $data['bags'], 'garden_location_id' => $garden,
            'place' => $garden ? DB::table('garden_locations')->where('id', $garden)->value('name') : $data['other_place'],
            'taken_by' => $data['taken_by'], 'notes' => $data['notes'] ?? null];
    }

    /** Sales locks the same product row, so a sale and a farm use cannot take the same bags. */
    private function checkStock(int $bags, int $alreadyOut = 0): void
    {
        DB::table('sale_products')->where('code', LitterStock::PRODUCT)->lockForUpdate()->first();
        $left = max(0, LitterStock::balance() + $alreadyOut);
        if ($bags > $left) {
            throw ValidationException::withMessages(['bags' => 'Only '.\App\Support\MixedFeedStock::kg($left).' bags are in stock. A collection counts once the supervisor approves it.']);
        }
    }

    private function locked(int $use, string $status): object
    {
        $row = DB::table('litter_farm_uses')->where('id', $use)->lockForUpdate()->first();
        abort_unless($row, 404);
        if ($row->status !== $status) throw ValidationException::withMessages(['litter' => 'This record has already changed. It is now: '.self::STATUSES[$row->status].'.']);

        return $row;
    }

    private function askToConfirm(CommunicationService $messages, array $data, User $sender): void
    {
        foreach ($data['garden_location_id'] ? ['agronomist', 'production-manager'] : ['production-manager'] as $role) {
            $messages->toRole($role, 'Litter to confirm: '.$data['place'], "{$sender->displayName()} recorded {$data['bags']} bags of litter for {$data['place']}, taken by {$data['taken_by']}. Please confirm they arrived.",
                $sender->id, route('litter.index', [], false));
        }
    }
}
