<?php

namespace App\Http\Controllers;

use App\Models\AdAccount;
use App\Models\AdReport;
use App\Services\Ads\AdAccounts;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** The agency owner's side: their own ad accounts, how access is given, and the published results. */
class AgencyAdsController extends Controller
{
    public function __construct(private AdAccounts $ads) {}

    public function index(Request $request): JsonResponse
    {
        $accounts = AdAccount::query()->where('agency_id', $request->user()->agency_id)->with('reports')->orderBy('id')->get();

        return response()->json([
            'invite_email' => config('support.ads_access_email'),
            'accounts' => $accounts->map(fn (AdAccount $a): array => [
                ...$this->ads->account($a),
                'reports' => $a->reports->whereNotNull('published_at')->map(fn (AdReport $r): array => $this->ads->report($r))->values()->all(),
            ])->all(),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $user = $request->user();
        $data = $request->validate($this->ads->rules($user->agency_id));
        $account = AdAccount::create([...$this->ads->clean($data), 'agency_id' => $user->agency_id, 'created_by_id' => $user->id]);

        return response()->json(['account' => $this->ads->account($account)], 201);
    }

    /** The owner says the invitation has been sent, or that access has ended. */
    public function access(Request $request, int $account): JsonResponse
    {
        $row = AdAccount::query()->where('agency_id', $request->user()->agency_id)->findOrFail($account);
        $data = $request->validate(['access_status' => ['required', 'in:invited,ended']]);
        $row->update($data);

        return response()->json(['account' => $this->ads->account($row)]);
    }
}
