<?php

namespace App\Console\Commands;

use App\Enums\Role;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

/**
 * Fills a database with a large, realistic internal team so Team Management screens are designed and tested against
 * real volume: by default 1000 employees, 50 departments and 20,000 tasks. Meant for a throwaway database only: it
 * refuses to run in production and unless the database name says "scale" or "demo" (or --force is given).
 *
 * Everything it creates is recognisable (employees use the @demo.team.test address) so --fresh can remove it again.
 */
class SeedTeamDemo extends Command
{
    protected $signature = 'team:demo-seed {--users=1000} {--departments=50} {--tasks=20000} {--fresh : Remove earlier demo data first} {--force : Allow a database whose name does not say scale or demo}';

    protected $description = 'Create a large demo internal team (employees, departments, lists, tasks) in a throwaway database';

    private const DOMAIN = 'demo.team.test';

    private const FIRST = ['Ayesha', 'Bilal', 'Carmen', 'Daniyal', 'Elena', 'Farhan', 'Grace', 'Hamza', 'Iman', 'Jonas', 'Kiran', 'Lena', 'Maria', 'Noor', 'Omar', 'Priya', 'Qasim', 'Rania', 'Sana', 'Tariq', 'Uzma', 'Victor', 'Wania', 'Xavier', 'Yusra', 'Zain', 'Amir', 'Bushra', 'Cyrus', 'Dua', 'Esha', 'Faizan', 'Hira', 'Ibrahim', 'Jamila', 'Khalid', 'Laiba', 'Mustafa', 'Nadia', 'Owais'];

    private const LAST = ['Ahmed', 'Baig', 'Chaudhry', 'Dar', 'Farooq', 'Gill', 'Hussain', 'Iqbal', 'Javed', 'Khan', 'Lodhi', 'Malik', 'Nawaz', 'Qureshi', 'Rashid', 'Siddiqui', 'Tahir', 'Usman', 'Virk', 'Zaidi', 'Anwar', 'Butt', 'Cheema', 'Durrani', 'Ejaz'];

    private const TITLES = ['GoHighLevel builder', 'Automation engineer', 'Web developer', 'Designer', 'Ads specialist', 'QA analyst', 'Project coordinator', 'Content writer', 'Delivery manager', 'Support specialist', 'Software engineer', 'Video editor'];

    private const AREAS = ['Web', 'Ads', 'Design', 'Content', 'Automation', 'Support', 'QA', 'Delivery', 'Growth', 'Video', 'Data', 'Operations', 'Onboarding', 'Billing', 'Research'];

    private const TEAMS = ['Alpha', 'Beta', 'North', 'South', 'East', 'West', 'Core', 'Labs'];

    private const WORDS = ['homepage', 'checkout', 'landing page', 'email sequence', 'pipeline', 'report', 'audit', 'banner', 'workflow', 'integration', 'onboarding', 'brief', 'campaign', 'dashboard', 'invoice template', 'form', 'tracking', 'copy', 'wireframe', 'handoff'];

    private const VERBS = ['Build', 'Fix', 'Review', 'Write', 'Update', 'Plan', 'Test', 'Design', 'Publish', 'Audit', 'Set up', 'Migrate'];

    public function handle(): int
    {
        $database = (string) DB::connection()->getDatabaseName();
        if (app()->environment('production')) {
            $this->components->error('This command never runs in production.');

            return self::FAILURE;
        }
        if (! $this->option('force') && ! preg_match('/scale|demo/i', $database)) {
            $this->components->error("The database \"{$database}\" is not marked as throwaway. Use one with scale or demo in its name, or pass --force.");

            return self::FAILURE;
        }

        mt_srand(20261204);
        if ($this->option('fresh')) {
            $this->wipe();
        }

        $started = microtime(true);
        $users = $this->employees((int) $this->option('users'));
        $departments = $this->departments((int) $this->option('departments'), $users);
        $tasks = $this->tasks((int) $this->option('tasks'), $departments);

        $this->components->info(sprintf('Created %d employees, %d departments, %d lists and %d tasks in %.1f s.', count($users), count($departments), array_sum(array_map(fn ($d) => count($d['lists']), $departments)), $tasks, microtime(true) - $started));

        return self::SUCCESS;
    }

