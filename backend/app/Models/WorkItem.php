<?php

namespace App\Models;

use App\Enums\Role;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphMany;

class WorkItem extends Model
{
    /** Optional project brief fields (validated by BriefRules). */
    public const BRIEF_FIELDS = [
        'objective', 'deliverables', 'target_url', 'staging_url', 'repo_url', 'platform', 'tech_stack',
        'brand_assets_url', 'access_details', 'reference_links', 'acceptance_criteria', 'budget',
        'brief_priority', 'contact_name', 'contact_email',
    ];

    protected $fillable = [
        'created_from_ticket_id',
        'agency_id',
        'client_id',
        'assignment_id',
        'employee_id',
        'title',
        'description',
        'estimated_hours',
        'planned_hours',
        'planned_note',
        'awaiting_schedule',
        'started_at',
        'completed_at',
        'start_date',
        'due_date',
        'status',
        'queue_position',
        'service_type',
        'details',
        'objective',
        'deliverables',
        'target_url',
        'staging_url',
        'repo_url',
        'platform',
        'tech_stack',
        'brand_assets_url',
        'access_details',
        'reference_links',
        'acceptance_criteria',
        'budget',
        'brief_priority',
        'contact_name',
        'contact_email',
    ];

    /** Saved access details (logins) are for the agency owner and the client who created the project, not for other clients. */
    public function canShowAccessDetailsTo(User $user): bool
    {
        return $user->agency_id !== null
            && $user->agency_id === $this->agency_id
            && ($user->role === Role::AgencyOwner || $this->client_id === $user->id);
    }

    /** Submitted by an agency and not yet planned by an admin: it holds no hours and has no real dates. */
    public function isAwaitingSchedule(): bool
    {
        return (bool) $this->awaiting_schedule;
    }

    /** What an agency user is shown: awaiting (nothing planned), in_review (planned or proposed, not confirmed), or confirmed. */
    public function scheduleState(): string
    {
        if ($this->isAwaitingSchedule()) {
            return 'awaiting';
        }

        return $this->timeline_status === 'confirmed' || $this->timeline_status === null ? 'confirmed' : 'in_review';
    }

    /** The hours the schedule is built on: what the admin planned, or what was requested when nothing differs. */
    public function scheduledHours(): float
    {
        return (float) ($this->planned_hours ?? $this->estimated_hours);
    }

    protected function casts(): array
    {
        return [
            'estimated_hours' => 'decimal:2',
            'planned_hours' => 'decimal:2',
            'awaiting_schedule' => 'boolean',
            'started_at' => 'datetime',
            'completed_at' => 'datetime',
            'start_date' => 'date',
            'due_date' => 'date',
            'timeline_proposed_at' => 'datetime',
            'timeline_confirmed_at' => 'datetime',
            'timeline_review_due_at' => 'datetime',
            'details' => 'array',
            'deliverables' => 'array',
            'reference_links' => 'array',
            // Access details are encrypted at rest with the application key.
            'access_details' => 'encrypted',
        ];
    }

    public function agency(): BelongsTo
    {
        return $this->belongsTo(Agency::class);
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(User::class, 'client_id');
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'employee_id');
    }

    public function assignment(): BelongsTo
    {
        return $this->belongsTo(EmployeeAssignment::class, 'assignment_id');
    }

    public function attachments(): MorphMany
    {
        return $this->morphMany(Attachment::class, 'attachable');
    }

    public function allocations(): HasMany
    {
        return $this->hasMany(WorkItemAllocation::class);
    }

    /** The days of the project's own employee: hours lent to a helper are still the project's, but not theirs. */
    public function ownAllocations(): HasMany
    {
        return $this->allocations()->where('is_lent', false);
    }

    public function lentHours(): float
    {
        return (float) $this->allocations()->where('is_lent', true)->sum('hours');
    }

    /** What is scheduled for the project's own employee. */
    public function ownHours(): float
    {
        return max(0.0, round($this->scheduledHours() - $this->lentHours(), 2));
    }

    public function tickets(): HasMany
    {
        return $this->hasMany(Ticket::class);
    }

    /** Latest owner or client proposal, used to explain a review request to administrators. */
    public function latestTimelineRequest(): HasOne
    {
        return $this->hasOne(TimelineEvent::class)->ofMany(['id' => 'max'], fn ($query) => $query
            ->where('type', 'proposed')
            ->whereIn('actor_role', ['agency_owner', 'agency_client'])
        );
    }

    /**
     * First ticket (by position) that is neither done nor cancelled.
     */
    public function nextTicket(): HasOne
    {
        return $this->hasOne(Ticket::class)->ofMany(
            ['position' => 'min', 'id' => 'min'],
            fn ($query) => $query->whereNotIn('status', ['done', 'cancelled'])
        );
    }

    /** Hours already given to tickets (cancelled ones give theirs back). @return array<string, \Closure> */
    private static function allocatedHours(): array
    {
        return ['tickets as hours_allocated' => fn ($query) => $query->where('status', '!=', 'cancelled')];
    }

    /**
     * @return array<string, \Closure>
     */
    private static function ticketProgressCounts(): array
    {
        return [
            'tickets as tickets_total' => fn ($query) => $query->where('status', '!=', 'cancelled'),
            'tickets as tickets_done' => fn ($query) => $query->where('status', 'done'),
            'tickets as tickets_open' => fn ($query) => $query->whereNotIn('status', ['done', 'cancelled']),
        ];
    }

    /**
     * Preload ticket progress counts and the next ticket for a list of projects.
     */
    public function scopeWithTicketProgress(Builder $query): Builder
    {
        return $query->withCount(self::ticketProgressCounts())->withSum(self::allocatedHours(), 'estimated_hours')->with(['nextTicket.agency']);
    }

    /**
     * Load (or refresh) ticket progress on a single project.
     */
    public function loadTicketProgress(): static
    {
        $this->unsetRelation('nextTicket');

        return $this->loadCount(self::ticketProgressCounts())->loadSum(self::allocatedHours(), 'estimated_hours')->load(['nextTicket.agency']);
    }

    public function hasTicketProgress(): bool
    {
        return array_key_exists('tickets_total', $this->attributes) && array_key_exists('hours_allocated', $this->attributes) && $this->relationLoaded('nextTicket');
    }

    /** The detailed GoHighLevel brief; absent for projects created without one. */
    /** GoHighLevel work (see ServiceCatalog::isGhlWork). Only GHL projects are offered the detailed GHL brief. */
    public function isGhlWork(): bool
    {
        return \App\Support\ServiceCatalog::isGhlWork([$this->service_type, ...$this->services->pluck('service_key')->all()]);
    }

    public function ghlBrief(): HasOne
    {
        return $this->hasOne(WorkItemBrief::class);
    }

    /** The GoHighLevel services this project asks for (several), in the order the agency listed them. */
    public function services(): HasMany
    {
        return $this->hasMany(ProjectService::class)->orderBy('position');
    }
}
