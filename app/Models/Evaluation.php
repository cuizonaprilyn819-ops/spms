<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Evaluation extends Model
{
    protected $fillable = [
        'employee_id',
        'performance_target_id',
        'ipcr_id',
        'quality_rating',
        'efficiency_rating',
        'timeliness_rating',
        'rating',
        'computed_rating',
        'adjectival_rating',
        'remarks',
        'rated_by',
    ];

    protected function casts(): array
    {
        return [
            'quality_rating' => 'decimal:2',
            'efficiency_rating' => 'decimal:2',
            'timeliness_rating' => 'decimal:2',
            'rating' => 'decimal:2',
            'computed_rating' => 'decimal:2',
        ];
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'employee_id');
    }

    public function performanceTarget(): BelongsTo
    {
        return $this->belongsTo(PerformanceTarget::class);
    }

    public function ratedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'rated_by');
    }

    public function ipcr(): BelongsTo
    {
        return $this->belongsTo(Ipcr::class);
    }

    public function getTargetTitleAttribute(): string
    {
        return $this->performanceTarget?->target ?? $this->ipcr?->officeTarget?->title ?? $this->ipcr?->title ?? 'Target unavailable';
    }

    public function getTargetWeightAttribute(): float
    {
        return (float) ($this->performanceTarget?->weight ?? $this->ipcr?->officeTarget?->weight ?? 0);
    }

    public function getTargetIndicatorAttribute(): ?string
    {
        return $this->performanceTarget?->success_indicator ?? $this->ipcr?->success_indicators;
    }

    public static function computeRating(float $rating, float $weight): float
    {
        return round($rating * ($weight / 100), 2);
    }

    public static function computeAverage(float $quality, float $efficiency, float $timeliness): float
    {
        return round(($quality + $efficiency + $timeliness) / 3, 2);
    }

    /** BOR-approved SPMS, printed page 17. Only the final average uses these bands. */
    public static function finalAdjectivalRating(float $score): string
    {
        $score = round($score, 2);

        return match (true) {
            $score >= 4.51 => 'Outstanding',
            $score >= 3.50 => 'Very Satisfactory',
            $score >= 2.51 => 'Satisfactory',
            $score >= 1.50 => 'Unsatisfactory',
            default => 'Poor',
        };
    }

    public static function adjectivalRating(float $rating): string
    {
        return match (true) {
            $rating >= 4.5 => 'Outstanding',
            $rating >= 3.5 => 'Very Satisfactory',
            $rating >= 2.5 => 'Satisfactory',
            $rating >= 1.5 => 'Unsatisfactory',
            default => 'Poor',
        };
    }
}
