<?php
namespace App\Models;

use App\Services\TargetMovReview;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphOne;
class TargetMov extends Model
{
    public function analysis() { return $this->morphOne(EvidenceAnalysis::class, 'evidence'); }

    public function planningReview(): MorphOne
    {
        return $this->morphOne(WorkflowAudit::class, 'subject')->ofMany(['id' => 'max'],
            fn ($query) => $query->whereIn('action', [TargetMovReview::APPROVED, TargetMovReview::RETURNED, TargetMovReview::REVIEWED]));
    }

    protected $fillable = ['office_target_id', 'user_id', 'office_id', 'accomplishment', 'path', 'original_name', 'submission_context'];
    protected function casts(): array { return ['submission_context' => 'array']; }
    public function employee() { return $this->belongsTo(User::class, 'user_id'); }
    public function target() { return $this->belongsTo(OfficeTarget::class, 'office_target_id'); }
}
