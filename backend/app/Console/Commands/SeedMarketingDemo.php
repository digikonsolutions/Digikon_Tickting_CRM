<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Fills the "Marketing" department with the work a real marketing team has: paid campaigns on Meta and Google, a
 * content calendar, email and SMS automation, landing pages, creative assets and reporting. Every task is assigned to
 * a member of the department. Safe to run twice: it stops when its first list is already there.
 */
class SeedMarketingDemo extends Command
{
    protected $signature = 'team:marketing-demo {--department=Marketing : Name of the department to fill}';

    protected $description = 'Add realistic lists, tasks and assignments to the Marketing department';

    /**
     * Each list: name, description, colour, owner (a first name of a member), target in days, and its tasks.
     * Each task: title, status, priority, kind, due in days (negative = past), estimate hours, assignee first names,
     * and optionally 'sub' (subtask titles), 'blocked' (a reason) and 'about' (a description).
     */
    private function plan(): array
    {
        return [
            [
                'name' => 'Meta Ads – Spring Sale', 'color' => '#2b6cb0', 'owner' => 'Mahnoor', 'target' => 21,
                'description' => 'Facebook and Instagram campaigns for the Spring Sale: prospecting, retargeting and a lookalike test. Goal: 4.0 ROAS at under $18 per lead.',
                'tasks' => [
                    ['Set up the Meta Business Manager and Pixel', 'done', 'high', 'Ads', -12, 3, ['Mahnoor'], 'about' => 'Verify the domain, connect the Pixel and Conversions API, and confirm the Purchase and Lead events fire.'],
                    ['Audience research: top 3 customer segments', 'done', 'normal', 'Ads', -9, 4, ['Mahnoor', 'Demo']],
                    ['Write ad copy: 6 primary texts and 4 headlines', 'in_review', 'high', 'Content', 1, 5, ['Eli'], 'sub' => ['Hook variations', 'Offer and urgency line', 'Compliance read-through']],
                    ['Design static creatives, 1080×1350 and 1080×1920', 'in_progress', 'high', 'Design', 3, 10, ['Iqra'], 'sub' => ['Feed 4:5 set', 'Story and Reels 9:16 set', 'Export and name files']],
                    ['Shoot and edit a 15 second Reels video', 'in_progress', 'normal', 'Design', 5, 8, ['Iqra', 'Eli']],
                    ['Build the prospecting campaign (CBO, 3 ad sets)', 'todo', 'high', 'Ads', 6, 4, ['Mahnoor']],
                    ['Build the retargeting campaign (7 and 30 day viewers)', 'todo', 'normal', 'Ads', 8, 3, ['Mahnoor']],
                    ['Set up UTM naming and the tracking sheet', 'in_progress', 'normal', 'Operations', 2, 2, ['Demo']],
                    ['Launch day checklist and budget approval', 'blocked', 'urgent', 'Operations', 7, 1, ['Ali'], 'blocked' => 'Waiting for the client to approve the $6,000 monthly budget'],
                    ['Daily optimisation: pause losers, scale winners', 'todo', 'normal', 'Ads', 12, 6, ['Mahnoor']],
                    ['A/B test: video versus static creative', 'todo', 'low', 'Ads', 18, 3, ['Mahnoor', 'Iqra']],
                ],
            ],
            [
                'name' => 'Google Search & Shopping Ads', 'color' => '#c05621', 'owner' => 'Ali', 'target' => 30,
                'description' => 'Always-on search and Performance Max campaigns. Keep cost per acquisition under $24 and brand terms protected.',
                'tasks' => [
                    ['Keyword research and negative keyword list', 'done', 'high', 'Ads', -7, 5, ['Ali']],
                    ['Create the Search campaign structure', 'in_progress', 'high', 'Ads', 2, 4, ['Ali'], 'sub' => ['Brand campaign', 'Non-brand: services', 'Competitor terms']],
                    ['Write responsive search ads (15 headlines, 4 descriptions)', 'in_review', 'normal', 'Content', 1, 3, ['Eli']],
                    ['Connect the Merchant Center product feed', 'blocked', 'high', 'Web', 4, 3, ['Demo'], 'blocked' => 'Feed rejected: missing GTIN on 38 products. Waiting on the supplier'],
                    ['Set up conversion tracking and enhanced conversions', 'todo', 'urgent', 'Web', 3, 3, ['Demo', 'Ali']],
                    ['Performance Max: asset groups and audience signals', 'todo', 'normal', 'Ads', 14, 5, ['Ali']],
                    ['Weekly search terms review', 'todo', 'low', 'Ads', 9, 1, ['Ali']],
                ],
            ],
            [
                'name' => 'Content Calendar – December', 'color' => '#6b46c1', 'owner' => 'Eli', 'target' => 27,
                'description' => 'Blog, LinkedIn and Instagram for December: three pillar posts, daily social, and the year-end recap.',
                'tasks' => [
                    ['Plan the December editorial calendar', 'done', 'high', 'Content', -4, 3, ['Eli', 'Ali']],
                    ['Pillar post: "How to read your ad reports"', 'in_progress', 'normal', 'Content', 4, 6, ['Eli'], 'sub' => ['Outline', 'First draft', 'Edit and add graphics', 'SEO check and publish']],
                    ['Pillar post: "5 funnel mistakes we fix every week"', 'todo', 'normal', 'Content', 11, 6, ['Eli']],
                    ['LinkedIn carousel: 2026 marketing recap', 'todo', 'normal', 'Design', 15, 5, ['Iqra', 'Eli']],
                    ['Schedule 20 Instagram posts and stories', 'in_progress', 'normal', 'Content', 3, 4, ['Eli']],
                    ['Customer case study interview', 'todo', 'high', 'Content', 8, 4, ['Mahnoor']],
                    ['Newsletter: December edition', 'todo', 'normal', 'Content', 13, 3, ['Eli', 'Demo']],
                    ['Year-end recap video script', 'todo', 'low', 'Content', 22, 3, ['Eli']],
                ],
            ],
            [
                'name' => 'Email & SMS Automation', 'color' => '#2f6f5e', 'owner' => 'Ali', 'target' => 25,
                'description' => 'Lifecycle messaging built in GoHighLevel: lead nurture, abandoned cart, win-back and appointment reminders.',
                'tasks' => [
                    ['Lead nurture sequence, 6 emails over 14 days', 'in_review', 'high', 'Operations', 0, 8, ['Ali', 'Eli'], 'sub' => ['Map the journey', 'Write the six emails', 'Build the workflow in GHL', 'Test with a seed list']],
                    ['Abandoned cart flow: email at 1 h, 24 h and SMS', 'in_progress', 'urgent', 'Operations', 2, 6, ['Ali']],
                    ['Win-back campaign for customers inactive 90 days', 'todo', 'normal', 'Operations', 10, 4, ['Demo']],
                    ['Appointment reminders and no-show follow-up', 'todo', 'normal', 'Operations', 12, 3, ['Ali']],
                    ['Email template: header, footer, mobile review', 'done', 'normal', 'Design', -6, 4, ['Iqra']],
                    ['Clean the list and set up suppression rules', 'todo', 'low', 'Operations', 16, 2, ['Demo']],
                ],
            ],
            [
                'name' => 'Landing Pages & Funnels', 'color' => '#b83280', 'owner' => 'Ali', 'target' => 19,
                'description' => 'High-converting pages for the Spring Sale and the free audit offer. Target 22% opt-in rate, load time under 2 seconds.',
                'tasks' => [
                    ['Spring Sale landing page: wireframe and copy', 'done', 'high', 'Web', -5, 5, ['Ali', 'Eli']],
                    ['Spring Sale landing page: design in Figma', 'in_review', 'high', 'Design', 0, 8, ['Iqra']],
                    ['Build the page in GoHighLevel and connect the form', 'todo', 'high', 'Web', 5, 6, ['Ali']],
                    ['Free audit funnel: opt-in, thank-you and booking page', 'todo', 'normal', 'Web', 9, 8, ['Ali', 'Mahnoor']],
                    ['Speed and mobile pass on all landing pages', 'todo', 'normal', 'Web', 14, 3, ['Demo']],
                    ['Set up heatmaps and session recordings', 'todo', 'low', 'Web', 17, 2, ['Demo']],
                ],
            ],
            [
                'name' => 'Brand & Creative Assets', 'color' => '#b7791f', 'owner' => 'Iqra', 'target' => 35,
                'description' => 'The shared library every campaign pulls from: logo set, templates, photography and the brand guide.',
                'tasks' => [
                    ['Refresh the brand guide: colours, type, tone of voice', 'in_progress', 'normal', 'Design', 9, 12, ['Iqra']],
                    ['Social post templates in Canva (12 layouts)', 'in_review', 'normal', 'Design', 2, 6, ['Iqra']],
                    ['Product photography shortlist and retouching', 'todo', 'normal', 'Design', 13, 8, ['Iqra', 'Mahnoor']],
                    ['Ad creative naming convention and shared drive', 'done', 'low', 'Operations', -10, 2, ['Demo']],
                    ['Motion pack: logo sting and lower thirds', 'todo', 'low', 'Design', 24, 10, ['Iqra']],
                ],
            ],
            [
                'name' => 'Reporting & Analytics', 'color' => '#2c7a7b', 'owner' => 'Demo', 'target' => 14,
                'description' => 'One source of truth for results: the weekly marketing report, the live dashboard and the monthly review.',
                'tasks' => [
                    ['Weekly marketing report, every Monday', 'in_progress', 'high', 'Operations', 1, 2, ['Demo']],
                    ['Looker Studio dashboard: spend, leads, ROAS', 'in_progress', 'high', 'Operations', 6, 8, ['Demo', 'Mahnoor']],
                    ['Connect GoHighLevel pipeline data to the dashboard', 'blocked', 'normal', 'Operations', 8, 4, ['Demo'], 'blocked' => 'API key request is with the account owner'],
                    ['Monthly review deck for the leadership meeting', 'todo', 'normal', 'Operations', 11, 4, ['Ali', 'Mahnoor']],
                    ['Attribution audit: compare Meta, Google and CRM leads', 'todo', 'urgent', 'Operations', -1, 5, ['Demo']],
                ],
            ],
        ];
    }

