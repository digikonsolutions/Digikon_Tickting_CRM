<?php

namespace App\Http\Controllers;

use App\Enums\Role;
use App\Models\Notice;
use App\Models\NoticeReply;
use App\Models\PresenceCase;
use App\Models\User;
use App\Models\WorkStatus;
use App\Notifications\PresenceNotice;
use App\Services\Presence;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Presence questions and formal notices. An employee sees their own, explains and replies; administrators decide.
 * A notice is only ever issued by an administrator.
 */
class PresenceController extends Controller
{
    public function __construct(private Presence $presence) {}

    /* ------------------------------------------------------------- employee */

    public function mine(Request $request): JsonResponse
    {
        $id = $request->user()->id;
        $cases = PresenceCase::query()->where('user_id', $id)->whereIn('status', PresenceCase::VISIBLE)->orderByDesc('work_date')->orderByDesc('id')->limit(100)->get();
        $notices = Notice::query()->where('user_id', $id)->with(['issuer:id,name', 'replies'])->orderByDesc('id')->limit(100)->get();

        return response()->json([
            'cases' => $cases->map(fn (PresenceCase $c): array => $this->casePayload($c))->values(),
            'notices' => $notices->map(fn (Notice $n): array => $this->noticePayload($n))->values(),
        ]);
    }

    public function explain(Request $request, int $id): JsonResponse
    {
        $case = PresenceCase::query()->where('user_id', $request->user()->id)->whereIn('status', PresenceCase::VISIBLE)->findOrFail($id);
        if (! in_array($case->status, ['reminded', 'flagged'], true)) {
            throw ValidationException::withMessages(['explanation' => 'This one was already answered.']);
        }
        $data = $request->validate(['explanation' => ['required', 'string', 'min:3', 'max:2000']]);
        $case->update(['status' => 'explained', 'explanation' => $data['explanation'], 'explained_at' => now()]);

        return response()->json(['case' => $this->casePayload($case->fresh())]);
    }

    public function acknowledge(Request $request, int $id): JsonResponse
    {
        $notice = Notice::query()->where('user_id', $request->user()->id)->findOrFail($id);
        $notice->acknowledged_at ??= now();
        $notice->save();

        return response()->json(['notice' => $this->noticePayload($notice->load(['issuer:id,name', 'replies']))]);
    }

    public function replyMine(Request $request, int $id): JsonResponse
    {
        $notice = Notice::query()->where('user_id', $request->user()->id)->findOrFail($id);
        $this->addReply($request, $notice, fromAdmin: false);
        if ($notice->issuer?->is_active) {
            $this->tell($notice->issuer, 'A notice has a reply', "{$request->user()->name}: {$notice->subject}", '/admin/presence');
        }

        return response()->json(['notice' => $this->noticePayload($notice->load(['issuer:id,name', 'replies']))], 201);
    }

    /* --------------------------------------------------------------- admin */

    public function cases(Request $request): JsonResponse
    {
        $filters = $request->validate(['status' => ['sometimes', Rule::in(['to_decide', 'observed', 'closed', 'all'])]]);
        // While only observing there is nothing to decide, so the observed cases are what is shown first.
        $status = $filters['status'] ?? ($this->presence->mode() === 'observe' ? 'observed' : 'to_decide');
        $rows = PresenceCase::query()->with('user:id,name')
            ->when($status === 'to_decide', fn ($q) => $q->whereIn('status', ['reminded', 'flagged', 'explained']))
            ->when($status === 'observed', fn ($q) => $q->where('status', 'observed'))
            ->when($status === 'closed', fn ($q) => $q->whereIn('status', ['accepted', 'corrected', 'noticed', 'cleared']))
            ->orderByRaw("case when status = 'explained' then 0 when status = 'flagged' then 1 else 2 end")
            ->orderByDesc('work_date')->orderByDesc('id')->limit(200)->get();

        return response()->json([
            'mode' => $this->presence->mode(), 'status' => $status, 'cases' => $rows->map(fn (PresenceCase $c): array => $this->casePayload($c, forAdmin: true))->values(),
            // What people said about themselves today, so quiet time can be read fairly.
            'statuses' => WorkStatus::query()->with('user:id,name')->where('started_at', '>=', now()->subDay())->orderByDesc('id')->limit(100)->get()
                ->map(fn (WorkStatus $s): array => $s->payload() + ['id' => $s->id, 'employee' => $s->user?->name, 'from' => $s->started_at?->toIso8601String(), 'ended_at' => $s->ended_at?->toIso8601String()])->values(),
        ]);
    }

