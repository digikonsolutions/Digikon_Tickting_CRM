<?php

namespace App\Services\Ads;

use App\Enums\Role;
use App\Models\AdAccount;
use App\Models\AdReport;
use App\Models\User;
use App\Services\Support\SecretScanner;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** The rules both sides of the ad screens share. */
class AdAccounts
{
    public function __construct(private SecretScanner $secrets) {}

    /** Ad work is done by the administrator and the employees of the Ads department. */
    public function handles(User $user): bool
    {
        return $user->role === Role::Admin || ($user->role === Role::Employee && $user->employeeProfile?->department === 'ads');
    }

    /** @return array<string, mixed> */
    public function rules(?int $agencyId): array
    {
        return [
            'platform' => ['required', Rule::in(array_keys(AdAccount::PLATFORMS))],
            'name' => ['required', 'string', 'max:120'],
            'account_ref' => ['nullable', 'string', 'max:60'],
            'monthly_budget' => ['nullable', 'numeric', 'min:0', 'max:999999999'],
            'currency' => ['nullable', 'string', 'size:3', 'alpha'],
            'end_client_id' => ['nullable', 'integer', Rule::exists('end_clients', 'id')->where('agency_id', $agencyId)],
            'note' => ['nullable', 'string', 'max:500'],
        ];
    }

    /** Anything that looks like a password or key is refused: access is by invitation only. @param array<string, mixed> $data @return array<string, mixed> */
    public function clean(array $data): array
    {
        foreach (['name', 'account_ref', 'note'] as $key) {
            if (! empty($data[$key]) && $this->secrets->scan($data[$key]) !== []) {
                throw ValidationException::withMessages([$key => 'Do not enter passwords or keys. Access is given by invitation only.']);
            }
        }
        if (array_key_exists('currency', $data)) {
            $data['currency'] = strtoupper($data['currency'] ?: 'USD');
        }

        return $data;
    }

    /** @return array<string, mixed> */
    public function account(AdAccount $account): array
    {
        return [
            ...$account->only(['id', 'platform', 'name', 'account_ref', 'access_status', 'monthly_budget', 'currency', 'note', 'end_client_id']),
            'platform_label' => AdAccount::PLATFORMS[$account->platform] ?? $account->platform,
            'access_label' => AdAccount::ACCESS[$account->access_status] ?? $account->access_status,
        ];
    }

    /** @return array<string, mixed> */
    public function report(AdReport $report): array
    {
        $per = fn (?int $count, float $times = 1): ?float => $count ? round($report->spend / $count * $times, 2) : null;

        return [
            ...$report->only(['id', 'month', 'spend', ...AdReport::FIGURES, 'summary', 'next_steps']),
            'published' => $report->published_at !== null,
            'cost_per_lead' => $per($report->leads),
            'cost_per_click' => $per($report->clicks),
            'click_rate' => $report->impressions && $report->clicks !== null ? round($report->clicks / $report->impressions * 100, 2) : null,
        ];
    }
}