    public function handle(): int
    {
        $space = DB::table('team_spaces')->where('name', $this->option('department'))->first();
        if (! $space) {
            $this->components->error('There is no department with that name.');

            return self::FAILURE;
        }
        $plan = $this->plan();
        if (DB::table('team_lists')->where('team_space_id', $space->id)->where('name', $plan[0]['name'])->exists()) {
            $this->addListSteps($space->id);
            $added = $this->backfillHistory($space->id);
            $this->components->info('The Marketing demo data is already there.'.($added ? " Added {$added} history entries." : ''));

            return self::SUCCESS;
        }

        $people = DB::table('team_space_members as m')->join('users as u', 'u.id', '=', 'm.user_id')->where('m.team_space_id', $space->id)->get(['u.id', 'u.name', 'm.is_lead']);
        $byFirst = [];
        foreach ($people as $person) {
            $byFirst[strtolower(rtrim(strtok($person->name, ' '), '.'))] = $person->id;
        }
        $lead = $people->firstWhere('is_lead', 1)?->id ?? $people->first()->id;
        $kinds = DB::table('team_kinds')->pluck('id', 'name');
        $now = now();
        $lists = 0;
        $tasks = 0;

        DB::transaction(function () use ($plan, $space, $byFirst, $lead, $kinds, $now, &$lists, &$tasks): void {
            foreach ($plan as $list) {
                $owner = $byFirst[strtolower($list['owner'])] ?? $lead;
                $listId = DB::table('team_lists')->insertGetId([
                    'team_space_id' => $space->id, 'name' => $list['name'], 'description' => $list['description'], 'color' => $list['color'],
                    'owner_id' => $owner, 'due_date' => now()->addDays($list['target'])->toDateString(), 'created_by_id' => $lead, 'created_at' => $now, 'updated_at' => $now,
                ]);
                $lists++;
                foreach ($list['tasks'] as $task) {
                    [$title, $status, $priority, $kind, $due, $hours, $who] = $task;
                    $dueDate = now()->addDays($due);
                    $row = fn (string $name, string $state, ?int $parent, ?string $about = null, ?string $blocked = null): array => [
                        'team_list_id' => $listId, 'parent_id' => $parent, 'title' => $name, 'description' => $about, 'team_kind_id' => $kinds[$kind] ?? null,
                        'status' => $state, 'priority' => $priority, 'start_date' => $dueDate->copy()->subDays(max(2, (int) ceil($hours / 2)))->toDateString(),
                        'due_date' => $dueDate->toDateString(), 'estimate_hours' => $hours, 'blocked_reason' => $blocked, 'created_by_id' => $lead,
                        'completed_at' => $state === 'done' ? $dueDate->copy()->subDay() : null, 'created_at' => $now->copy()->subDays(14), 'updated_at' => $now,
                    ];
                    $id = DB::table('team_tasks')->insertGetId($row($title, $status, null, $task['about'] ?? null, $task['blocked'] ?? null));
                    $tasks++;
                    $holders = array_values(array_filter(array_map(fn ($first) => $byFirst[strtolower($first)] ?? null, $who)));
                    foreach ($holders as $uid) {
                        DB::table('team_task_assignees')->insert(['team_task_id' => $id, 'user_id' => $uid, 'created_at' => $now, 'updated_at' => $now]);
                    }
                    foreach ($task['sub'] ?? [] as $position => $sub) {
                        $state = match (true) {
                            $status === 'done' => 'done',
                            $status === 'todo' => 'todo',
                            $position === 0 => 'done',
                            $position === 1 && $status === 'in_review' => 'done',
                            default => $position === 1 ? 'in_progress' : 'todo',
                        };
                        $subId = DB::table('team_tasks')->insertGetId([...$row($sub, $state, $id), 'estimate_hours' => null]);
                        $tasks++;
                        foreach (array_slice($holders, 0, 1) as $uid) {
                            DB::table('team_task_assignees')->insert(['team_task_id' => $subId, 'user_id' => $uid, 'created_at' => $now, 'updated_at' => $now]);
                        }
                    }
                }
            }
        });

        $this->addListSteps($space->id);
        $this->backfillHistory($space->id);
        $this->components->info("Added {$lists} lists and {$tasks} tasks to {$space->name}.");

        return self::SUCCESS;
    }

