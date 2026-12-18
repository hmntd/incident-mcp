<?php

namespace App\Services\Notifications\Contracts;

use App\Services\Notifications\IncidentNotification;

interface NotificationChannel
{
    public function name(): string;

    public function isEnabled(): bool;

    public function send(IncidentNotification $notification): void;
}
