<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A named set of punch controls (network and device rules) that employees are assigned to. */
class AttendancePolicyGroup extends Model
{
    public const MODES = ['off', 'flag', 'reason', 'block'];

    public const DEFAULT_ACTIONS = ['check_in', 'check_out'];

    protected $guarded = [];

    // A group made a moment ago has no database defaults loaded yet: the phone check must read as off, not as set.
    protected $attributes = ['phone_mode' => 'off', 'computer_mode' => 'off', 'computer_limit' => 1];

    protected function casts(): array
    {
        return [
            'checked_actions' => 'array',
            'require_day_note' => 'boolean',
            'is_default' => 'boolean',
            'staged_since' => 'datetime',
            'phone_staged_since' => 'datetime',
            'computer_staged_since' => 'datetime',
        ];
    }

    public function networks(): HasMany
    {
        return $this->hasMany(AttendanceNetwork::class, 'group_id');
    }

    public function schedules(): HasMany
    {
        return $this->hasMany(AttendanceSchedule::class, 'policy_group_id');
    }

    public function checks(string $action): bool
    {
        return in_array($action, $this->checked_actions ?? self::DEFAULT_ACTIONS, true);
    }

    public static function defaultGroup(): self
    {
        return self::query()->where('is_default', true)->first()
            ?? self::query()->create(['name' => 'Everyone', 'is_default' => true]);
    }

    /** The group an employee belongs to: their own assignment, else the default group. */
    public static function forUser(User $user): self
    {
        $id = AttendanceSchedule::query()->where('user_id', $user->id)->value('policy_group_id');

        return ($id ? self::query()->find($id) : null) ?? self::defaultGroup();
    }
}
