<?php

namespace App\Jobs;

use App\Mail\UserNotificationMail;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Mail;

class SendUserNotificationEmailJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public function __construct(
        public int $userId,
        public string $title,
        public string $body,
        public string $type,
    ) {}

    public function handle(): void
    {
        $user = User::query()->where('id', $this->userId)->first();
        if (! $user || ! $user->email) {
            return;
        }

        Mail::to($user->email)->send(new UserNotificationMail(
            name: $user->name ?? 'there',
            title: $this->title,
            body: $this->body,
            type: $this->type,
        ));
    }
}
