<?php

namespace App\Http\Controllers;

use App\Models\AttendanceRecord;
use App\Models\User;
use App\Models\WorkStatus;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** The employee's own "in a meeting" or "working outside the app" status, only while checked in. */
class WorkStatusController extends Controller
{
    public function show(Request $request): JsonResponse
    {
        return $this->state($request->user());
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'kind' => ['required', Rule::in(array_keys(WorkStatus::KINDS))],
            'minutes' => ['required', 'integer', Rule::in(WorkStatus::MINUTES)],
            'note' => ['nullable', 'string', 'max:150'],
        ]);
        $user = $request->user();
        if (! $this->checkedIn($user)) {
            throw ValidationException::withMessages(['kind' => 'Check in first. A status is only used while you are checked in.']);
        }
        $this->finish($user);
        WorkStatus::create(['user_id' => $user->id, 'kind' => $data['kind'], 'note' => $data['note'] ?? null, 'started_at' => now(), 'ends_at' => now()->addMinutes((int) $data['minutes'])]);

        return $this->state($user);
    }

    public function destroy(Request $request): JsonResponse
    {
        $this->finish($request->user());

        return $this->state($request->user());
    }

    private function finish(User $user): void
    {
        WorkStatus::query()->where('user_id', $user->id)->current()->update(['ended_at' => now()]);
    }

    private function checkedIn(User $user): bool
    {
        return AttendanceRecord::query()->where('user_id', $user->id)->whereNotNull('check_in_at')->whereNull('check_out_at')->exists();
    }

    private function state(User $user): JsonResponse
    {
        $checkedIn = $this->checkedIn($user);
        $current = $checkedIn ? WorkStatus::query()->where('user_id', $user->id)->current()->latest('id')->first() : null;

        return response()->json([
            'checked_in' => $checkedIn,
            'current' => $current?->payload(),
            'kinds' => collect(WorkStatus::KINDS)->map(fn (string $label, string $key): array => ['value' => $key, 'label' => $label])->values(),
            'minutes' => WorkStatus::MINUTES,
        ]);
    }
}
