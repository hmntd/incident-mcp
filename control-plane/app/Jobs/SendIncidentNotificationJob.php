<?php

namespace App\Jobs;

use App\Services\Notifications\IncidentNotification;
use App\Services\Notifications\NotificationDispatcher;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class SendIncidentNotificationJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /**
     * @var array<int, int>
     */
    public array $backoff = [5, 15, 30];

    /**
     * @param  array<string, mixed>  $notificationPayload
     */
    public function __construct(public readonly array $notificationPayload) {}

    public function handle(NotificationDispatcher $dispatcher): void
    {
        $dispatcher->send(IncidentNotification::fromArray($this->notificationPayload));
    }
}
