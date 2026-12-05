<?php

namespace App\Http\Controllers;

use App\Enums\Role;
use App\Models\AdAccount;
use App\Models\AdReport;
use App\Models\Agency;
use App\Models\TeamList;
use App\Models\User;
use App\Notifications\AdReportReady;
use App\Services\Ads\AdAccounts;
use App\Services\Ads\AdMonthlyTasks;
use App\Services\Team\TeamAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\Rule;

/** The team's side: every agency's ad accounts, their monthly results and the monthly tasks. */
class StaffAdsController extends Controller
{
    public function __construct(private AdAccounts $ads, private TeamAccess $access) {}

    public function index(Request $request): JsonResponse
    {
        $this->guard($request);
        $accounts = AdAccount::query()->with('agency', 'reports')->orderBy('agency_id')->orderBy('id')->get();
        // Where monthly tasks can go: the lists of spaces this person leads.
        $lists = TeamList::query()->whereNull('archived_at')->whereIn('team_space_id', $this->access->ledSpaceIds($request->user()))
            ->whereHas('space', fn ($q) => $q->whereNull('archived_at'))->with('space')->get();

        return response()->json([
            'accounts' => $accounts->map(fn (AdAccount $a): array => $this->payload($a))->all(),
            'agencies' => Agency::query()->where('status', 'active')->orderBy('name')->get(['id', 'name']),
            'lists' => $lists->map(fn (TeamList $l): array => ['id' => $l->id, 'name' => $l->space->name.': '.$l->name])->values()->all(),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $this->guard($request);
        $agencyId = (int) $request->input('agency_id');
        $data = $request->validate(['agency_id' => ['required', 'integer', 'exists:agencies,id'], ...$this->ads->rules($agencyId)]);
        $account = AdAccount::create([...$this->ads->clean($data), 'created_by_id' => $request->user()->id]);

        return response()->json(['account' => $this->payload($account)], 201);
    }

    public function update(Request $request, AdAccount $account): JsonResponse
    {
        $this->guard($request);
        $rules = collect($this->ads->rules($account->agency_id))->map(fn (array $r): array => ['sometimes', ...$r])->all();
        $data = $request->validate([...$rules, 'access_status' => ['sometimes', Rule::in(array_keys(AdAccount::ACCESS))]]);
        $account->update($this->ads->clean($data));

        return response()->json(['account' => $this->payload($account)]);
    }

    /** Saves a month's figures. A published report stays published when corrected. */
    public function saveReport(Request $request, AdAccount $account, string $month): JsonResponse
    {
        $this->guard($request);
        abort_if($month > now(config('support.timezone'))->format('Y-m'), 422, 'That month has not started.');
        $figure = ['nullable', 'integer', 'min:0', 'max:999999999999'];
        $data = $request->validate([
            'spend' => ['required', 'numeric', 'min:0', 'max:999999999'],
            ...array_fill_keys(AdReport::FIGURES, $figure),
            'summary' => ['nullable', 'string', 'max:5000'],
            'next_steps' => ['nullable', 'string', 'max:5000'],
        ]);
        $report = $account->reports()->updateOrCreate(['month' => $month], [...$data, 'author_id' => $request->user()->id]);

        return response()->json(['report' => $this->ads->report($report->fresh())]);
    }

    public function publish(Request $request, AdReport $report): JsonResponse
    {
        $this->guard($request);
        if ($report->published_at === null) {
            $report->update(['published_at' => now()]);
            $account = $report->account;
            $owners = User::query()->where('agency_id', $account->agency_id)->where('role', Role::AgencyOwner->value)->where('is_active', true)->get();
            rescue(fn () => Notification::send($owners, new AdReportReady([
                'title' => 'Your ad results are ready',
                'body' => 'The results for '.date('F Y', strtotime($report->month.'-01'))." of \"{$account->name}\" can be read now.",
                'url_path' => '/agency/ads',
                'action_text' => 'See the results',
            ])));
        }

        return response()->json(['report' => $this->ads->report($report)]);
    }

    public function monthlyTasks(Request $request, AdAccount $account, AdMonthlyTasks $monthly): JsonResponse
    {
        $this->guard($request);
        $data = $request->validate(['list_id' => ['required', 'integer']]);
        $list = TeamList::query()->findOrFail($data['list_id']);
        $standing = $this->access->enterList($request->user(), $list);
        $this->access->requireOpen($list);
        abort_unless($this->access->leads($standing), 403, 'Only a department lead or the admin can set up repeating tasks.');

        return response()->json(['made' => $monthly->make($request->user(), $account, $list, $standing), 'account' => $this->payload($account->fresh())], 201);
    }

    private function guard(Request $request): void
    {
        abort_unless($this->ads->handles($request->user()), 404);
    }

    /** @return array<string, mixed> */
    private function payload(AdAccount $account): array
    {
        $account->loadMissing('agency', 'reports');

        return [
            ...$this->ads->account($account),
            'agency' => $account->agency->name,
            'tasks_made' => $account->tasks_made_at !== null,
            'reports' => $account->reports->map(fn (AdReport $r): array => $this->ads->report($r))->all(),
        ];
    }
}
