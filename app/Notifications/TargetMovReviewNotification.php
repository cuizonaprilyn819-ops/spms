<?php

namespace App\Notifications;

use App\Models\TargetMov;
use Illuminate\Notifications\Notification;

class TargetMovReviewNotification extends Notification
{
    public function __construct(private TargetMov $file) {}

    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function toArray(object $notifiable): array
    {
        return [
            'title' => 'IPCR ready for Planning Officer review',
            'message' => $this->file->target->title.'. The office head approved the report. Review the evidence and select Done review.',
            'target_id' => $this->file->office_target_id,
            'url' => route('office-targets.show', $this->file->office_target_id, false).'#target-movs',
        ];
    }
}
