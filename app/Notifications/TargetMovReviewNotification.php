<?php

namespace App\Notifications;

use App\Models\TargetMov;
use Illuminate\Notifications\Notification;

class TargetMovReviewNotification extends Notification
{
    public function __construct(private TargetMov $file, private string $decision, private ?string $remarks = null) {}

    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function toArray(object $notifiable): array
    {
        [$title, $message] = match ($this->decision) {
            'approved' => ['MOV approved for rating', 'The Planning Officer approved the evidence. The office head can rate the submitted IPCR.'],
            'returned' => ['MOV returned for revision', 'The Planning Officer requested corrections. '.$this->remarks],
            default => ['MOV awaiting approval', 'Review the latest evidence and approve it or return it with a reason.'],
        };

        return [
            'title' => $title,
            'message' => $this->file->target->title.'. '.$message,
            'target_id' => $this->file->office_target_id,
            'url' => route('office-targets.show', $this->file->office_target_id, false).'#target-movs',
        ];
    }
}
