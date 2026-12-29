<?php

namespace App\Http\Controllers\Operations;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\DailyManagementReportSection;
use App\Models\GardenReport;
use App\Models\User;
use App\Services\CommunicationService;
use App\Services\SystemSwitches;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * The agronomist writes a daily, monthly or quarterly garden report and sends it to the
 * Production Manager, who accepts it or returns it. An accepted daily report fills the Gardens
 * section of the Production daily report. The list also shows the garden's figures for any dates.
 */
class GardenReportController extends Controller
{
    public static function mayWrite(User $user): bool
    {
        return self::open() && self::codes($user)->contains('agronomist');
    }

    public static function mayReview(User $user): bool
    {
        return self::open() && self::codes($user)->contains('production-manager');
    }

    public static function mayRead(User $user): bool
    {
        return self::open() && ($user->isSuperuser() || self::codes($user)
            ->intersect(['agronomist', 'production-manager', 'ceo', 'director', ...User::PA_ROLES])->isNotEmpty());
    }

    public function index(Request $request): View
    {
        abort_unless(self::mayRead($request->user()), 403);
        $data = $request->validate(['from' => ['nullable', 'date'], 'to' => ['nullable', 'date'], 'type' => ['nullable', Rule::in(array_keys(GardenReport::TYPES))]]);
        $from = CarbonImmutable::parse($data['from'] ?? now()->startOfMonth())->startOfDay();
        $to = CarbonImmutable::parse($data['to'] ?? now())->startOfDay();
        if ($from->gt($to)) [$from, $to] = [$to, $from];

        // Every report covering any part of the chosen dates.
        $reports = GardenReport::with('preparer')
            ->whereDate('period_start', '<=', $to->toDateString())->whereDate('period_end', '>=', $from->toDateString())
            ->when($data['type'] ?? null, fn ($q, $type) => $q->where('period_type', $type))
            ->when(! self::mayWrite($request->user()), fn ($q) => $q->where('status', '!=', 'draft'))
            ->orderByDesc('period_start')->orderBy('period_type')->paginate(40)->withQueryString();

        return view('operations.garden-reports.index', [
            'from' => $from, 'to' => $to, 'type' => $data['type'] ?? null, 'reports' => $reports, 'figures' => $this->figures($from, $to),
            'mayWrite' => self::mayWrite($request->user()),
            'waiting' => self::mayReview($request->user()) ? GardenReport::where('status', 'submitted')->orderBy('period_start')->get() : collect(),
        ]);
    }

    public function write(Request $request): View|RedirectResponse
    {
        abort_unless(self::mayWrite($request->user()), 403);
        [$type, $start, $end] = $this->chosenPeriod($request);
        $report = $this->find($type, $start);
        if ($report && ! $report->isEditable()) {
            return redirect()->route('garden-reports.show', $report)->with('status', 'This report has already been sent.');
        }

        return view('operations.garden-reports.write', ['type' => $type, 'start' => $start, 'end' => $end, 'report' => $report,
            'figures' => $this->figures($start, $end), 'maySend' => $end->lte(today())]);
    }

    public function save(Request $request, CommunicationService $communications): RedirectResponse
    {
        $user = $request->user();
        abort_unless(self::mayWrite($user), 403);
        [$type, $start, $end] = $this->chosenPeriod($request);
        $data = $request->validate([
            'summary' => ['required', 'string', 'max:10000'], 'activities' => ['nullable', 'string', 'max:15000'],
            'challenges' => ['nullable', 'string', 'max:10000'], 'recommendations' => ['nullable', 'string', 'max:10000'],
            'action' => ['required', Rule::in(['draft', 'send'])],
        ], ['summary.required' => 'Write a short summary.']);
        $send = $data['action'] === 'send';
        unset($data['action']);
        if ($send && $end->gt(today())) {
            throw ValidationException::withMessages(['date' => 'This period ends on '.$end->format('d M Y').'. Save a draft now and send it from that day.']);
        }

        $report = $this->find($type, $start) ?? new GardenReport(['period_type' => $type, 'period_start' => $start, 'period_end' => $end]);
        abort_if($report->exists && ! $report->isEditable(), 422, 'This report has already been sent.');
        // A returned report stays "returned" while it is being corrected, so the reason stays in view.
        $report->fill($data + ['prepared_by' => $user->id, 'status' => $send ? 'submitted' : ($report->status ?? 'draft'), 'submitted_at' => $send ? now() : null])->save();

        if ($send) {
            AuditLog::record('garden_report_sent', $report, $report->title().' sent to the Production Manager.', null, ['status' => 'submitted'], 'garden');
            $communications->toRole('production-manager', 'Garden report to check', $user->displayName().' sent the '.lcfirst($report->title()).'.', $user->id, route('garden-reports.show', $report, false));
        }

        return redirect()->route($send ? 'garden-reports.show' : 'garden-reports.write', $send ? $report : ['type' => $type, 'date' => $start->toDateString()])
            ->with('status', $send ? 'Report sent to the Production Manager.' : 'Draft saved.');
    }

    public function show(Request $request, GardenReport $report): View
    {
        abort_unless(self::mayRead($request->user()), 403);
        abort_if($report->status === 'draft' && ! self::mayWrite($request->user()), 404);

        return view('operations.garden-reports.show', ['report' => $report->load(['preparer', 'reviewer']),
            'figures' => $this->figures($report->period_start, $report->period_end),
            'mayReview' => self::mayReview($request->user()) && $report->status === 'submitted',
            'mayEdit' => self::mayWrite($request->user()) && $report->isEditable()]);
    }

