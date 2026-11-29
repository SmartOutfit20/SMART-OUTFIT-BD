<?php

namespace App\Notifications;

use Illuminate\Notifications\Notification;

class SystemNotice extends Notification
{
    /** @param 'info'|'success'|'warning'|'danger' $level */
    public function __construct(
        private readonly string $title,
        private readonly string $body,
        private readonly string $level = 'info',
        private readonly ?string $url = null,
    ) {}

    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function toArray(object $notifiable): array
    {
        return [
            'title' => $this->title,
            'body' => $this->body,
            'level' => $this->level,
            'url' => $this->url,
        ];
    }
}