    private function wipe(): void
    {
        $ids = DB::table('users')->where('email', 'like', '%@'.self::DOMAIN)->pluck('id')->all();
        foreach (array_chunk($ids, 500) as $chunk) {
            $spaces = DB::table('team_spaces')->whereIn('created_by_id', $chunk)->pluck('id')->all();
            if ($spaces !== []) {
                $lists = DB::table('team_lists')->whereIn('team_space_id', $spaces)->pluck('id')->all();
                foreach (array_chunk($lists, 200) as $part) {
                    DB::table('team_tasks')->whereIn('team_list_id', $part)->whereNotNull('parent_id')->delete();
                    DB::table('team_tasks')->whereIn('team_list_id', $part)->delete();
                }
                DB::table('team_spaces')->whereIn('id', $spaces)->delete();
            }
        }
        foreach (array_chunk($ids, 500) as $chunk) {
            DB::table('users')->whereIn('id', $chunk)->delete();
        }
        $this->components->info('Removed earlier demo data ('.count($ids).' employees).');
    }

    /** @return list<array{id: int, name: string}> */
    private function employees(int $count): array
    {
        $password = Hash::make('password');
        $next = ((int) DB::table('users')->max('id')) + 1;
        $now = now();
        $people = [];
        $users = [];
        $profiles = [];
        $disciplines = ['ghl', 'web', 'ads', 'software', 'design', 'qa', 'other'];

        for ($i = 0; $i < $count; $i++) {
            $id = $next + $i;
            $name = self::FIRST[mt_rand(0, count(self::FIRST) - 1)].' '.self::LAST[mt_rand(0, count(self::LAST) - 1)];
            $people[] = ['id' => $id, 'name' => $name];
            $users[] = ['id' => $id, 'name' => $name, 'email' => 'person'.($i + 1).'@'.self::DOMAIN, 'password' => $password, 'role' => Role::Employee->value, 'is_active' => mt_rand(1, 100) > 3, 'email_verified_at' => $now, 'created_at' => $now, 'updated_at' => $now];
            $profiles[] = ['user_id' => $id, 'headline' => self::TITLES[mt_rand(0, count(self::TITLES) - 1)], 'department' => $disciplines[mt_rand(0, count($disciplines) - 1)], 'timezone' => ['Asia/Karachi', 'Europe/London', 'America/New_York', 'Asia/Dubai'][mt_rand(0, 3)], 'availability' => 'available', 'employee_code' => 'D'.str_pad((string) ($i + 1), 5, '0', STR_PAD_LEFT), 'employment_status' => 'active', 'weekly_capacity_hours' => [24, 30, 36, 40][mt_rand(0, 3)], 'join_date' => now()->subDays(mt_rand(10, 1500))->toDateString(), 'created_at' => $now, 'updated_at' => $now];
        }
        foreach (array_chunk($users, 200) as $chunk) {
            DB::table('users')->insert($chunk);
        }
        foreach (array_chunk($profiles, 200) as $chunk) {
            DB::table('employee_profiles')->insert($chunk);
        }

        return $people;
    }

    /**
     * @param  list<array{id: int, name: string}>  $people
     * @return list<array{id: int, members: list<int>, lists: list<int>}>
     */
    private function departments(int $count, array $people): array
    {
        $now = now();
        $creator = $people[0]['id'];
        $result = [];
        $names = [];
        foreach (self::AREAS as $area) {
            foreach (self::TEAMS as $team) {
                $names[] = "{$area} {$team}";
            }
        }
        shuffle($names);

        for ($d = 0; $d < $count; $d++) {
            $name = $names[$d] ?? 'Department '.($d + 1);
            $id = DB::table('team_spaces')->insertGetId(['name' => $name, 'description' => 'Demo department for scale testing.', 'created_by_id' => $creator, 'created_at' => $now, 'updated_at' => $now]);
            $size = mt_rand(8, 60);
            $keys = (array) array_rand($people, min($size, count($people)));
            $members = array_map(fn (int $k): int => $people[$k]['id'], $keys);
            $leads = array_slice($members, 0, mt_rand(1, 3));
            DB::table('team_space_members')->insert(array_map(fn (int $uid): array => ['team_space_id' => $id, 'user_id' => $uid, 'is_lead' => in_array($uid, $leads, true), 'created_at' => $now, 'updated_at' => $now], $members));

            $lists = [];
            foreach (array_slice(['Backlog', 'This sprint', 'Client work', 'Internal', 'Maintenance', 'Ideas', 'Launch', 'Support'], 0, mt_rand(3, 8)) as $listName) {
                $lists[] = DB::table('team_lists')->insertGetId(['team_space_id' => $id, 'name' => $listName, 'created_by_id' => $creator, 'created_at' => $now, 'updated_at' => $now]);
            }
            $result[] = ['id' => $id, 'members' => $members, 'lists' => $lists];
        }

        return $result;
    }

