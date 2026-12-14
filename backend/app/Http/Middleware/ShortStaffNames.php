<?php

namespace App\Http\Middleware;

use App\Support\StaffNames;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Done once on the way out, so every screen an agency user opens is covered. */
class ShortStaffNames
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        if (! $response instanceof JsonResponse || ! $request->user()?->role->isAgencyRole()) {
            return $response;
        }
        $names = StaffNames::short($request->user()->agency_id);
        if ($names === []) {
            return $response;
        }
        // Match each name the way it is written inside this JSON (non-ASCII letters are escaped).
        $inJson = fn (string $name): string => substr((string) json_encode($name, $response->getEncodingOptions()), 1, -1);
        $response->setContent(str_replace(array_map($inJson, array_keys($names)), array_map($inJson, array_values($names)), (string) $response->getContent()));

        return $response;
    }
}
