<?php

namespace App\Http\Controllers;

use App\Services\AgencyHealth;
use Illuminate\Http\JsonResponse;

/** Agencies that need a look, with the reasons. Administrators only; read only. */
class AdminAgencyHealthController extends Controller
{
    public function __invoke(AgencyHealth $health): JsonResponse
    {
        $rows = $health->all();

        return response()->json([
            'agencies' => $rows,
            'counts' => ['attention' => count(array_filter($rows, fn (array $r): bool => $r['level'] === 'attention')), 'watch' => count(array_filter($rows, fn (array $r): bool => $r['level'] === 'watch'))],
        ]);
    }
}
