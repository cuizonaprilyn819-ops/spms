<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PcrScorecard extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['layout' => 'array', 'decisions' => 'array', 'assessment' => 'array', 'reviewed_at' => 'datetime'];
    }

    public function actorId(): ?int
    {
        return match ($this->stage) {
            'assessment' => $this->assessor_id,
            'review' => $this->reviewer_id,
            'approval' => $this->approver_id,
            default => null,
        };
    }

    public function record(User $actor, string $action, ?string $notes = null): void
    {
        $this->decisions = [...$this->decisions, [
            'user' => $actor->id, 'name' => $actor->name, 'action' => $action,
            'at' => now()->toIso8601String(), 'notes' => $notes,
        ]];
        $this->version++;
        $this->save();
    }
}
