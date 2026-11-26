<?php

namespace App\Http\Controllers;

use App\Enums\ActivityEvent;
use App\Models\AuditLog;
use App\Models\BrowserHistoryEvent;
use App\Models\EmployeeActivityLog;
use App\Models\WorkSession;
use App\Models\WorkSnapshot;
use App\Services\AgencyMonitoring;
use App\Services\SnapshotPolicy;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Work history of an agency's own employees, for its owner: read only. What may be shown is decided in AgencyMonitoring;
 * this only filters it further (dates, one employee) and shapes it. IP addresses and browser names are never included.
 */
class AgencyMonitoringController extends Controller
{
    private const VISITS = ['navigated', 'tab_opened'];

    public function __construct(private AgencyMonitoring $monitoring) {}

    /** The report: totals for the range, and per employee their time, top sites and snapshots. */
    public function overview(Request $request, SnapshotPolicy $snapshots): JsonResponse
    {
        [$agencyId, $people, $from, $to] = $this->scope($request);

        $rows = $people->map(function (array $person, int $id) use ($agencyId, $from, $to): array {
            $one = collect([$id => $person]);
            $start = $person['since']->greaterThan($from) ? $person['since'] : $from;
            $sessions = WorkSession::query()->where('employee_id', $id)->whereBetween('started_at', [$start, $to]);
            $browsing = $this->between($this->monitoring->browsing($agencyId, $one), 'occurred_at', $from, $to);
            $pictures = $this->between($this->monitoring->snapshots($agencyId, $one), 'captured_at', $from, $to);
            $last = $this->monitoring->activity($agencyId, $one)->max('occurred_at');

            return [
                'id' => $id,
                'name' => $person['user']->name,
                'photo_url' => $person['user']->photoUrl(),
                'assigned_since' => $person['since']->toISOString(),
                // Null until they accept the notice that shares history and snapshots with the agency.
                'shared_since' => $person['shared_since']?->toISOString(),
                'active_seconds' => (int) (clone $sessions)->sum('active_seconds'),
                'idle_seconds' => (int) (clone $sessions)->sum('idle_seconds'),
                'browsing_seconds' => (int) (clone $browsing)->sum('duration_seconds'),
                'pages' => (clone $browsing)->whereIn('event_type', self::VISITS)->count(),
                'snapshots' => (clone $pictures)->count(),
                'last_activity_at' => $last ? CarbonImmutable::parse($last)->toISOString() : null,
            ];
        })->values();

        $browsing = $this->between($this->monitoring->browsing($agencyId, $people), 'occurred_at', $from, $to);
        $latest = $this->between($this->monitoring->snapshots($agencyId, $people), 'captured_at', $from, $to)
            ->with(['user:id,name', 'ticket'])->orderByDesc('captured_at')->orderByDesc('id')->limit(6)->get();

        return response()->json([
            'range' => ['from' => $from->toDateString(), 'to' => $to->toDateString()],
            'snapshots_enabled' => $snapshots->enabled(),
            'totals' => [
                'employees' => $rows->count(),
                'sharing' => $rows->whereNotNull('shared_since')->count(),
                'active_seconds' => $rows->sum('active_seconds'),
                'idle_seconds' => $rows->sum('idle_seconds'),
                'browsing_seconds' => $rows->sum('browsing_seconds'),
                'pages' => $rows->sum('pages'),
                'snapshots' => $rows->sum('snapshots'),
            ],
            'employees' => $rows,
            'top_sites' => $this->topSites($browsing),
            'latest_snapshots' => $latest->map(fn (WorkSnapshot $s): array => $this->snapshotRow($s))->values(),
        ]);
    }

    public function browsing(Request $request): JsonResponse
    {
        [$agencyId, $people, $from, $to] = $this->scope($request);
        $filters = $request->validate(['q' => ['sometimes', 'nullable', 'string', 'max:200'], 'per_page' => ['sometimes', 'integer', 'min:1', 'max:100']]);
        $query = $this->between($this->monitoring->browsing($agencyId, $people), 'occurred_at', $from, $to)
            ->when($filters['q'] ?? null, function (Builder $q, string $text): void {
                $like = '%'.addcslashes($text, '%_\\').'%';
                $q->where(fn (Builder $w) => $w->where('domain', 'like', $like)->orWhere('title', 'like', $like)->orWhere('url', 'like', $like));
            });
        $page = (clone $query)->whereIn('event_type', self::VISITS)->with(['user:id,name', 'ticket.agency', 'workItem:id,title'])
            ->orderByDesc('occurred_at')->orderByDesc('id')->paginate($filters['per_page'] ?? 50);

        return response()->json([
            'top_sites' => $this->topSites($query),
            'visits' => collect($page->items())->map(fn (BrowserHistoryEvent $e): array => [
                'id' => $e->id,
                'employee' => ['id' => $e->user_id, 'name' => $e->user?->name],
                'domain' => $e->domain, 'url' => $e->url, 'title' => $e->title, 'duration_seconds' => $e->duration_seconds,
                'ticket' => $e->ticket ? ['key' => $e->ticket->key, 'title' => $e->ticket->title] : null,
                'project' => $e->workItem ? ['id' => $e->workItem->id, 'title' => $e->workItem->title] : null,
                'occurred_at' => $e->occurred_at->toISOString(),
            ])->values(),
            'pagination' => $this->pagination($page),
        ]);
    }

