<?php

namespace App\Models\Concerns;

use App\Models\Office;
use Illuminate\Database\Eloquent\Builder;

trait HasReportOffice
{
    public function reportOffice()
    {
        return $this->belongsTo(Office::class, 'office_id');
    }

    public function responsibleOffice(): ?Office
    {
        return $this->office_id ? $this->reportOffice : $this->employee?->office;
    }

    public function scopeForReportOffices(Builder $query, array $officeIds): Builder
    {
        return $query->where(fn ($reports) => $reports->whereIn('office_id', $officeIds)
            ->orWhere(fn ($legacy) => $legacy->whereNull('office_id')
                ->whereHas('employee', fn ($employee) => $employee->whereIn('office_id', $officeIds))));
    }
}
