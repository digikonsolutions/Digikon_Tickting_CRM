<?php

namespace App\Http\Controllers;

use App\Models\AttendanceDevice;
use App\Models\AttendanceEvent;
use App\Models\AttendanceNetwork;
use App\Models\AttendancePhone;
use App\Models\AttendancePhoneExemption;
use App\Models\AttendancePolicyGroup;
use App\Models\AttendanceSchedule;
use App\Models\AttendanceSetting;
use App\Models\User;
use App\Services\Attendance\AccessGuard;
use App\Services\Attendance\AttendancePolicy;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\IpUtils;

/** Admin side of the punch access rules: policy groups, allowed networks, devices and the review queue. */
class AdminAttendanceAccessController extends Controller
{
    private const ACTIONS = ['check_in', 'check_out', 'break_start', 'break_end'];

    public function index(Request $request): JsonResponse
    {
        $default = AttendancePolicyGroup::defaultGroup();
        $employees = User::query()->where('role', 'employee')->orderBy('name')->get(['id', 'name', 'email']);
        $assigned = AttendanceSchedule::query()->whereNotNull('policy_group_id')->pluck('policy_group_id', 'user_id');

        return response()->json([
            'enabled' => AttendanceSetting::current()->access_enabled,
            'my_ip' => AccessGuard::clientIp($request),
            'groups' => AttendancePolicyGroup::query()->with('networks')->orderByDesc('is_default')->orderBy('name')->get()->map(function (AttendancePolicyGroup $g) use ($employees, $assigned, $default) {
                $members = $employees->filter(fn ($e) => (int) ($assigned[$e->id] ?? $default->id) === $g->id)->pluck('id')->values();

                return $this->groupPayload($g) + ['member_ids' => $members, 'member_count' => $members->count()];
            })->values(),
            'employees' => $employees->map(fn ($e) => ['id' => $e->id, 'name' => $e->name, 'email' => $e->email, 'group_id' => (int) ($assigned[$e->id] ?? $default->id)])->values(),
            'pending_reviews' => AttendanceEvent::query()->where('review_status', 'pending')->count(),
            'pending_devices' => AttendanceDevice::query()->whereNull('approved_at')->whereNull('revoked_at')->count(),
            'pending_phones' => AttendancePhone::query()->waiting()->count(),
        ]);
    }

    public function setEnabled(Request $request): JsonResponse
    {
        $data = $request->validate(['enabled' => ['required', 'boolean']]);
        AttendanceSetting::current()->update(['access_enabled' => $data['enabled']]);
        $this->audit($request, 'kill_switch', $data['enabled'] ? 'Access rules turned on' : 'Access rules turned off for everyone');

        return response()->json(['enabled' => (bool) $data['enabled']]);
    }

    public function storeGroup(Request $request): JsonResponse
    {
        $data = $request->validate(['name' => ['required', 'string', 'max:80', Rule::unique('attendance_policy_groups', 'name')]]);
        // New groups start in "flag": nothing is refused, everything outside is visible.
        $group = AttendancePolicyGroup::query()->create(['name' => trim($data['name']), 'network_mode' => 'flag', 'device_mode' => 'off', 'staged_since' => now()]);
        $this->audit($request, 'group_created', "Group “{$group->name}” created");

        return response()->json(['group' => $this->groupPayload($group->load('networks')) + ['member_ids' => [], 'member_count' => 0]], 201);
    }

