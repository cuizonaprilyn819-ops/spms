<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class PeriodPcrArchive extends Model
{
    public $timestamps = false;
    protected $guarded = [];

    protected function casts(): array
    {
        return ['summary' => 'array', 'snapshot' => 'array', 'archived_at' => 'datetime'];
    }

    public function scopeVisibleTo(Builder $query, User $viewer): Builder
    {
        if ($viewer->hasRole('Administrator')) {
            return $query;
        }

        // Historical access follows the people recorded at close, not future changes of office.
        return $query->where(fn ($q) => $q->where('owner_id', $viewer->id)
            ->orWhere('prepared_by', $viewer->id)->orWhere('reviewer_id', $viewer->id)
            ->orWhere('approved_by', $viewer->id));
    }

    public static function listing(User $user): Builder
    {
        return static::visibleTo($user)->select('id', 'type', 'report_id', 'summary', 'archived_at')
            ->latest('archived_at')->latest('id');
    }
}
