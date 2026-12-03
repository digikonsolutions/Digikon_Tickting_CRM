<?php

namespace App\Models;

use App\Enums\Role;
use App\Notifications\SetPasswordNotification;
// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\Storage;

class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'email',
        'password',
        'role',
        'agency_id',
        'is_active',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
        'two_factor_secret',
        'two_factor_recovery',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'role' => Role::class,
            'staff_capabilities' => 'array',
            'two_factor_secret' => 'encrypted',
            'two_factor_recovery' => 'encrypted:array',
            'two_factor_enabled_at' => 'datetime',
            'is_active' => 'boolean',
        ];
    }

    public function agency(): BelongsTo
    {
        return $this->belongsTo(Agency::class);
    }

    /**
     * The agency whose brand this user wears: an agency user's own agency; for an employee, the agency they are tied to
     * (`agency_id`) or, when they are a shared employee, the agency they are currently assigned to (an employee holds
     * at most one active assignment). Everyone else, and a shared employee with no assignment, gets null: the Digikon look.
     */
    public function brandAgency(): ?Agency
    {
        if ($this->role->isAgencyRole()) {
            return $this->agency;
        }
        if ($this->role !== Role::Employee) {
            return null;
        }

        return $this->agency
            ?? $this->employeeAssignments()->where('status', 'active')->with('agency')->latest('started_at')->first()?->agency;
    }

    /** Public URL of the profile photo, or null when the user has none (the UI shows an initial instead). */
    public function photoUrl(): ?string
    {
        // Photos live in Cloudinary now (avatar_url); older local uploads (photo_path) keep working.
        return $this->avatar_url ?: ($this->photo_path ? Storage::disk('public')->url($this->photo_path) : null);
    }

    public function employeeProfile(): HasOne
    {
        return $this->hasOne(EmployeeProfile::class);
    }

    public function ownerProfile(): HasOne
    {
        return $this->hasOne(OwnerProfile::class);
    }

    public function clientProfile(): HasOne
    {
        return $this->hasOne(ClientProfile::class);
    }

    public function skills(): HasMany
    {
        return $this->hasMany(EmployeeSkill::class)->orderBy('name');
    }

    public function educations(): HasMany
    {
        return $this->hasMany(EmployeeEducation::class)->orderByDesc('end_date')->orderByDesc('id');
    }

    public function experiences(): HasMany
    {
        return $this->hasMany(EmployeeExperience::class)->orderByDesc('end_date')->orderByDesc('id');
    }

    public function certifications(): HasMany
    {
        return $this->hasMany(EmployeeCertification::class)->orderBy('name');
    }

    public function employeeDocuments(): HasMany
    {
        return $this->hasMany(EmployeeDocument::class)->orderBy('type')->orderBy('id');
    }

    public function heldEmployeeAssignments(): HasMany
    {
        return $this->hasMany(EmployeeAssignment::class, 'holder_id');
    }

    public function employeeAssignments(): HasMany
    {
        return $this->hasMany(EmployeeAssignment::class, 'employee_id');
    }

    public function sendPasswordResetNotification($token): void
    {
        $this->notify(new SetPasswordNotification($token));
    }
}
