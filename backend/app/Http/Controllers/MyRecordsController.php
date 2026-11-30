<?php

namespace App\Http\Controllers;

use App\Enums\Role;
use App\Models\Announcement;
use App\Models\AttendanceHoliday;
use App\Models\AuditLog;
use App\Models\EmployeeDocument;
use App\Models\EmployeeRequest;
use App\Models\LeaveRequest;
use App\Models\Notice;
use App\Models\PresenceCase;
use App\Models\User;
use App\Models\WorkStatus;
use App\Services\Attendance\AttendancePolicy;
use App\Services\MonitoringPolicy;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\Response;

/** The employee's own pages: what to answer, shared documents, the team calendar and what is recorded about them. */
class MyRecordsController extends Controller
{
    /** Everything waiting for this employee, for the home page. */
    public function home(Request $request): JsonResponse
    {
        $id = $request->user()->id;
        $unconfirmed = Announcement::query()->whereNull('archived_at')->where('requires_ack', true)
            ->whereDoesntHave('acknowledgements', fn ($q) => $q->where('user_id', $id));
        $open = EmployeeRequest::query()->where('user_id', $id)->whereNotIn('status', EmployeeRequest::CLOSED);

        return response()->json([
            'to_answer' => [
                'notices' => Notice::query()->where('user_id', $id)->whereNull('acknowledged_at')->count(),
                'questions' => PresenceCase::query()->where('user_id', $id)->whereIn('status', ['reminded', 'flagged'])->count(),
                'requests' => (clone $open)->where('status', 'needs_info')->count(),
                'policies' => $unconfirmed->count(),
            ],
            'open_requests' => (clone $open)->orderByDesc('updated_at')->limit(4)->get()->map(fn (EmployeeRequest $r): array => [
                'id' => $r->id, 'subject' => $r->subject, 'status' => $r->status, 'type_label' => config("requests.types.{$r->type}.label", $r->type),
            ])->values(),
            'announcements' => Announcement::query()->whereNull('archived_at')->orderByDesc('id')->limit(3)->get()
                ->map(fn (Announcement $a): array => ['id' => $a->id, 'title' => $a->title, 'kind' => $a->kind, 'published_at' => $a->created_at?->toIso8601String()])->values(),
        ]);
    }

    public function documents(Request $request): JsonResponse
    {
        $rows = EmployeeDocument::query()->where('user_id', $request->user()->id)->whereNotNull('shared_at')
            ->orderByDesc('period')->orderByDesc('shared_at')->orderByDesc('id')->get();

        return response()->json(['documents' => $rows->map(fn (EmployeeDocument $d): array => [
            'id' => $d->id, 'type' => $d->type, 'name' => $d->original_name, 'period' => $d->period, 'size_bytes' => $d->size,
            'shared_at' => $d->shared_at?->toIso8601String(),
        ])->values()]);
    }

    /** Only a shared document of the caller; any other id is a 404. */
    public function download(Request $request, int $document): Response
    {
        $doc = EmployeeDocument::query()->where('user_id', $request->user()->id)->whereNotNull('shared_at')->findOrFail($document);
        $disk = Storage::disk($doc->disk);
        abort_unless($disk->exists($doc->path), 404);
        AuditLog::record($request->user(), 'downloaded_document', $doc, $request);

        return $disk->response($doc->path, $doc->original_name, [
            'Content-Type' => $doc->mime,
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
        ], 'attachment');
    }

    /** Holidays, who is away (names and dates only, never the kind of leave or the reason) and whom to contact. */
    public function team(Request $request): JsonResponse
    {
        $today = AttendancePolicy::for($request->user())->today();
        $soon = date('Y-m-d', strtotime("{$today} +14 days"));

        $away = LeaveRequest::query()->with('user:id,name,is_active,role')->where('status', 'approved')
            ->whereDate('end_date', '>=', $today)->whereDate('start_date', '<=', $soon)
            ->where('user_id', '!=', $request->user()->id)->orderBy('start_date')->get()
            ->filter(fn (LeaveRequest $l): bool => $l->user !== null && $l->user->is_active && $l->user->role === Role::Employee);

        return response()->json([
            'today' => $today,
            'holidays' => AttendanceHoliday::query()->whereDate('date', '>=', $today)->orderBy('date')->limit(20)->get()
                ->map(fn (AttendanceHoliday $h): array => ['date' => $h->date->toDateString(), 'name' => $h->name])->values(),
            'away' => $away->map(fn (LeaveRequest $l): array => [
                'name' => $l->user->name, 'from' => $l->start_date->toDateString(), 'to' => $l->end_date->toDateString(), 'half_day' => (bool) $l->half_day,
            ])->values(),
            // Who says they are in a meeting or working elsewhere right now. Never their note.
            'busy' => WorkStatus::query()->with('user:id,name,is_active')->current()->where('user_id', '!=', $request->user()->id)->orderBy('ends_at')->get()
                ->filter(fn (WorkStatus $s): bool => (bool) $s->user?->is_active)
                ->map(fn (WorkStatus $s): array => ['name' => $s->user->name, 'label' => WorkStatus::KINDS[$s->kind] ?? $s->kind, 'until' => $s->ends_at->toIso8601String()])->values(),
            'contacts' => User::query()->where('role', Role::Admin->value)->where('is_active', true)->orderBy('name')->get(['name', 'email'])
                ->map(fn (User $u): array => ['name' => $u->name, 'email' => $u->email, 'role' => 'Administrator'])->values(),
        ]);
    }

    /** What is recorded about me: the notice itself (the single source) and how much is stored. No contents. */
    public function data(Request $request, MonitoringPolicy $policy): JsonResponse
    {
        $user = $request->user();
        $consent = $policy->consentFor($user);

        $stored = collect([
            ['Sign-ins and work activity', 'employee_activity_logs', 'employee_id', null],
            ['Work sessions', 'work_sessions', 'employee_id', 'started_at'],
            ['Browser tab history records', 'browser_history_events', 'user_id', 'occurred_at'],
            ['Work snapshots', 'work_snapshots', 'user_id', 'captured_at'],
            ['Attendance days', 'attendance_records', 'user_id', 'work_date'],
            ['Check-in details (network and browser)', 'attendance_events', 'user_id', null],
            ['Attendance phones (a public key and the phone type, never a fingerprint or face)', 'attendance_phones', 'user_id', null],
            ['Presence questions', 'presence_cases', 'user_id', 'work_date'],
        ])->map(function (array $row) use ($user): array {
            [$label, $table, $column, $dated] = $row;
            $query = DB::table($table)->where($column, $user->id);

            return [
                'label' => $label, 'count' => (clone $query)->count(),
                'oldest' => $dated ? substr((string) (clone $query)->min($dated), 0, 10) ?: null : null,
                'newest' => $dated ? substr((string) (clone $query)->max($dated), 0, 10) ?: null : null,
            ];
        });

        return response()->json([
            'policy' => $policy->disclosure(),
            'consent' => $consent ? ['version' => $consent->policy_version, 'accepted_at' => $consent->accepted_at?->toIso8601String()] : null,
            'stored' => $stored->values(),
        ]);
    }
}