    public function updateGroup(Request $request, AttendancePolicyGroup $group): JsonResponse
    {
        $data = $request->validate([
            'name' => ['sometimes', 'string', 'max:80', Rule::unique('attendance_policy_groups', 'name')->ignore($group->id)],
            'network_mode' => ['sometimes', Rule::in(AttendancePolicyGroup::MODES)],
            'device_mode' => ['sometimes', Rule::in(AttendancePolicyGroup::MODES)],
            'device_limit' => ['sometimes', 'integer', 'between:1,5'],
            'phone_mode' => ['sometimes', Rule::in(AttendancePolicyGroup::MODES)],
            'computer_mode' => ['sometimes', Rule::in(AttendancePolicyGroup::MODES)],
            'computer_limit' => ['sometimes', 'integer', 'between:1,3'],
            'require_day_note' => ['sometimes', 'boolean'],
            'checked_actions' => ['sometimes', 'array', 'min:1'],
            'checked_actions.*' => [Rule::in(self::ACTIONS)],
            'confirm_lockout' => ['sometimes', 'boolean'],
        ]);

        $network = $data['network_mode'] ?? $group->network_mode;
        $device = $data['device_mode'] ?? $group->device_mode;
        $staged = $group->staged_since;
        if (($network !== 'off' || $device !== 'off') && $staged === null) {
            $staged = now(); // the clock for "a day in flag first" starts when a rule first leaves "off"
        }

        foreach (['network_mode' => $network, 'device_mode' => $device] as $field => $mode) {
            if ($mode === 'block' && ($group->{$field} !== 'block') && ($staged === null || $staged->gt(now()->subDay()))) {
                throw ValidationException::withMessages([$field => ['Run this rule in “flag” for at least a day before blocking, so you can see who it would stop.']]);
            }
        }
        // Never lock the admin who saves the rule out of their own rule.
        if ($network === 'block' && $group->network_mode !== 'block' && $group->networks()->exists() && empty($data['confirm_lockout'])
            && AccessGuard::networkStatus($group, AccessGuard::clientIp($request)) !== 'inside') {
            throw ValidationException::withMessages(['network_mode' => ['Your current connection is not on this group’s allowed networks. Add it first, or confirm that you want to continue anyway.']]);
        }

        // The phone check has its own clock: a day in “flag” first, and a warning naming who it would stop.
        $phone = $data['phone_mode'] ?? $group->phone_mode;
        $phoneStaged = $group->phone_staged_since ?? ($phone !== 'off' ? now() : null);
        if ($phone === 'block' && $group->phone_mode !== 'block') {
            if ($phoneStaged === null || $phoneStaged->gt(now()->subDay())) {
                throw ValidationException::withMessages(['phone_mode' => ['Run the phone check in “flag” for at least a day before blocking, so you can see who it would stop.']]);
            }
            $stopped = $this->withoutPhone($group);
            if ($stopped !== [] && empty($data['confirm_lockout'])) {
                $names = implode(', ', array_slice($stopped, 0, 10)).(count($stopped) > 10 ? ' and '.(count($stopped) - 10).' more' : '');
                throw ValidationException::withMessages(['phone_mode' => ["Without an approved phone or an exemption these people could not check in: {$names}. Sort them out first, or confirm that you want to continue anyway."]]);
            }
        }

        // The work-computer check has its own clock too: a day in “flag” first, and a warning naming who it would stop.
        $computer = $data['computer_mode'] ?? $group->computer_mode;
        $computerStaged = $group->computer_staged_since ?? ($computer !== 'off' ? now() : null);
        if ($computer === 'block' && $group->computer_mode !== 'block') {
            if ($computerStaged === null || $computerStaged->gt(now()->subDay())) {
                throw ValidationException::withMessages(['computer_mode' => ['Run the work computer check in “flag” for at least a day before blocking, so you can see who it would stop.']]);
            }
            $stopped = $this->withoutPhone($group, 'computer');
            if ($stopped !== [] && empty($data['confirm_lockout'])) {
                $names = implode(', ', array_slice($stopped, 0, 10)).(count($stopped) > 10 ? ' and '.(count($stopped) - 10).' more' : '');
                throw ValidationException::withMessages(['computer_mode' => ["Without an approved work computer or an exemption these people could not check in or start work: {$names}. Sort them out first, or confirm that you want to continue anyway."]]);
            }
        }

        $changes = collect($data)->except('confirm_lockout')->all();
        $group->fill($changes + ['staged_since' => $staged, 'phone_staged_since' => $phoneStaged, 'computer_staged_since' => $computerStaged])->save();
        $this->audit($request, 'group_updated', "Group “{$group->name}”: network {$group->network_mode}, devices {$group->device_mode}, phone check {$group->phone_mode}, work computer check {$group->computer_mode}");

        return response()->json(['group' => $this->groupPayload($group->load('networks'))]);
    }

