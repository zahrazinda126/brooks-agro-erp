<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class GardenReport extends Model
{
    public const TYPES = ['daily' => 'Daily', 'monthly' => 'Monthly', 'quarterly' => 'Quarterly'];

    public const STATUSES = ['draft' => 'Draft', 'submitted' => 'Waiting for the Production Manager', 'returned' => 'Returned for correction', 'accepted' => 'Accepted'];

    protected $fillable = ['period_type', 'period_start', 'period_end', 'summary', 'activities', 'challenges', 'recommendations',
        'status', 'prepared_by', 'submitted_at', 'reviewed_by', 'reviewed_at', 'review_note'];

    protected function casts(): array
    {
        return ['period_start' => 'date', 'period_end' => 'date', 'submitted_at' => 'datetime', 'reviewed_at' => 'datetime'];
    }

    /** First and last day of the day, month or quarter holding this date. */
    public static function period(string $type, CarbonImmutable $date): array
    {
        return match ($type) {
            'monthly' => [$date->startOfMonth(), $date->endOfMonth()->startOfDay()],
            'quarterly' => [$date->firstOfQuarter(), $date->lastOfQuarter()],
            default => [$date->startOfDay(), $date->startOfDay()],
        };
    }

    public static function periodName(string $type, $start): string
    {
        return match ($type) {
            'monthly' => $start->format('F Y'),
            'quarterly' => $start->format('M').' – '.$start->copy()->addMonths(2)->format('M Y'),
            default => $start->format('d M Y'),
        };
    }

    public function title(): string
    {
        return self::TYPES[$this->period_type].' garden report: '.self::periodName($this->period_type, $this->period_start);
    }

    public function isEditable(): bool
    {
        return in_array($this->status, ['draft', 'returned'], true);
    }

    public function preparer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'prepared_by');
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }
}
