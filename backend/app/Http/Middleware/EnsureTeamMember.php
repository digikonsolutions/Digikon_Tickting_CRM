<?php

namespace App\Http\Middleware;

use App\Enums\Role;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Team tasks is for the internal team. Anyone else is told nothing is there, not that they may not look. */
class EnsureTeamMember
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless(in_array($request->user()?->role, [Role::Admin, Role::Employee], true), 404);

        return $next($request);
    }
}
