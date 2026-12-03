<?php

use App\Models\AttendanceRecord;
use App\Services\Attendance\AttendanceCalculator;
use App\Services\Attendance\AttendancePolicy;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * MariaDB (and MySQL without explicit_defaults_for_timestamp) gives the first NOT NULL TIMESTAMP of a table
 * "ON UPDATE CURRENT_TIMESTAMP". Ending a break or an assignment therefore overwrote when it started, in the
 * database's own clock. The columns become DATETIME, which never changes by itself, and rows that were visibly
 * overwritten get their start back from the time the row was created.
 */
return new class extends Migration
{
    private const COLUMNS = ['attendance_breaks' => 'started_at', 'employee_assignments' => 'started_at', 'monitoring_consents' => 'accepted_at'];

    public function up(): void
    {
        foreach (self::COLUMNS as $table => $column) {
            Schema::table($table, fn (Blueprint $blueprint) => $blueprint->dateTime($column)->nullable(false)->change());
        }

        $this->restore('employee_assignments');
        $records = $this->restore('attendance_breaks', 'attendance_record_id');
        AttendanceRecord::query()->with(['breaks', 'user'])->whereIn('id', $records)->get()->each(fn (AttendanceRecord $record) => $this->recount($record));
    }

    public function down(): void
    {
        // Going back would bring the overwriting back, so the columns stay as they are.
    }

    /**
     * An overwritten start is after the end, or (on a database running on the app's clock) equal to the end although
     * the row was created well before it.
     *
     * @return list<int> the values of `$collect` on the repaired rows
     */
    private function restore(string $table, ?string $collect = null): array
    {
        $collected = [];
        foreach (DB::table($table)->whereNotNull('ended_at')->whereNotNull('created_at')->orderBy('id')->get() as $row) {
            $start = Carbon::parse($row->started_at);
            $end = Carbon::parse($row->ended_at);
            $created = Carbon::parse($row->created_at);
            $afterEnd = $start->greaterThan($end);
            $atEnd = abs($end->getTimestamp() - $start->getTimestamp()) <= 2 && $created->getTimestamp() < $start->getTimestamp() - 60;
            if (($afterEnd || $atEnd) && $created->lessThanOrEqualTo($end)) {
                DB::table($table)->where('id', $row->id)->update(['started_at' => $row->created_at]);
                if ($collect !== null) {
                    $collected[] = (int) $row->{$collect};
                }
            }
        }

        return array_values(array_unique($collected));
    }

    /** Only the break and working time of a finished day. Lateness stays as it was judged under the rules of its day. */
    private function recount(AttendanceRecord $record): void
    {
        if ($record->user === null || $record->check_in_at === null || $record->check_out_at === null || $record->auto_closed) {
            return;
        }
        $policy = AttendancePolicy::for($record->user);
        $metrics = AttendanceCalculator::metrics($policy, $record->check_in_at, $record->check_out_at, $record->breaks, now(), $record->work_date->toDateString());
        $worked = $metrics['worked_minutes'];
        $overtime = $record->off_day_work ? 0 : $metrics['overtime_minutes'];
        $extra = $record->off_day_work ? $worked : $overtime;
        $changes = ['break_minutes' => $metrics['break_minutes'], 'worked_minutes' => $worked, 'overtime_minutes' => $overtime];
        // A decision on extra hours stands only for the hours it was made for.
        if ($extra !== $record->extraMinutes()) {
            $changes += ['extra_status' => $extra > 0 ? 'pending' : 'none', 'extra_reviewed_by' => null, 'extra_reviewed_at' => null, 'extra_note' => null];
        }
        if ($record->worked_minutes >= $policy->halfDay && $worked < $policy->halfDay && ! $record->off_day_work) {
            $changes['status'] = 'half_day';
        }
        $record->forceFill($changes)->save();
    }
};
