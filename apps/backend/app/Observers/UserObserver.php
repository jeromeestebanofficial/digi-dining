<?php

namespace App\Observers;

use App\Models\User;
use App\Services\UserNotificationDeliveryService;

class UserObserver
{
    public function __construct(
        private readonly UserNotificationDeliveryService $notifications,
    ) {}

    public function created(User $user): void
    {
        $this->notifications->ensurePreferences($user);
    }
}
