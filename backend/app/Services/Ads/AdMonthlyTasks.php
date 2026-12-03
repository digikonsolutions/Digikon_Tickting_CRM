<?php

namespace App\Services\Ads;

use App\Models\AdAccount;
use App\Models\TeamList;
use App\Models\User;
use App\Services\Team\TeamTasks;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** The work an ad account needs every month, made once as repeating team tasks. */
class AdMonthlyTasks
{
    /** [title, day of the month it is due, checklist] */
    private const TASKS = [
        ['Monthly checks', 5, ['Tracking and conversions still working', 'Payment method and billing in order', 'No rejected ads or policy warnings']],
        ['Optimisation', 15, ['Review audiences, keywords and placements', 'Pause what is not working', 'Check spend against the monthly budget']],
        ['Monthly report', 3, ['Type in the figures', 'Write the summary and next steps', 'Publish the report']],
    ];

    public function __construct(private TeamTasks $tasks) {}

    public function make(User $actor, AdAccount $account, TeamList $list, string $standing): int
    {
        return DB::transaction(function () use ($actor, $account, $list, $standing): int {
            $account = AdAccount::query()->lockForUpdate()->findOrFail($account->id);
            if ($account->tasks_made_at !== null) {
                throw ValidationException::withMessages(['list_id' => 'The monthly tasks of this account were already made.']);
            }
            $today = CarbonImmutable::parse(CarbonImmutable::now(config('support.timezone'))->toDateString());
            foreach (self::TASKS as [$title, $day, $items]) {
                $due = $today->setDay($day);
                $due = $due->lessThan($today) ? $due->addMonthNoOverflow() : $due;
                $task = $this->tasks->create($actor, $list, $standing, [
                    'title' => mb_substr("{$title}: {$account->agency->name}, {$account->name}", 0, 160),
                    'due_date' => $due->toDateString(), 'repeat_every' => 'monthly',
                ]);
                foreach ($items as $item) {
                    $task->checklist()->create(['title' => $item]);
                }
            }
            $account->update(['tasks_made_at' => now()]);

            return count(self::TASKS);
        });
    }
}