    public function review(Request $request, GardenReport $report, CommunicationService $communications): RedirectResponse
    {
        $user = $request->user();
        abort_unless(self::mayReview($user), 403);
        abort_unless($report->status === 'submitted', 422, 'This report is not waiting for a check.');
        $data = $request->validate(['decision' => ['required', Rule::in(['accept', 'return'])], 'review_note' => ['nullable', 'required_if:decision,return', 'string', 'max:5000']],
            ['review_note.required_if' => 'Say what needs correcting.']);
        $accepted = $data['decision'] === 'accept';

        $filled = DB::transaction(function () use ($report, $user, $data, $accepted) {
            $report->update(['status' => $accepted ? 'accepted' : 'returned', 'reviewed_by' => $user->id, 'reviewed_at' => now(), 'review_note' => $data['review_note'] ?? null]);
            AuditLog::record('garden_report_'.$report->status, $report, $report->title().' '.$report->status.'.', ['status' => 'submitted'], ['status' => $report->status], 'garden');

            return $accepted && $report->period_type === 'daily' && $this->fillDailySection($report, $user);
        });
        $communications->toUser($report->prepared_by, $accepted ? 'Garden report accepted' : 'Garden report returned for correction',
            $report->title().'. '.($data['review_note'] ?? 'The Production Manager accepted the report.'), 'workflow', $user->id, route('garden-reports.show', $report, false));

        return redirect()->route('garden-reports.show', $report)->with('status', match (true) {
            ! $accepted => 'Report returned to the agronomist.',
            $filled => 'Report accepted and added to the Gardens section of the Production daily report.',
            $report->period_type === 'daily' => 'Report accepted. The Gardens section of the daily report was already written or sent, so it was left as it is.',
            default => 'Report accepted.',
        });
    }

    /** Replaces only the system's own draft: what the Production Manager wrote or already sent is never overwritten. */
    private function fillDailySection(GardenReport $report, User $manager): bool
    {
        $date = $report->period_start->toDateString();
        if (DB::table('daily_department_report_closures')->whereDate('report_date', $date)->where('department_code', 'production')->exists()) return false;
        $row = DailyManagementReportSection::whereDate('report_date', $date)->where('department_code', 'production')->where('section_code', 'garden')->first();
        if ($row && (! in_array($row->status, ['draft', 'changes_requested'], true) || data_get($row->details, 'system_source') !== 'auto_daily')) return false;

        $row ??= new DailyManagementReportSection(['report_date' => $date, 'department_code' => 'production', 'section_code' => 'garden', 'status' => 'draft']);
        // A comment the manager already added to the system's draft is kept beside the agronomist's text.
        $both = fn (?string $mine, ?string $theirs) => collect([$theirs, $mine])->filter()->unique()->join("\n\n") ?: null;
        $row->fill(['summary' => $report->summary, 'activities' => $report->activities ?: $row->activities, 'challenges' => $both($row->challenges, $report->challenges),
            'recommendations' => $both($row->recommendations, $report->recommendations), 'details' => [], 'prepared_by' => $manager->id])->save();

        return true;
    }

    /** Checked garden records for the dates; records still waiting for a check are only counted. */
    private function figures($from, $to): array
    {
        $rows = DB::table('farm_unit_records as r')->leftJoin('garden_crops as c', 'c.id', '=', 'r.garden_crop_id')->leftJoin('garden_locations as l', 'l.id', '=', 'r.garden_location_id')
            ->where('r.unit_code', 'garden')->whereDate('r.record_date', '>=', $from->toDateString())->whereDate('r.record_date', '<=', $to->toDateString())
            ->get(['r.*', 'c.name as crop', 'l.name as garden']);
        $checked = $rows->where('verification_status', 'approved');
        $byCrop = fn (string $type) => $checked->where('record_type', $type)->groupBy(fn ($r) => ($r->crop ?: $r->subject).'|'.$r->measure_unit)
            ->map(fn ($g) => (object) ['name' => $g->first()->crop ?: $g->first()->subject, 'quantity' => (float) $g->sum('quantity'), 'unit' => $g->first()->measure_unit])->sortBy('name')->values();

        return [
            'waiting' => $rows->where('verification_status', 'submitted')->count(),
            'inputs' => (float) $checked->where('record_type', 'input_application')->sum('amount'),
            'sales' => (float) $checked->where('record_type', 'sale')->sum('amount'),
            'work' => collect(FarmUnitController::UNITS['garden']['types'])->map(fn ($label, $type) => $checked->where('record_type', $type)->count())
                ->filter()->mapWithKeys(fn ($count, $type) => [FarmUnitController::UNITS['garden']['types'][$type] => $count]),
            'gardens' => $checked->groupBy(fn ($r) => $r->garden ?: 'Garden not stated')->map->count()->sortKeys(),
            'harvest' => $byCrop('harvest'),
            'losses' => $byCrop('loss'),
        ];
    }

    private function find(string $type, CarbonImmutable $start): ?GardenReport
    {
        return GardenReport::where('period_type', $type)->whereDate('period_start', $start->toDateString())->first();
    }

    private function chosenPeriod(Request $request): array
    {
        $data = $request->validate(['type' => ['nullable', Rule::in(array_keys(GardenReport::TYPES))], 'date' => ['nullable', 'date', 'before_or_equal:today']],
            ['date.before_or_equal' => 'Choose today or an earlier date.']);
        $type = $data['type'] ?? 'daily';

        return [$type, ...GardenReport::period($type, CarbonImmutable::parse($data['date'] ?? today()))];
    }

    private static function codes(User $user)
    {
        return $user->roles->pluck('code')->push($user->role?->code)->filter();
    }

    /** Closed together with the garden's other pages when the System Administrator switches the garden off. */
    private static function open(): bool
    {
        return ! in_array('garden', app(SystemSwitches::class)->closedFarmUnits(), true);
    }
}
