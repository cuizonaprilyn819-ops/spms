<?php

namespace App\Notifications;

use Illuminate\Notifications\Notification;

class DeadlineReminderNotification extends Notification
{
    public function __construct(private readonly array $warning) {}

    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function toArray(object $notifiable): array
    {
        $item = $this->warning;
        $office = isset($item['switch_office']) ? 'Switch to '.$item['switch_office'].'. ' : '';

        return [
            'kind' => 'deadline_reminder',
            'title' => 'Deadline Reminder',
            'message' => $office.$item['type'].' '.$item['phase'].' · '.$item['title'].' is due on '.$item['due'].'. '.$item['state'].'.',
            'target_id' => $item['id'],
            'target_source' => $item['source'],
            'deadline' => $item['date'],
            'reminder_key' => $item['key'],
            'url' => $item['url'],
        ];
    }
}
