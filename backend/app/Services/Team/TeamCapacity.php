<?php

namespace App\Services\Team;

use Illuminate\Support\Facades\DB;

/** How many hours of work a person can take in a week. Every load percentage in Team tasks asks here. */
class TeamCapacity
{
    public const DEFAULT_HOURS = 36;

    /**
     * @param  iterable<int>  $userIds
     * @return array<int, array{weekly: float, capacity: float, days_off: float}> keyed by user id
     */
    public function for(iterable $userIds): array
    {
        $ids = collect($userIds)->map(fn ($id): int => (int) $id)->unique()->values();
        $weekly = DB::table('employee_profiles')->whereIn('user_id', $ids)->pluck('weekly_capacity_hours', 'user_id');

        return $ids->mapWithKeys(function (int $id) use ($weekly): array {
            $hours = (float) ($weekly[$id] ?? self::DEFAULT_HOURS);

            return [$id => ['weekly' => $hours, 'capacity' => $hours, 'days_off' => 0.0]];
        })->all();
    }
}
