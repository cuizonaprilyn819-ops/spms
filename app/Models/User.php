<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Spatie\Permission\Traits\HasRoles;

class User extends Authenticatable
{
    public function workspaceKey(): string
    {
        return $this->id.'-'.$this->office_id.'-'.$this->roles->pluck('id')->sort()->join('-');
    }

    public function showsPersonalTargets(): bool
    {
        return ! $this->hasRole('Administrator') && $this->hasAnyRole([
            'Planning Officer', 'HR', 'HR Head', 'Campus Director', 'Supervisor', 'Division Head', 'Unit Head', 'Employee',
        ]);
    }

    /** Menu access does not grant access to any particular scan or reviewer decision. */
    public function canMonitorTargetConflicts(): bool
    {
        if (! config('spms.target_assistance.enabled')) {
            return false;
        }
        if ($this->hasAnyRole(['Administrator', 'Planning Officer', 'Campus Director', 'Division Head', 'Unit Head', 'Supervisor'])) {
            return true;
        }

        return $this->hasAnyRole(['HR', 'HR Head']) && (
            Office::where('is_active', true)->where('planning_reviewer_id', $this->id)->exists()
            || CommitmentPlan::where('reviewer_id', $this->id)->whereHas('cycle', fn ($q) => $q->where('status', EvaluationCycle::STATUS_OPEN))->exists()
        );
    }

    public function canProposeOfficeTarget(): bool
    {
        return $this->office && $this->office->is_active && (int) $this->office->campus === (int) config('hinunangan.campus_id')
            && ($this->hasAnyRole(['Supervisor', 'Unit Head', 'Division Head', 'HR', 'HR Head', 'Planning Officer', 'Campus Director']) || (int) $this->office->head_id === $this->id);
    }

    public function canProposeEmployeeTarget(): bool
    {
        return $this->canProposeOfficeTarget() && ($this->office->head_id
            ? (int) $this->office->head_id === $this->id
            : $this->hasAnyRole(['Supervisor', 'Division Head', 'Unit Head', 'HR Head', 'Campus Director']));
    }

    public function organizationalReportType(): ?string
    {
        if ($this->hasRole('Campus Director')) return 'opcr';
        if ($this->hasRole('Division Head')) return 'dpcr';
        if ($this->hasAnyRole(['Unit Head', 'Supervisor', 'HR', 'HR Head', 'Planning Officer'])) return 'upcr';

        return null;
    }

    /** The active appointment determines personal PCRs. Reviewing a plan grants no extra types. */
    public function canGeneratePcr(string $type): bool
    {
        return $type === 'ipcr' || $type === $this->organizationalReportType()
            || ($this->hasRole('Administrator') && in_array($type, ['opcr', 'dpcr', 'upcr'], true));
    }

    public function canUseOfficePlanForUpcr(): bool
    {
        return $this->organizationalReportType() === 'upcr' && ! $this->hasRole('Administrator')
            && $this->office_id && $this->office?->head_id === $this->id
            && $this->office->planning_level === 'division';
    }

    /** Keep the verified office hierarchy for cascading, including older Supervisor accounts. */
    public function planningCommitmentType(): ?string
    {
        if ($this->hasAnyRole(['Campus Director', 'Division Head', 'Unit Head'])
            || ! $this->hasAnyRole(['Supervisor', 'HR', 'HR Head', 'Planning Officer'])) {
            return $this->organizationalReportType();
        }
        if ($this->office?->planning_level === 'unit') return 'upcr';
        if (in_array($this->office?->planning_level, ['office', 'division'], true)) return 'dpcr';
        return $this->office_id && Office::where('parent_office_id', $this->office_id)->exists() ? 'dpcr' : 'upcr';
    }

    public function canPrepareOrganizationalReport(string $type): bool
    {
        return $this->office_id && $type === $this->organizationalReportType();
    }

    public function scopeOfficeHeads(\Illuminate\Database\Eloquent\Builder $query): \Illuminate\Database\Eloquent\Builder
    {
        return $query->where(function ($heads) {
            $heads->whereHas('office', fn ($office) => $office->whereColumn('offices.head_id', 'users.id'))
                ->orWhere(fn ($legacy) => $legacy->whereHas('office', fn ($office) => $office->whereNull('head_id')->where('organization_scope', 'legacy'))
                    ->role(['Supervisor', 'Division Head', 'Unit Head', 'HR Head']));
        });
    }

    public function usesMyReports(): bool
    {
        return $this->hasRole('Employee') && ! $this->hasAnyRole(['Administrator', 'HR', 'HR Head', 'HRM Office II', 'Campus Director', 'Planning Officer', 'Supervisor', 'Unit Head', 'Division Head']);
    }

    public function reportAssignees(): Builder
    {
        return self::query()->where(function ($query) {
            $query->whereKey($this->id);
            if ($this->hasAnyRole(['Supervisor', 'Unit Head', 'Division Head']) && $this->office_id) {
                $query->orWhere(fn ($employees) => $employees->where('office_id', $this->office_id)
                    ->whereHas('roles', fn ($roles) => $roles->where('name', 'Employee')));
            }
        });
    }

    /** @use HasFactory<UserFactory> */
    use HasFactory, HasRoles, Notifiable;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'email',
        'office_id',
        'position_title_id',
        'password',
        'planning_duties',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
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
            'is_demo' => 'boolean',
        ];
    }

    public function office(): BelongsTo
    {
        return $this->belongsTo(Office::class);
    }

    public function secondaryOfficeAppointment()
    {
        return $this->hasOne(SecondaryOfficeAppointment::class);
    }

    public function belongsToOffice(int $officeId): bool
    {
        return (int) $this->office_id === $officeId
            || (int) $this->secondaryOfficeAppointment?->office_id === $officeId;
    }

    public function scopeWithRoleAtOffice(Builder $query, int $officeId, array $roles): Builder
    {
        return $query->where(fn ($people) => $people
            ->where(fn ($primary) => $primary->where('office_id', $officeId)->role($roles))
            ->orWhereHas('secondaryOfficeAppointment', fn ($appointment) => $appointment->where('office_id', $officeId)
                ->whereHas('role', fn ($role) => $role->whereIn('name', $roles))));
    }

    public function identities(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(UserIdentity::class);
    }

    public function hasRetainedArchiveRecords(): bool
    {
        return HistoricalPcr::where('owner_id', $this->id)->orWhere('imported_by', $this->id)->exists()
            || HistoricalPcrParticipant::where('user_id', $this->id)->exists()
            || HistoricalPcrRevision::where('created_by', $this->id)->orWhere('verified_by', $this->id)->exists()
            || HistoricalPcrCorrection::where('requested_by', $this->id)->exists()
            || $this->identities()->exists();
    }

    public function positionTitle(): BelongsTo
    {
        return $this->belongsTo(PositionTitle::class);
    }
}