    /** The Meta Ads list works in its own stages; tasks waiting for review sit in the matching one. */
    private function addListSteps(int $spaceId): void
    {
        $list = DB::table('team_lists')->where('team_space_id', $spaceId)->where('name', $this->plan()[0]['name'])->first();
        if (! $list) {
            return;
        }
        $now = now();
        $ids = [];
        foreach ([['Creative review', 'in_review'], ['Client approval', 'in_review'], ['Live', 'in_progress']] as [$name, $base]) {
            $exists = DB::table('team_statuses')->where('team_space_id', $spaceId)->where('name', $name)->first();
            $ids[$name] = $exists->id ?? DB::table('team_statuses')->insertGetId(['team_space_id' => $spaceId, 'team_list_id' => $list->id, 'name' => $name, 'base' => $base, 'created_at' => $now, 'updated_at' => $now]);
        }
        DB::table('team_tasks')->where('team_list_id', $list->id)->whereNull('parent_id')->whereNull('team_status_id')->where('status', 'in_review')->update(['team_status_id' => $ids['Creative review']]);
        DB::table('team_tasks')->where('team_list_id', $list->id)->whereNull('parent_id')->whereNull('team_status_id')->where('status', 'blocked')->update(['team_status_id' => $ids['Client approval']]);
    }

