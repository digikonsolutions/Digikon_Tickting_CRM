<?php

namespace App\Services;

use App\Models\User;
use Carbon\CarbonImmutable;

/** Whether an employee's browser extension is running now: it checks in twice a minute while their browser is open. */
final class ExtensionConnection
{
    /** Sent by the extension on its check-in, so that opening the address in a tab does not count as being connected. */
    public const HEADER = 'X-Digikon-Extension';

    /** Is it a condition for starting work? Only meaningful while browser history is part of the notice. */
    public function required(): bool
    {
        return (bool) config('activity.require_extension_for_work', false) && app(MonitoringPolicy::class)->allows('browser_history');
    }

    public function seenAt(User $user): ?CarbonImmutable
    {
        return $user->browser_extension_seen_at ? CarbonImmutable::parse($user->browser_extension_seen_at) : null;
    }

    public function connected(User $user): bool
    {
        return $this->seenAt($user)?->greaterThan(now()->subMinutes((int) config('activity.extension_connected_minutes', 3))) ?? false;
    }
}
