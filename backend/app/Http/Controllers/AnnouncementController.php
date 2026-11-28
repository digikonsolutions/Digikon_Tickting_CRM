<?php

namespace App\Http\Controllers;

use App\Enums\Role;
use App\Models\Announcement;
use App\Models\AnnouncementAcknowledgement;
use App\Models\User;
use App\Notifications\AnnouncementNotice;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Announcements and policies for employees. A published text is never edited (publish a new one and archive the old),
 * so a confirmation always refers to exactly what the person read.
 */
class AnnouncementController extends Controller
{
    /* ------------------------------------------------------------- employee */

    public function mine(Request $request): JsonResponse
    {
        $id = $request->user()->id;
        $rows = Announcement::query()->whereNull('archived_at')->orderByDesc('id')->limit(100)
            ->with(['acknowledgements' => fn ($q) => $q->where('user_id', $id)])->get();

        return response()->json(['announcements' => $rows->map(fn (Announcement $a): array => $this->payload($a) + [
            'acknowledged_at' => $a->acknowledgements->first()?->acknowledged_at?->toIso8601String(),
        ])->values()]);
    }

    public function acknowledge(Request $request, int $id): JsonResponse
    {
        $row = Announcement::query()->whereNull('archived_at')->findOrFail($id);
        if (! $row->requires_ack) {
            throw ValidationException::withMessages(['announcement' => 'This one needs no confirmation.']);
        }
        $ack = AnnouncementAcknowledgement::query()->firstOrCreate(['announcement_id' => $row->id, 'user_id' => $request->user()->id], ['acknowledged_at' => now()]);

        return response()->json(['acknowledged_at' => $ack->acknowledged_at?->toIso8601String()]);
    }

    /* --------------------------------------------------------------- admin */

    public function index(): JsonResponse
    {
        $employees = $this->employees()->pluck('id');
        $rows = Announcement::query()->orderByRaw('case when archived_at is null then 0 else 1 end')->orderByDesc('id')->limit(200)
            ->withCount(['acknowledgements' => fn ($q) => $q->whereIn('user_id', $employees)])->get();

        return response()->json(['announcements' => $rows->map(fn (Announcement $a): array => $this->payload($a) + [
            'confirmed' => (int) $a->acknowledgements_count, 'employees' => $employees->count(),
        ])->values()]);
    }

    /** Who confirmed and who has not. */
    public function show(int $id): JsonResponse
    {
        $row = Announcement::query()->findOrFail($id);
        $acks = $row->acknowledgements()->get()->keyBy('user_id');
        $people = User::query()->where('role', Role::Employee->value)
            ->where(fn ($q) => $q->where('is_active', true)->orWhereIn('id', $acks->keys()))->orderBy('name')->get(['id', 'name', 'is_active']);

        return response()->json([
            'announcement' => $this->payload($row),
            'people' => $people->map(fn (User $u): array => ['id' => $u->id, 'name' => $u->name, 'acknowledged_at' => $acks->get($u->id)?->acknowledged_at?->toIso8601String()])->values(),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'kind' => ['required', Rule::in(['announcement', 'policy'])],
            'title' => ['required', 'string', 'min:3', 'max:150'],
            'body' => ['required', 'string', 'min:5', 'max:20000'],
            'requires_ack' => ['sometimes', 'boolean'],
        ]);
        $row = Announcement::create([...$data, 'requires_ack' => $data['kind'] === 'policy' || ($data['requires_ack'] ?? false), 'created_by' => $request->user()->id]);

        foreach ($this->employees()->get() as $employee) {
            rescue(fn () => $employee->notifyNow(new AnnouncementNotice([
                'title' => $row->kind === 'policy' ? 'New policy to read' : 'New announcement', 'body' => $row->title,
                'url_path' => '/my-work/announcements', 'action_text' => 'Read it',
            ])));
        }

        return response()->json(['announcement' => $this->payload($row)], 201);
    }

    public function archive(int $id): JsonResponse
    {
        $row = Announcement::query()->findOrFail($id);
        $row->archived_at ??= now();
        $row->save();

        return response()->json(['announcement' => $this->payload($row)]);
    }

    private function employees()
    {
        return User::query()->where('role', Role::Employee->value)->where('is_active', true);
    }

    /** @return array<string, mixed> */
    private function payload(Announcement $row): array
    {
        return [
            'id' => $row->id, 'kind' => $row->kind, 'title' => $row->title, 'body' => $row->body, 'requires_ack' => $row->requires_ack,
            'published_at' => $row->created_at?->toIso8601String(), 'archived_at' => $row->archived_at?->toIso8601String(),
        ];
    }
}
