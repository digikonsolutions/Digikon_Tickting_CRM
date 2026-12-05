<?php

namespace App\Http\Controllers\Team;

use App\Http\Controllers\Controller;
use App\Services\Team\TeamAccess;
use App\Services\Team\TeamScorecard;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** The manager scorecard: the administrator sees every department, a department lead the ones they lead. */
class TeamScorecardController extends Controller
{
    public function show(Request $request, TeamAccess $access, TeamScorecard $scorecard): JsonResponse
    {
        $led = $access->ledSpaceIds($request->user());
        abort_if($led === [], 403, 'Only department leads and the administrator see the scorecard.');
        $data = $request->validate(['days' => ['nullable', 'integer', Rule::in(TeamScorecard::PERIODS)]]);

        return response()->json($scorecard->for($led, (int) ($data['days'] ?? TeamScorecard::PERIODS[0])));
    }
}