    public function deleteGroup(Request $request, AttendancePolicyGroup $group): JsonResponse
    {
        abort_if($group->is_default, 422, 'The default group cannot be deleted.');
        $name = $group->name;
        $group->delete(); // members fall back to the default group (nullOnDelete)
        $this->audit($request, 'group_deleted', "Group “{$name}” deleted");

        return response()->json(['ok' => true]);
    }

    public function setMembers(Request $request, AttendancePolicyGroup $group): JsonResponse
    {
        $data = $request->validate(['user_ids' => ['present', 'array'], 'user_ids.*' => ['integer', Rule::exists('users', 'id')->where('role', 'employee')]]);
        DB::transaction(function () use ($group, $data): void {
            AttendanceSchedule::query()->where('policy_group_id', $group->id)->whereNotIn('user_id', $data['user_ids'])->update(['policy_group_id' => null]);
            foreach ($data['user_ids'] as $id) {
                AttendanceSchedule::query()->updateOrCreate(['user_id' => $id], ['policy_group_id' => $group->is_default ? null : $group->id]);
            }
        });
        $this->audit($request, 'members_set', "Group “{$group->name}” now has ".count($data['user_ids']).' members');

        return response()->json(['ok' => true]);
    }

    public function addNetwork(Request $request, AttendancePolicyGroup $group): JsonResponse
    {
        $data = $request->validate(['label' => ['required', 'string', 'max:80'], 'cidr' => ['required', 'string', 'max:64']]);
        $cidr = $this->normaliseCidr($data['cidr']);
        $network = $group->networks()->create(['label' => trim($data['label']), 'cidr' => $cidr, 'created_by' => $request->user()->id]);
        $this->audit($request, 'network_added', "Network {$cidr} added to “{$group->name}”");

        return response()->json(['network' => $this->networkPayload($network)], 201);
    }

    public function deleteNetwork(Request $request, AttendanceNetwork $network): JsonResponse
    {
        $group = $network->group;
        $cidr = $network->cidr;
        // Without any network the rule stops nobody, which is easy to do without meaning to.
        if (! $request->boolean('confirm') && $group->network_mode !== 'off' && $group->networks()->count() === 1) {
            throw ValidationException::withMessages(['confirm' => "This is the last network of {$group->name}. Without it the network rule stops applying to anyone. Remove it anyway?"]);
        }
        $network->delete();
        $this->audit($request, 'network_removed', "Network {$cidr} removed from “{$group->name}”");

        return response()->json(['ok' => true]);
    }

    /** What a rule would have done to recent punches: the answer to "is it safe to turn this on?". */
    public function preview(Request $request, AttendancePolicyGroup $group): JsonResponse
    {
        $events = AttendanceEvent::query()->where('group_id', $group->id)->where('created_at', '>=', now()->subDays(7));

        return response()->json([
            'days' => 7,
            'punches' => (clone $events)->count(),
            'outside_network' => (clone $events)->where('network_status', 'outside')->count(),
            'unknown_network' => (clone $events)->where('network_status', 'unknown')->count(),
            'unregistered_devices' => (clone $events)->whereIn('device_status', ['unregistered', 'revoked'])->count(),
            'phone_verified' => (clone $events)->where('verification', 'verified')->count(),
            'phone_unverified' => (clone $events)->where('verification', 'unverified')->count(),
        ]);
    }

    /** Tests an address against a group's networks, without saving anything. */
    public function test(Request $request, AttendancePolicyGroup $group): JsonResponse
    {
        $data = $request->validate(['ip' => ['required', 'ip']]);

        return response()->json(['status' => AccessGuard::networkStatus($group, $data['ip'])]);
    }

