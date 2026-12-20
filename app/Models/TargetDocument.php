<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class TargetDocument extends Model
{
    public const MAX_UPLOAD_KIB = 20 * 1024;

    public static function uploadLimitBytes(): int
    {
        $phpLimit = ini_parse_quantity((string) ini_get('upload_max_filesize'));
        $appLimit = self::MAX_UPLOAD_KIB * 1024;

        return $phpLimit > 0 ? min($phpLimit, $appLimit) : $appLimit;
    }

    public function evaluationCycle()
    {
        return $this->belongsTo(EvaluationCycle::class);
    }

    protected $fillable = ['created_by', 'workspace_office_id', 'evaluation_cycle_id', 'original_name', 'path', 'mime_type', 'status', 'summary', 'error', 'content_hash', 'analysis_token'];

    public function workspaceOffice()
    {
        return $this->belongsTo(Office::class);
    }

    public function uploader()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function isManual(): bool
    {
        // Manually entered targets have no source file.
        return $this->path === '';
    }

    public function drafts(): HasMany
    {
        return $this->hasMany(TargetDocumentDraft::class);
    }
}
