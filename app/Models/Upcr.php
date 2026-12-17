<?php

namespace App\Models;

use App\Models\Concerns\HasReportWorkflow;
use App\Services\TargetHierarchy;

use Database\Factories\UpcrFactoryLike;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Upcr extends Model
{
    public const FORM_TITLE = 'Unit Performance Commitment and Review (UPCR)';

    use HasReportWorkflow;
    protected $fillable = [
        'dpcr_id',
        'opcr_id',
        'employee_id',
        'title',
        'success_indicators',
        'targets',
        'prepared_by',
        'status', 'submitted_at', 'returned_at', 'resubmission_count', 'approved_by', 'approved_at',
    ];

    protected function casts(): array
    {
        return ['submitted_at' => 'datetime', 'returned_at' => 'datetime', 'approved_at' => 'datetime'];
    }

    public function scopeLegacyVisibleTo(Builder $query, User $viewer): Builder
    {
        if ($viewer->hasAnyRole(['Administrator', 'Planning Officer'])) {
            return $query;
        }
        if ($viewer->hasRole('Campus Director') && $viewer->office?->campus !== null) {
            return $query->whereHas('employee.office', fn ($office) => $office->where('campus', $viewer->office->campus));
        }
        if ($viewer->hasAnyRole(['Supervisor', 'Division Head', 'Unit Head', 'HR', 'HR Head'])) {
            $officeIds = app(TargetHierarchy::class)->managedOfficeIds($viewer);

            return $query->whereHas('employee', fn ($employee) => $employee->whereIn('office_id', $officeIds));
        }

        return $viewer->hasRole('HRM Office II') ? $query : $query->where('employee_id', $viewer->id);
    }

    public function dpcr(): BelongsTo
    {
        return $this->belongsTo(Dpcr::class);
    }

    public function opcr(): BelongsTo
    {
        return $this->belongsTo(Opcr::class);
    }

    public function campusOpcr(): ?Opcr
    {
        return $this->opcr_id ? $this->opcr : $this->dpcr?->opcr;
    }

    public function scopeUnderOpcr(Builder $query, \Closure $constraint): Builder
    {
        return $query->where(fn ($parents) => $parents->whereHas('opcr', $constraint)->orWhereHas('dpcr.opcr', $constraint));
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'employee_id');
    }

    public function preparedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'prepared_by');
    }

    public function approvedBy(): BelongsTo { return $this->belongsTo(User::class, 'approved_by'); }

    public function ipcrs(): HasMany
    {
        return $this->hasMany(Ipcr::class);
    }

    public function officeTargets()
    {
        return $this->belongsToMany(OfficeTarget::class, 'office_target_office', 'upcr_id', 'office_target_id')->withPivot(['office_id', 'allocated_target_value']);
    }

    public function performanceTargets(): \Illuminate\Database\Eloquent\Relations\MorphMany
    {
        return $this->morphMany(PerformanceTarget::class, 'targetable');
    }

    public static function factoryLike(): UpcrFactoryLike
    {
        return new UpcrFactoryLike();
    }
}
