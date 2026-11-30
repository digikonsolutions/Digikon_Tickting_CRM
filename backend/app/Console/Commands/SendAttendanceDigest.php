<?php

namespace App\Console\Commands;

use App\Services\Attendance\AttendanceNotifier;
use App\Services\Attendance\Insights;
use Illuminate\Console\Command;

/** Once a week, tells administrators how many attendance warnings there are. Nothing is sent when there are none. */
class SendAttendanceDigest extends Command
{
    protected $signature = 'attendance:digest';

    protected $description = 'Send administrators the weekly attendance summary';

    public function handle(Insights $insights, AttendanceNotifier $notifier): int
    {
        $data = $insights->build(1);
        $count = count($data['alerts']);
        if ($count > 0) {
            $kinds = collect($data['alerts'])->countBy('title')->map(fn (int $n, string $title): string => "{$title}: {$n}")->implode('. ');
            $notifier->admins('weekly_digest', "Weekly attendance summary: {$count} thing(s) to look at", "{$kinds}.", '/admin/attendance/insights');
        }
        $this->info("{$count} warning(s).");

        return self::SUCCESS;
    }
}