    public function review(Request $request): JsonResponse
    {
        $status = $request->query('status', 'pending');
        // "All" includes the refused attempts, and "blocked" shows only them.
        $rows = AttendanceEvent::query()->with(['user:id,name,email', 'device', 'group:id,name', 'phone'])
            ->when($status === 'blocked', fn ($q) => $q->where('outcome', 'blocked'))
            ->when(! in_array($status, ['all', 'blocked'], true), fn ($q) => $q->where('review_status', $status)->where('outcome', 'accepted'))
            ->orderByDesc('id')->limit(200)->get();

        return response()->json(['events' => $rows->map(fn (AttendanceEvent $e) => [
            'id' => $e->id, 'action' => $e->action, 'outcome' => $e->outcome, 'at' => $e->created_at, 'ip' => $e->ip, 'network_status' => $e->network_status, 'device_status' => $e->device_status,
            'device' => $e->device?->label, 'device_id' => $e->device_id, 'reason' => $e->reason, 'day_note' => $e->day_note, 'review_status' => $e->review_status,
            'review_note' => $e->review_note, 'group' => $e->group?->name, 'employee' => ['id' => $e->user->id, 'name' => $e->user->name],
            'verification' => $e->verification, 'phone' => $e->phone?->label, 'attachment' => $e->attachment,
        ])->values()]);
    }

    public function decide(Request $request, AttendanceEvent $event, string $decision): JsonResponse
    {
        abort_unless(in_array($decision, ['approve', 'reject'], true), 404);
        $data = $request->validate(['note' => [$decision === 'reject' ? 'required' : 'nullable', 'string', 'max:500']]);
        abort_if($event->review_status !== 'pending', 422, 'This punch was already reviewed.');

        DB::transaction(function () use ($event, $decision, $data, $request): void {
            $event->forceFill(['review_status' => $decision === 'approve' ? 'approved' : 'rejected', 'reviewed_by' => $request->user()->id, 'reviewed_at' => now(), 'review_note' => $data['note'] ?? null])->save();
            if ($decision === 'approve' && $event->device && $event->device->approved_at === null) {
                $event->device->forceFill(['approved_at' => now(), 'revoked_at' => null])->save(); // approving the punch approves its browser
            }
        });
        $this->audit($request, 'review_'.$decision, ucfirst($decision).'d a '.$event->action.' punch by '.$event->user->name);

        return response()->json(['ok' => true]);
    }

    public function devices(Request $request): JsonResponse
    {
        $rows = AttendanceDevice::query()->with('user:id,name')
            ->when($request->query('user_id'), fn ($q, $id) => $q->where('user_id', $id))
            ->when($request->boolean('pending'), fn ($q) => $q->whereNull('approved_at')->whereNull('revoked_at'))
            ->orderByDesc('last_seen_at')->limit(300)->get();

        return response()->json(['devices' => $rows->map(fn (AttendanceDevice $d) => [
            'id' => $d->id, 'label' => $d->label, 'employee' => ['id' => $d->user->id, 'name' => $d->user->name],
            'state' => $d->revoked_at ? 'revoked' : ($d->approved_at ? 'approved' : 'pending'), 'first_seen_at' => $d->first_seen_at, 'last_seen_at' => $d->last_seen_at,
        ])->values()]);
    }

    public function approveDevice(Request $request, AttendanceDevice $device): JsonResponse
    {
        $device->forceFill(['approved_at' => now(), 'revoked_at' => null])->save();
        $this->audit($request, 'device_approved', "Approved {$device->label} for {$device->user->name}");

        return response()->json(['ok' => true]);
    }

    public function revokeDevice(Request $request, AttendanceDevice $device): JsonResponse
    {
        $device->forceFill(['revoked_at' => now()])->save();
        $this->audit($request, 'device_revoked', "Revoked {$device->label} for {$device->user->name}");

        return response()->json(['ok' => true]);
    }