    public function decide(Request $request, int $id): JsonResponse
    {
        $case = PresenceCase::query()->with('user')->findOrFail($id);
        if (! in_array($case->status, ['reminded', 'flagged', 'explained'], true)) {
            throw ValidationException::withMessages(['decision' => 'There is nothing to decide on this one.']);
        }
        $data = $request->validate([
            'decision' => ['required', Rule::in(['accepted', 'corrected', 'noticed'])],
            'note' => ['nullable', 'string', 'max:2000'],
            'subject' => ['required_if:decision,noticed', 'nullable', 'string', 'min:3', 'max:150'],
            'body' => ['required_if:decision,noticed', 'nullable', 'string', 'min:10', 'max:5000'],
        ]);
        if ($data['decision'] === 'noticed' && $case->explained_at === null) {
            $hours = (int) config('presence.explain_hours', 48);
            if (($case->flagged_at ?? $case->first_seen_at)->greaterThan(now()->subHours($hours))) {
                throw ValidationException::withMessages(['decision' => "Wait for the explanation: a notice can be issued once the employee answered, or {$hours} hours after the flag."]);
            }
        }

        DB::transaction(function () use ($case, $data, $request): void {
            $case->update(['status' => $data['decision'], 'decided_by' => $request->user()->id, 'decided_at' => now(), 'decision_note' => $data['note'] ?? null]);
            if ($data['decision'] === 'noticed') {
                Notice::create(['user_id' => $case->user_id, 'presence_case_id' => $case->id, 'issued_by' => $request->user()->id, 'subject' => $data['subject'], 'body' => $data['body']]);
            }
        });
        if ($case->user) {
            $words = ['accepted' => 'Your attendance question was closed', 'corrected' => 'Your attendance was corrected', 'noticed' => 'You have received a notice'];
            $this->tell($case->user, $words[$data['decision']], Presence::KINDS[$case->kind] ?? $case->kind, '/my-work/notices');
        }

        return response()->json(['case' => $this->casePayload($case->fresh('user'), forAdmin: true)]);
    }

    public function notices(): JsonResponse
    {
        $rows = Notice::query()->with(['user:id,name', 'issuer:id,name', 'replies'])->orderByDesc('id')->limit(200)->get();

        return response()->json([
            'notices' => $rows->map(fn (Notice $n): array => $this->noticePayload($n, forAdmin: true))->values(),
            'employees' => User::query()->where('role', Role::Employee->value)->where('is_active', true)->orderBy('name')->get(['id', 'name'])->map(fn ($u): array => ['id' => $u->id, 'name' => $u->name])->values(),
        ]);
    }

    public function issue(Request $request): JsonResponse
    {
        $data = $request->validate([
            'user_id' => ['required', 'integer'],
            'subject' => ['required', 'string', 'min:3', 'max:150'],
            'body' => ['required', 'string', 'min:10', 'max:5000'],
        ]);
        $employee = User::query()->where('role', Role::Employee->value)->where('is_active', true)->find($data['user_id']);
        if ($employee === null) {
            throw ValidationException::withMessages(['user_id' => 'Choose an active employee.']);
        }
        $notice = Notice::create([...$data, 'issued_by' => $request->user()->id]);
        $this->tell($employee, 'You have received a notice', $notice->subject, '/my-work/notices');

        return response()->json(['notice' => $this->noticePayload($notice->load(['user:id,name', 'issuer:id,name', 'replies']), forAdmin: true)], 201);
    }

    public function reply(Request $request, int $id): JsonResponse
    {
        $notice = Notice::query()->with('user')->findOrFail($id);
        $this->addReply($request, $notice, fromAdmin: true);
        if ($notice->user) {
            $this->tell($notice->user, 'A notice has a reply', $notice->subject, '/my-work/notices');
        }

        return response()->json(['notice' => $this->noticePayload($notice->load(['issuer:id,name', 'replies']), forAdmin: true)], 201);
    }

    /* -------------------------------------------------------------- helpers */

    private function addReply(Request $request, Notice $notice, bool $fromAdmin): void
    {
        $data = $request->validate(['body' => ['required', 'string', 'min:2', 'max:5000']]);
        NoticeReply::create(['notice_id' => $notice->id, 'user_id' => $request->user()->id, 'from_admin' => $fromAdmin, 'body' => $data['body']]);
        $notice->touch();
    }

    private function tell(User $user, string $title, string $body, string $path): void
    {
        rescue(fn () => $user->notifyNow(new PresenceNotice(['title' => $title, 'body' => $body, 'url_path' => $path, 'action_text' => 'Open'])));
    }

    /** @return array<string, mixed> */
    private function casePayload(PresenceCase $case, bool $forAdmin = false): array
    {
        $payload = [
            'id' => $case->id, 'work_date' => $case->work_date?->toDateString(), 'kind' => $case->kind, 'kind_label' => Presence::KINDS[$case->kind] ?? $case->kind,
            'status' => $case->status, 'evidence' => $case->evidence, 'first_seen_at' => $case->first_seen_at?->toIso8601String(),
            'flagged_at' => $case->flagged_at?->toIso8601String(), 'explanation' => $case->explanation,
            'explained_at' => $case->explained_at?->toIso8601String(), 'decision_note' => $case->decision_note,
            'decided_at' => $case->decided_at?->toIso8601String(),
        ];

        return $forAdmin ? $payload + ['employee' => $case->user ? ['id' => $case->user->id, 'name' => $case->user->name] : null] : $payload;
    }

    /** @return array<string, mixed> */
    private function noticePayload(Notice $notice, bool $forAdmin = false): array
    {
        $payload = [
            'id' => $notice->id, 'subject' => $notice->subject, 'body' => $notice->body, 'issued_by' => $notice->issuer?->name,
            'created_at' => $notice->created_at?->toIso8601String(), 'acknowledged_at' => $notice->acknowledged_at?->toIso8601String(),
            'replies' => $notice->replies->map(fn (NoticeReply $r): array => ['id' => $r->id, 'from_admin' => $r->from_admin, 'body' => $r->body, 'created_at' => $r->created_at?->toIso8601String()])->values(),
        ];

        return $forAdmin ? $payload + ['employee' => $notice->user ? ['id' => $notice->user->id, 'name' => $notice->user->name] : null] : $payload;
    }
}
