<?php

namespace App\Http\Controllers;

use App\Enums\Role;
use App\Models\Agency;
use App\Models\ClientReportShare;
use App\Models\User;
use App\Services\Reports\ClientMonthReport;
use App\Services\Reports\ReportSummaries;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * The monthly client report. The owner picks any of their clients, may add an AI summary and share the month as a
 * link; a client sees only their own month. The shared link (show) needs no sign-in and shows the report as it was
 * when shared.
 */
class ClientReportController extends Controller
{
    public const SHARE_DAYS = 90;

    public function __construct(private ClientMonthReport $reports, private ReportSummaries $summaries) {}

    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $clients = $user->role === Role::AgencyOwner
            ? User::query()->where('agency_id', $user->agency_id)->where('role', Role::AgencyClient->value)->orderBy('name')->get(['id', 'name', 'is_active'])
                ->map(fn (User $c): array => ['id' => $c->id, 'name' => $c->name, 'active' => (bool) $c->is_active])->all()
            : [['id' => $user->id, 'name' => $user->name, 'active' => true]];

        return response()->json(['clients' => $clients, 'months' => ClientMonthReport::months()]);
    }

    public function show(Request $request, int $client): JsonResponse
    {
        [$owner, $report] = $this->report($request, $client);

        return response()->json($this->present($request->user(), $report, $owner ? $this->summaries->savedForClient($request->user(), $report) : null));
    }

    public function summarize(Request $request, int $client): JsonResponse
    {
        [, $report] = $this->report($request, $client);
        $result = $this->summaries->writeForClient($request->user(), $report);

        return response()->json($this->present($request->user(), $report, $result['summary'], $result['message']));
    }

    public function share(Request $request, int $client): JsonResponse
    {
        [, $report] = $this->report($request, $client);
        $owner = $request->user();
        $token = Str::random(48);
        $summary = $this->summaries->savedForClient($owner, $report);
        $share = ClientReportShare::create([
            'agency_id' => $owner->agency_id, 'client_id' => $client, 'created_by' => $owner->id, 'month' => $report['month'],
            'token_hash' => hash('sha256', $token), 'token' => $token,
            'payload' => [...$this->public($report), 'summary' => $summary],
            'expires_at' => now()->addDays(self::SHARE_DAYS),
        ]);

        return response()->json(['share' => self::shareRow($share)], 201);
    }

    public function revoke(Request $request, ClientReportShare $share): JsonResponse
    {
        abort_unless((int) $share->agency_id === (int) $request->user()->agency_id, 404);
        $share->forceFill(['revoked_at' => $share->revoked_at ?? now()])->save();

        return response()->json(['share' => self::shareRow($share)]);
    }

    /** The shared link. Revoked, expired and unknown links all answer the same "not found". */
    public function shared(string $token): JsonResponse
    {
        $share = ClientReportShare::query()->where('token_hash', hash('sha256', $token))->first();
        abort_unless($share !== null && $share->isLive() && Agency::query()->whereKey($share->agency_id)->where('status', 'active')->exists(), 404, 'This report link is no longer available.');
        $share->increment('views', 1, ['last_viewed_at' => now()]);

        return response()->json(['report' => $share->payload]);
    }

    // ---- internals --------------------------------------------------------------------------------------------------

    /** @return array{0: bool, 1: array<string, mixed>} whether the viewer is the owner, and the report */
    private function report(Request $request, int $clientId): array
    {
        $data = $request->validate(['month' => ['sometimes', 'nullable', 'date_format:Y-m', 'in:'.implode(',', array_column(ClientMonthReport::months(), 'value'))]]);
        $user = $request->user();
        $owner = $user->role === Role::AgencyOwner;
        abort_unless($owner || (int) $user->id === $clientId, 404);
        $client = User::query()->whereKey($clientId)->where('agency_id', $user->agency_id)->where('role', Role::AgencyClient->value)->first();
        abort_if($client === null, 404);

        return [$owner, $this->reports->build($user->agency, $client, $data['month'] ?? ClientMonthReport::months()[0]['value'])];
    }

    private function present(User $user, array $report, ?array $summary, ?string $message = null): array
    {
        $owner = $user->role === Role::AgencyOwner;

        return [
            'report' => [...$this->public($report), 'summary' => $summary],
            'ai' => ['available' => $owner && $this->summaries->available($user), 'message' => $message],
            'shares' => $owner ? ClientReportShare::query()->where('agency_id', $user->agency_id)->where('client_id', $report['client']['id'])
                ->where('month', $report['month'])->latest('id')->get()->map(fn (ClientReportShare $s): array => self::shareRow($s))->all() : [],
        ];
    }

    /** What may leave the agency: the report without the facts' internal fields. */
    private function public(array $report): array
    {
        return [...$report, 'facts' => array_map(fn (array $f): array => ['key' => $f['key'], 'text' => $f['text']], $report['facts'])];
    }

    public static function shareRow(ClientReportShare $share): array
    {
        return [
            'id' => $share->id, 'month' => $share->month,
            'url' => rtrim((string) config('app.frontend_url'), '/').'/report/'.$share->token,
            'live' => $share->isLive(), 'views' => (int) $share->views,
            'last_viewed_at' => $share->last_viewed_at?->toISOString(),
            'created_at' => $share->created_at?->toISOString(), 'expires_at' => $share->expires_at->toISOString(),
            'revoked_at' => $share->revoked_at?->toISOString(),
        ];
    }
}