    /** Gives tasks that have no history a "created" entry and, once they moved on, a status change: the activity feed. */
    private function backfillHistory(int $spaceId): int
    {
        $names = ['todo' => 'To do', 'in_progress' => 'In progress', 'in_review' => 'In review', 'blocked' => 'Blocked', 'done' => 'Done'];
        $tasks = DB::table('team_tasks as t')->join('team_lists as l', 'l.id', '=', 't.team_list_id')->where('l.team_space_id', $spaceId)->whereNull('t.parent_id')
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('team_task_events as e')->whereColumn('e.team_task_id', 't.id'))->get(['t.id', 't.status', 't.created_by_id']);
        $assignee = fn (int $id) => DB::table('team_task_assignees')->where('team_task_id', $id)->value('user_id');
        $rows = [];
        foreach ($tasks as $position => $task) {
            $rows[] = ['team_task_id' => $task->id, 'user_id' => $task->created_by_id, 'action' => 'created', 'changes' => null, 'created_at' => now()->subDays(6)->subMinutes($position * 37)];
            if ($task->status !== 'todo') {
                $rows[] = ['team_task_id' => $task->id, 'user_id' => $assignee($task->id) ?? $task->created_by_id, 'action' => 'changed', 'changes' => json_encode([['field' => 'Status', 'from' => 'To do', 'to' => $names[$task->status] ?? $task->status]]), 'created_at' => now()->subDays(mt_rand(0, 5))->subMinutes($position * 23)];
            }
        }
        foreach (array_chunk($rows, 200) as $chunk) {
            DB::table('team_task_events')->insert($chunk);
        }

        return count($rows);
    }
}
