<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TargetDocumentDraft extends Model
{
    public function proposalVersion(): string
    {
        return hash('sha256', $this->getRawOriginal('proposal'));
    }

    protected $fillable = ['proposal', 'office_target_id'];

    protected function casts(): array
    {
        return ['proposal' => 'array'];
    }

    public function document(): BelongsTo
    {
        return $this->belongsTo(TargetDocument::class, 'target_document_id');
    }

    public static function goalHeading(?string $category, int|float|string|null $weight): string
    {
        $category = trim($category ?? '');
        if ($category === '') {
            return 'Goal not identified';
        }

        return $weight === null ? $category : $category.' ('.rtrim(rtrim(number_format($weight, 2, '.', ''), '0'), '.').'%)';
    }

    public function goalGroupHeading(): string
    {
        $hierarchy = $this->proposal['goal_hierarchy'] ?? [];

        return self::goalHeading($hierarchy['category'] ?? null, $hierarchy['category_weight'] ?? null);
    }
}