    /** @param  list<array{id: int, members: list<int>, lists: list<int>}>  $departments */
    private function tasks(int $count, array $departments): int
    {
        $now = now();
        $next = ((int) DB::table('team_tasks')->max('id')) + 1;
        $statuses = array_merge(array_fill(0, 30, 'todo'), array_fill(0, 22, 'in_progress'), array_fill(0, 8, 'in_review'), array_fill(0, 5, 'blocked'), array_fill(0, 35, 'done'));
        $priorities = array_merge(array_fill(0, 10, 'low'), array_fill(0, 60, 'normal'), array_fill(0, 22, 'high'), array_fill(0, 8, 'urgent'));
        $rows = [];
        $assignees = [];
        $made = 0;
        $parents = [];

        $flush = function () use (&$rows, &$assignees): void {
            foreach (array_chunk($rows, 500) as $chunk) {
                DB::table('team_tasks')->insert($chunk);
            }
            foreach (array_chunk($assignees, 1000) as $chunk) {
                DB::table('team_task_assignees')->insert($chunk);
            }
            $rows = [];
            $assignees = [];
        };

        while ($made < $count) {
            $department = $departments[mt_rand(0, count($departments) - 1)];
            $list = $department['lists'][mt_rand(0, count($department['lists']) - 1)];
            $isSub = $parents !== [] && mt_rand(1, 100) <= 10;
            $parent = $isSub ? $parents[mt_rand(0, count($parents) - 1)] : null;
            if ($parent) {
                $list = $parent['list'];
                $department = $parent['department'];
            }
            $id = $next++;
            $status = $statuses[mt_rand(0, count($statuses) - 1)];
            $due = mt_rand(1, 100) <= 80 ? now()->addDays(mt_rand(-20, 40))->toDateString() : null;
            $rows[] = [
                'id' => $id, 'team_list_id' => $list, 'parent_id' => $parent['id'] ?? null,
                'title' => self::VERBS[mt_rand(0, count(self::VERBS) - 1)].' '.self::WORDS[mt_rand(0, count(self::WORDS) - 1)].' #'.mt_rand(1, 999),
                'status' => $status, 'priority' => $priorities[mt_rand(0, count($priorities) - 1)], 'due_date' => $due,
                'start_date' => $due ? now()->parse($due)->subDays(mt_rand(1, 10))->toDateString() : null,
                'estimate_hours' => mt_rand(1, 100) <= 60 ? mt_rand(1, 16) : null,
                'blocked_reason' => $status === 'blocked' ? 'Waiting for a reply' : null,
                'created_by_id' => $department['members'][0], 'completed_at' => $status === 'done' ? $now : null,
                'created_at' => $now, 'updated_at' => $now,
            ];
            if (! $isSub && mt_rand(1, 100) <= 25) {
                $parents[] = ['id' => $id, 'list' => $list, 'department' => $department];
            }
            $pool = $department['members'];
            for ($a = mt_rand(0, 100) <= 85 ? mt_rand(1, 2) : 0; $a > 0; $a--) {
                $assignees[$id.'-'.($uid = $pool[mt_rand(0, count($pool) - 1)])] = ['team_task_id' => $id, 'user_id' => $uid, 'created_at' => $now, 'updated_at' => $now];
            }
            $made++;
            if (count($rows) >= 2000) {
                $flush();
            }
        }
        $flush();

        return $made;
    }
}