    public function audits(): JsonResponse
    {
        return response()->json(['audits' => DB::table('attendance_access_audits')->leftJoin('users', 'users.id', '=', 'attendance_access_audits.actor_id')
            // Qualified: users has a created_at column too.
            ->orderByDesc('attendance_access_audits.id')->limit(100)->get(['attendance_access_audits.id', 'attendance_access_audits.action', 'attendance_access_audits.summary', 'attendance_access_audits.created_at', 'users.name as actor'])]);
    }

    // ---------------------------------------------------------------- helpers

    /** Accepts "203.0.113.7", "203.0.113.0/24" or IPv6 forms, and refuses ranges that would let the whole internet in. */
    private function normaliseCidr(string $input): string
    {
        $input = trim($input);
        [$ip, $bits] = array_pad(explode('/', $input, 2), 2, null);
        if (! filter_var($ip, FILTER_VALIDATE_IP)) {
            throw ValidationException::withMessages(['cidr' => ['Enter an IP address like 203.0.113.7 or a range like 203.0.113.0/24.']]);
        }
        $v6 = str_contains($ip, ':');
        $max = $v6 ? 128 : 32;
        $bits = $bits === null ? $max : $bits;
        if (! ctype_digit((string) $bits) || (int) $bits > $max) {
            throw ValidationException::withMessages(['cidr' => ['The range size after “/” is not valid.']]);
        }
        if ((int) $bits < ($v6 ? 32 : 16)) {
            throw ValidationException::withMessages(['cidr' => ['That range is too wide: it would allow a large part of the internet. Use a /16 or smaller (IPv4), or /32 or smaller (IPv6).']]);
        }
        if (! IpUtils::checkIp($ip, "{$ip}/{$bits}")) {
            throw ValidationException::withMessages(['cidr' => ['That range is not valid.']]);
        }

        return "{$ip}/{$bits}";
    }

    private function audit(Request $request, string $action, string $summary): void
    {
        if (Schema::hasTable('attendance_access_audits')) {
            DB::table('attendance_access_audits')->insert(['actor_id' => $request->user()->id, 'action' => $action, 'summary' => mb_substr($summary, 0, 300), 'created_at' => now()]);
        }
    }

    /** Active members who could not confirm a punch: no approved phone and no exemption. @return list<string> */
    private function withoutPhone(AttendancePolicyGroup $group, string $kind = 'phone'): array
    {
        $default = AttendancePolicyGroup::defaultGroup();
        $assigned = AttendanceSchedule::query()->whereNotNull('policy_group_id')->pluck('policy_group_id', 'user_id');
        $covered = AttendancePhone::query()->ofKind($kind)->usable()->pluck('user_id')
            ->merge(AttendancePhoneExemption::query()->where('kind', $kind)->active(AttendancePolicy::teamToday())->pluck('user_id'))->unique()->all();

        return User::query()->where('role', 'employee')->where('is_active', true)->whereNotIn('id', $covered)->orderBy('name')->get(['id', 'name'])
            ->filter(fn (User $u) => (int) ($assigned[$u->id] ?? $default->id) === $group->id)->pluck('name')->values()->all();
    }

    /** @return array<string, mixed> */
    private function groupPayload(AttendancePolicyGroup $g): array
    {
        return [
            'id' => $g->id, 'name' => $g->name, 'is_default' => $g->is_default, 'network_mode' => $g->network_mode, 'device_mode' => $g->device_mode,
            'device_limit' => $g->device_limit, 'require_day_note' => $g->require_day_note, 'checked_actions' => $g->checked_actions ?? AttendancePolicyGroup::DEFAULT_ACTIONS,
            'phone_mode' => $g->phone_mode, 'computer_mode' => $g->computer_mode, 'computer_limit' => (int) $g->computer_limit,
            'staged_since' => $g->staged_since, 'networks' => $g->networks->map(fn ($n) => $this->networkPayload($n))->values(),
        ];
    }

    /** @return array<string, mixed> */
    private function networkPayload(AttendanceNetwork $n): array
    {
        return ['id' => $n->id, 'label' => $n->label, 'cidr' => $n->cidr];
    }
}
