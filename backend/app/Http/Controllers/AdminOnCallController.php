<?php

namespace App\Http\Controllers;

use App\Models\OnCallShift;
use App\Services\Support\OnCall;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/** The on-call rota of our own team. Administrators only; agencies never see it. */
class AdminOnCallController extends Controller
{
    public function index(OnCall $onCall): JsonResponse
    {
        $shifts = OnCallShift::query()->with('user:id,name')->where('ends_at', '>', now()->subDay())->orderBy('starts_at')->orderBy('id')->limit(200)->get();

        return response()->json([
            'now' => $onCall->now()->map(fn ($u): array => ['id' => $u->id, 'name' => $u->name])->values(),
            'shifts' => $shifts->map(fn (OnCallShift $s): array => $this->present($s))->values(),
            'people' => $onCall->candidates()->map(fn ($u): array => ['id' => $u->id, 'name' => $u->name])->values(),
            'fallback' => 'With nobody on shift, the managers are told.',
        ]);
    }

    public function store(Request $request, OnCall $onCall): JsonResponse
    {
        $data = $request->validate([
            'user_id' => ['required', 'integer'],
            'starts_at' => ['required', 'date'],
            'ends_at' => ['required', 'date', 'after:starts_at'],
            'note' => ['nullable', 'string', 'max:200'],
        ]);
        if (! $onCall->candidates()->contains('id', (int) $data['user_id'])) {
            throw ValidationException::withMessages(['user_id' => 'This person cannot be put on call.']);
        }
        if (CarbonImmutable::parse($data['starts_at'])->diffInDays(CarbonImmutable::parse($data['ends_at']), true) > 31) {
            throw ValidationException::withMessages(['ends_at' => 'A shift can be at most 31 days long.']);
        }
        $shift = OnCallShift::create($data + ['created_by' => $request->user()->id]);

        return response()->json(['shift' => $this->present($shift->load('user:id,name'))], 201);
    }

    public function destroy(int $shift): JsonResponse
    {
        OnCallShift::query()->findOrFail($shift)->delete();

        return response()->json(['ok' => true]);
    }

    /** @return array<string, mixed> */
    private function present(OnCallShift $s): array
    {
        return [
            'id' => $s->id, 'user' => ['id' => $s->user_id, 'name' => $s->user?->name], 'starts_at' => $s->starts_at->toIso8601String(),
            'ends_at' => $s->ends_at->toIso8601String(), 'note' => $s->note, 'active' => $s->starts_at->isPast() && $s->ends_at->isFuture(),
        ];
    }
}
