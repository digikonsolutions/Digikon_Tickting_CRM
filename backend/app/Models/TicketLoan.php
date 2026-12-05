<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One lending of a ticket to a helper; ended when taken back. */
class TicketLoan extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['days' => 'array', 'taken' => 'array', 'hours' => 'decimal:2', 'ended_at' => 'datetime'];
    }

    /**
     * Hours lent to a person on a ticket they have not started. Their own agency's bookings may take these back
     * (docs/manager-workspace-plan.md, section 12: own work first); once started, the hours are held like any other.
     *
     * @return array<string, int> hundredths of an hour by date, from today on
     */
    public static function yieldingUnits(int $employeeId, string $from, string $to): array
    {
        $from = max($from, now(config('app.timezone'))->toDateString());
        $out = [];
        $loans = static::query()->where('helper_id', $employeeId)->whereNull('ended_at')
            ->whereHas('ticket', fn ($q) => $q->where('status', 'todo')->whereHas('workItem', fn ($w) => $w->whereNotIn('status', ['completed', 'cancelled'])))
            ->get(['days']);
        foreach ($loans as $loan) {
            foreach ($loan->days as $day) {
                if ($day['date'] >= $from && $day['date'] <= $to) {
                    $out[$day['date']] = ($out[$day['date']] ?? 0) + (int) round((float) $day['hours'] * 100);
                }
            }
        }

        return $out;
    }

    public function ticket(): BelongsTo
    {
        return $this->belongsTo(Ticket::class);
    }

    public function helper(): BelongsTo
    {
        return $this->belongsTo(User::class, 'helper_id');
    }
}
