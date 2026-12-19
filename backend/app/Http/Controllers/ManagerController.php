<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\User;
use App\Services\Manager\ManagerDay;
use App\Services\Manager\ManagerFigures;
use App\Services\Payroll\SalaryStatement;
use App\Services\Support\StaffCapability;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** The manager's own day and week, and the admin's view of every manager (App\Services\Manager\ManagerDay). */
class ManagerController extends Controller
{
    public function __construct(private ManagerDay $days) {}

    public function day(Request $request): JsonResponse
    {
        return response()->json($this->days->day($this->ownScreen($request), $this->date($request)));
    }

    public function week(Request $request): JsonResponse
    {
        return $this->weekOf($this->ownScreen($request), $this->date($request));
    }

    /** Salaries of the manager's own team, fetched only when asked for. Every look is recorded, person by person. */
    public function salaries(Request $request, SalaryStatement $statements): JsonResponse
    {
        $manager = $this->ownScreen($request);
        $people = $this->days->salaries($manager, $statements);
        foreach ($this->days->team($manager->id) as $assignment) {
            AuditLog::record($manager, 'viewed_team_salary', $assignment->employee, $request);
        }

        return response()->json(['people' => $people]);
    }

    public function overview(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'page' => ['sometimes', 'integer', 'min:1'], 'per_page' => ['sometimes', 'integer', 'in:10,25,50'],
            'search' => ['sometimes', 'string', 'max:100'], 'agency' => ['sometimes', 'string', 'max:100'],
            'workload' => ['sometimes', 'in:attention,balanced'], 'team_size' => ['sometimes', 'in:small,medium,large'],
            'attention_only' => ['sometimes', 'boolean'], 'sort' => ['sometimes', 'in:attention,workload,name,team'],
        ]);

        return response()->json($this->days->overview($this->date($request), $filters));
    }

    public function managerDay(Request $request, int $manager): JsonResponse
    {
        return response()->json($this->days->day($this->manager($manager), $this->date($request)));
    }

    public function managerWeek(Request $request, int $manager): JsonResponse
    {
        return $this->weekOf($this->manager($manager), $this->date($request));
    }

    /** Every manager's figures for the week holding the date, side by side and unranked. */
    public function figures(Request $request, ManagerFigures $figures): JsonResponse
    {
        $date = $this->date($request);
        $monday = $date->startOfWeek(CarbonImmutable::MONDAY);
        $managers = User::query()->whereIn('id', DB::table('agency_profiles')->whereNotNull('account_manager_id')->select('account_manager_id'))->orderBy('name')->get();

        return response()->json([
            'date' => $date->toDateString(),
            'today' => $this->days->today()->toDateString(),
            'from' => $monday->toDateString(),
            'managers' => $managers->map(fn (User $manager): array => [
                'manager' => ['id' => $manager->id, 'name' => $manager->name, 'photo_url' => $manager->photoUrl()],
                'figures' => $figures->week($manager, $date),
            ])->all(),
        ]);
    }

    /** The days of the week, with how it went underneath. */
    private function weekOf(User $manager, CarbonImmutable $date): JsonResponse
    {
        return response()->json([...$this->days->week($manager, $date), 'figures' => app(ManagerFigures::class)->week($manager, $date)]);
    }

    private function ownScreen(Request $request): User
    {
        abort_unless(StaffCapability::managesAgencies($request->user()), 404);

        return $request->user();
    }

    /** Someone the admin can open: an agency's account manager, or a person holding the permission. */
    private function manager(int $id): User
    {
        $user = User::query()->findOrFail($id);
        abort_unless(StaffCapability::managesAgencies($user) || DB::table('agency_profiles')->where('account_manager_id', $id)->exists(), 404);

        return $user;
    }

    private function date(Request $request): CarbonImmutable
    {
        $data = $request->validate(['date' => ['sometimes', 'date_format:Y-m-d', 'after:2000-01-01', 'before:2100-01-01']]);

        return isset($data['date']) ? CarbonImmutable::createFromFormat('!Y-m-d', $data['date'], config('app.timezone')) : $this->days->today();
    }
}