    public function snapshots(Request $request): JsonResponse
    {
        [$agencyId, $people, $from, $to] = $this->scope($request);
        $perPage = $request->validate(['per_page' => ['sometimes', 'integer', 'min:1', 'max:60']])['per_page'] ?? 24;
        $page = $this->between($this->monitoring->snapshots($agencyId, $people), 'captured_at', $from, $to)
            ->with(['user:id,name', 'ticket'])->orderByDesc('captured_at')->orderByDesc('id')->paginate($perPage);

        return response()->json([
            'snapshots' => collect($page->items())->map(fn (WorkSnapshot $s): array => $this->snapshotRow($s))->values(),
            'pagination' => $this->pagination($page),
        ]);
    }

    /** The picture itself, only if this owner may see it. Every view is written to the audit log; never cached. */
    public function image(Request $request, int $id): StreamedResponse
    {
        $agencyId = (int) $request->user()->agency_id;
        $snapshot = $this->monitoring->snapshots($agencyId, $this->monitoring->people($agencyId))->whereKey($id)->firstOrFail();
        $disk = Storage::disk($snapshot->disk);
        abort_unless($disk->exists($snapshot->path), 404);
        AuditLog::record($request->user(), 'viewed_snapshot', $snapshot, $request);

        return $disk->response($snapshot->path, null, ['Content-Type' => $snapshot->mime, 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
    }

    public function activity(Request $request): JsonResponse
    {
        [$agencyId, $people, $from, $to] = $this->scope($request);
        $filters = $request->validate(['event_type' => ['sometimes', 'nullable', Rule::in(ActivityEvent::values())], 'per_page' => ['sometimes', 'integer', 'min:1', 'max:100']]);
        $page = $this->between($this->monitoring->activity($agencyId, $people), 'occurred_at', $from, $to)
            ->when($filters['event_type'] ?? null, fn (Builder $q, string $type) => $q->where('event_type', $type))
            ->with(['ticket:id,agency_id,number,title', 'ticket.agency:id,ticket_prefix', 'workItem:id,title'])
            ->orderByDesc('occurred_at')->orderByDesc('id')->paginate($filters['per_page'] ?? 50);

        return response()->json([
            'events' => collect($page->items())->map(fn (EmployeeActivityLog $log): array => [
                'id' => $log->id,
                'employee' => ['id' => $log->employee_id, 'name' => $people[$log->employee_id]['user']->name ?? null],
                'event_type' => $log->event_type,
                'occurred_at' => $log->occurred_at->toISOString(),
                'ticket' => $log->ticket ? ['key' => $log->ticket->key, 'title' => $log->ticket->title] : null,
                'project' => $log->workItem ? ['id' => $log->workItem->id, 'title' => $log->workItem->title] : null,
                'metadata' => $log->metadata,
            ])->values(),
            'pagination' => $this->pagination($page),
        ]);
    }

    /** @return array{0: int, 1: Collection, 2: CarbonImmutable, 3: CarbonImmutable} */
    private function scope(Request $request): array
    {
        $data = $request->validate([
            'from' => ['sometimes', 'date_format:Y-m-d'], 'to' => ['sometimes', 'date_format:Y-m-d', 'after_or_equal:from'],
            'employee_id' => ['sometimes', 'nullable', 'integer'], 'page' => ['sometimes', 'integer', 'min:1'],
        ]);
        $tz = (string) config('app.timezone');
        $to = CarbonImmutable::parse($data['to'] ?? 'today', $tz)->endOfDay();
        $from = CarbonImmutable::parse($data['from'] ?? $to->subDays(6)->toDateString(), $tz)->startOfDay();
        abort_if($from->diffInDays($to) > 93, 422, 'The date range may not exceed 93 days.');
        $agencyId = (int) $request->user()->agency_id;
        $employeeId = isset($data['employee_id']) ? (int) $data['employee_id'] : null;
        $people = $this->monitoring->people($agencyId, $employeeId);
        // Someone the agency does not hold is simply not found.
        abort_if($employeeId !== null && ! $people->has($employeeId), 404);

        return [$agencyId, $people, $from, $to];
    }

    private function between(Builder $query, string $column, CarbonImmutable $from, CarbonImmutable $to): Builder
    {
        return $query->where($column, '>=', $from->utc()->format('Y-m-d H:i:s'))->where($column, '<=', $to->utc()->format('Y-m-d H:i:s').'.999');
    }

    /** @return list<array{domain: string, visits: int, seconds: int}> */
    private function topSites(Builder $query): array
    {
        return (clone $query)->reorder()
            ->selectRaw("domain, SUM(CASE WHEN event_type IN ('navigated','tab_opened') THEN 1 ELSE 0 END) AS visits, COALESCE(SUM(duration_seconds), 0) AS seconds")
            ->groupBy('domain')->orderByDesc('seconds')->orderByDesc('visits')->limit(8)->get()
            ->map(fn ($row): array => ['domain' => $row->domain, 'visits' => (int) $row->visits, 'seconds' => (int) $row->seconds])->values()->all();
    }

    /** @return array<string, mixed> */
    private function snapshotRow(WorkSnapshot $s): array
    {
        return [
            'id' => $s->id, 'captured_at' => $s->captured_at->toISOString(), 'domain' => $s->domain, 'title' => $s->page_title,
            'employee' => ['id' => $s->user_id, 'name' => $s->user?->name],
            'ticket' => $s->ticket ? ['key' => $s->ticket->key, 'title' => $s->ticket->title] : null,
        ];
    }

    /** @return array<string, int> */
    private function pagination($page): array
    {
        return ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'per_page' => $page->perPage(), 'total' => $page->total()];
    }
}
