<?php

namespace App\Http\Controllers;

use App\Enums\Role;
use App\Models\BonusRecommendation;
use App\Models\EmployeeReviewDraft;
use App\Models\User;
use App\Services\Performance\BonusAdvice;
use App\Services\Performance\Reviews;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Employee performance reviews for administrators: the month's scorecards, an AI draft about the numbers, the human review that
 * becomes admin feedback, and bonus advice that an administrator decides. Off unless config/performance.php says so.
 */
class AdminPerformanceController extends Controller
{
    private const PERIOD = ['sometimes', 'string', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/'];

    public function __construct(private Reviews $reviews, private BonusAdvice $bonus)
    {
        abort_unless($reviews->enabled(), 404);
    }

    public function index(Request $request): JsonResponse
    {
        $period = $this->period($request);
        $employees = User::query()->where('role', Role::Employee->value)->where('is_active', true)->orderBy('name')->limit(300)->get(['id', 'name', 'created_at']);
        $drafts = EmployeeReviewDraft::query()->where('period', $period)->pluck('status', 'user_id');
        $bonus = BonusRecommendation::query()->where('period', $period)->get()->keyBy('user_id');

        $rows = $employees->map(function (User $e) use ($period, $drafts, $bonus): array {
            $card = $this->reviews->card($e, $period);

            return [
                'id' => $e->id, 'name' => $e->name, 'score' => $card['score'], 'confidence' => $card['confidence'], 'points' => $card['points'], 'note' => $card['note'],
                'review' => $drafts[$e->id] ?? null, 'bonus' => isset($bonus[$e->id]) ? ['label' => $bonus[$e->id]->label, 'decision' => $bonus[$e->id]->decision] : null,
            ];
        })->values();
        $scored = $rows->whereNotNull('score');

        return response()->json([
            'period' => $period,
            'employees' => $rows,
            // How the scores are spread, to judge whether the weights treat people fairly.
            'summary' => [
                'scored' => $scored->count(), 'not_scored' => $rows->count() - $scored->count(),
                'average' => $scored->isEmpty() ? null : (int) round($scored->avg('score')), 'lowest' => $scored->min('score'), 'highest' => $scored->max('score'),
                'by_confidence' => ['high' => $rows->where('confidence', 'high')->count(), 'medium' => $rows->where('confidence', 'medium')->count(), 'low' => $rows->where('confidence', 'low')->count(), 'none' => $rows->where('confidence', 'none')->count()],
            ],
            'ai_available' => $this->reviews->aiAvailable(),
        ]);
    }

    public function show(Request $request, int $employee): JsonResponse
    {
        return response()->json($this->detail($this->employee($employee), $this->period($request)));
    }

    public function draft(Request $request, int $employee): JsonResponse
    {
        $user = $this->employee($employee);
        $period = $this->period($request);
        $result = $this->reviews->draft($request->user(), $user, $period);

        return response()->json(['message' => $result['message']] + $this->detail($user, $period));
    }

    public function review(Request $request, int $employee): JsonResponse
    {
        $data = $request->validate([
            'strengths' => ['present', 'array', 'max:6'], 'strengths.*' => ['string', 'max:300'],
            'concerns' => ['present', 'array', 'max:6'], 'concerns.*' => ['string', 'max:300'],
            'suggestions' => ['present', 'array', 'max:6'], 'suggestions.*' => ['string', 'max:300'],
            'goals' => ['nullable', 'string', 'max:1000'],
        ]);
        $user = $this->employee($employee);
        $period = $this->period($request);
        $this->reviews->saveReview($request->user(), $user, $period, ['goals' => (string) ($data['goals'] ?? '')] + array_intersect_key($data, array_flip(['strengths', 'concerns', 'suggestions'])));

        return response()->json($this->detail($user, $period));
    }

    public function publish(Request $request, int $employee): JsonResponse
    {
        $data = $request->validate(['rating' => ['required', 'integer', 'between:1,5']]);
        $user = $this->employee($employee);
        $period = $this->period($request);
        $this->reviews->publish($request->user(), $user, $period, (int) $data['rating']);

        return response()->json($this->detail($user, $period));
    }

    public function decide(Request $request, int $employee): JsonResponse
    {
        $data = $request->validate(['decision' => ['required', Rule::in(['approved', 'declined'])], 'note' => ['nullable', 'string', 'max:500']]);
        $user = $this->employee($employee);
        $period = $this->period($request);
        $this->reviews->decide($request->user(), $user, $period, $data['decision'], $data['note'] ?? null);

        return response()->json($this->detail($user, $period));
    }

    /** @return array<string, mixed> */
    private function detail(User $employee, string $period): array
    {
        $card = $this->reviews->card($employee, $period);
        $advice = $this->bonus->advise($employee, $period, $card);
        $row = $this->bonus->store($employee, $period, $advice);
        $draft = EmployeeReviewDraft::query()->where('user_id', $employee->id)->where('period', $period)->first();

        return [
            'employee' => ['id' => $employee->id, 'name' => $employee->name],
            'card' => $card,
            'trend' => $this->reviews->trend($employee, $period),
            'bonus' => [
                'label' => $row->label, 'reasons' => $row->reasons, 'tier' => $row->tier, 'suggested_amount_minor' => $row->suggested_amount_minor, 'currency' => $row->currency,
                'decision' => $row->decision, 'note' => $row->note, 'decided_at' => $row->decided_at?->toIso8601String(), 'policy_version' => $row->policy_version,
            ],
            'review' => $draft === null ? null : ['status' => $draft->status, 'ai_draft' => $draft->ai_draft, 'edited' => $draft->edited, 'published_at' => $draft->published_at?->toIso8601String()],
            'ai_available' => $this->reviews->aiAvailable(),
        ];
    }

    private function employee(int $id): User
    {
        return User::query()->where('role', Role::Employee->value)->findOrFail($id);
    }

    private function period(Request $request): string
    {
        $data = $request->validate(['period' => self::PERIOD]);

        return $data['period'] ?? CarbonImmutable::now(config('app.timezone'))->subMonthNoOverflow()->format('Y-m');
    }
}
