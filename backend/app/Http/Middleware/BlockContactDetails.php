<?php

namespace App\Http\Middleware;

use App\Enums\Role;
use App\Models\Ticket;
use App\Services\Conversation\ClientConversation;
use App\Services\Conversation\ContactGuard;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

/**
 * For the forms agencies fill in that employees read (projects, tickets, notes). Every piece of text is checked; the
 * error lands on the field that held it. The admin is the owner and is not checked.
 */
class BlockContactDetails
{
    public const MESSAGE = 'Please remove contact details such as an email address, phone number, or chat or meeting link. Logins go in Share access on the ticket; website content with contact details can be attached as a file.';

    public function __construct(private ContactGuard $guard, private ClientConversation $conversation) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if (! $user || $request->isMethodSafe() || ! ($user->role === Role::Employee || $user->role->isAgencyRole())) {
            return $next($request);
        }

        foreach (Arr::dot($request->except(array_keys($request->allFiles()))) as $field => $value) {
            // The brief's contact fields are already kept from employees (ProjectBriefService), so the agency may fill them in.
            if (! is_string($value) || trim($value) === '' || preg_match('/(^|\.)(contact_name|contact_email)$|^ghl_brief\.client\./', $field) === 1) {
                continue;
            }
            $check = $this->guard->check($value);
            // The access field is where logins go, so an email address is expected there.
            $reasons = str_contains($field, 'access_details') ? array_intersect($check['reasons'], ['phone number', 'chat or meeting link']) : $check['reasons'];
            if ($check['level'] === 'clear' || $reasons === []) {
                continue;
            }
            $ticket = $request->route('ticket');
            if ($ticket !== null) {
                $ticket = $ticket instanceof Ticket ? $ticket : Ticket::query()->find($ticket);
                // Only a participant's attempt is worth the manager's attention.
                if ($ticket && $ticket->agency_id === $user->agency_id) {
                    $this->conversation->logStopped($user, $ticket, $value, array_values($reasons), 'form');
                }
            }

            throw ValidationException::withMessages([$field => self::MESSAGE]);
        }

        return $next($request);
    }
}
