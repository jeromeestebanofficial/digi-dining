<?php

namespace App\Services;

use App\Events\UserNotificationUnreadCountUpdated;
use App\Jobs\SendUserNotificationEmailJob;
use App\Models\NotificationPreference;
use App\Models\User;
use App\Models\UserNotification;
use App\Support\UserNotificationTypes;
use Illuminate\Support\Facades\DB;
use Ramsey\Uuid\Uuid;

class UserNotificationDeliveryService
{
    /**
     * Ensure one preference row per type for the user (defaults: in-app on, email off).
     */
    public function ensurePreferences(User $user): void
    {
        if (! $user->tenant_id) {
            return;
        }

        $tenantId = (string) $user->tenant_id;
        $now = now();

        // Load existing types in one query to avoid N+1.
        $existing = NotificationPreference::query()
            ->where('user_id', $user->id)
            ->pluck('type')
            ->flip();

        $inserts = [];
        foreach (UserNotificationTypes::preferenceKeys() as $type) {
            if ($existing->has($type)) {
                continue;
            }
            $inserts[] = [
                'id' => Uuid::uuid4()->toString(),
                'tenant_id' => $tenantId,
                'user_id' => $user->id,
                'type' => $type,
                'in_app' => 1,
                'email' => 0,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        if ($inserts) {
            // Concurrent requests can race past the existence check above; unique(user_id, type)
            // would then throw 1062. INSERT IGNORE skips duplicates safely.
            DB::table('notification_preferences')->insertOrIgnore($inserts);
        }
    }

    /**
     * @return array{in_app: bool, email: bool}
     */
    public function effectiveChannels(User $user, string $type): array
    {
        $this->ensurePreferences($user);

        $row = NotificationPreference::query()
            ->where('user_id', $user->id)
            ->where('type', $type)
            ->first();

        if (! $row) {
            return ['in_app' => true, 'email' => false];
        }

        return [
            'in_app' => (bool) $row->in_app,
            'email' => (bool) $row->email,
        ];
    }

    /**
     * Create in-app row (if enabled) and queue email (if enabled).
     */
    public function notify(User $user, string $type, string $title, string $body, array $data = []): ?UserNotification
    {
        if (! $user->tenant_id) {
            return null;
        }

        $channels = $this->effectiveChannels($user, $type);
        $model = null;

        if ($channels['in_app']) {
            $model = UserNotification::query()->create([
                'id' => Uuid::uuid4()->toString(),
                'tenant_id' => (string) $user->tenant_id,
                'user_id' => $user->id,
                'type' => $type,
                'title' => $title,
                'body' => $body,
                'data' => $data ?: null,
                'read_at' => null,
                'pinned_at' => null,
                'created_at' => now(),
            ]);
        }

        if ($channels['email']) {
            SendUserNotificationEmailJob::dispatch($user->id, $title, $body, $type);
        }

        broadcast(new UserNotificationUnreadCountUpdated((int) $user->id, $this->unreadCount($user)));

        return $model;
    }

    /**
     * Notify all active owners and managers in a tenant, scoped to a branch where relevant.
     * Owners (branch_id IS NULL) always receive the notification.
     */
    public function notifyTenantManagers(
        string $tenantId,
        ?string $branchId,
        string $type,
        string $title,
        string $body,
        array $data = []
    ): void {
        $recipients = User::query()
            ->where('tenant_id', $tenantId)
            ->where('is_active', true)
            ->whereHas('role', fn ($q) => $q->whereIn('name', ['owner', 'manager']))
            ->when($branchId, function ($q) use ($branchId) {
                // Owners have no branch_id; managers must be in the same branch.
                $q->where(function ($inner) use ($branchId) {
                    $inner->whereNull('branch_id')
                        ->orWhere('branch_id', $branchId);
                });
            })
            ->get();

        foreach ($recipients as $user) {
            $this->notify($user, $type, $title, $body, $data);
        }
    }

    public function markRead(User $user, string $id): bool
    {
        $n = UserNotification::query()
            ->where('tenant_id', $user->tenant_id)
            ->where('user_id', $user->id)
            ->where('id', $id)
            ->first();

        if (! $n || $n->read_at) {
            return (bool) $n;
        }

        $n->read_at = now();
        $n->save();

        broadcast(new UserNotificationUnreadCountUpdated((int) $user->id, $this->unreadCount($user)));

        return true;
    }

    public function markAllRead(User $user): int
    {
        $updated = UserNotification::query()
            ->where('tenant_id', $user->tenant_id)
            ->where('user_id', $user->id)
            ->whereNull('read_at')
            ->update(['read_at' => now()]);

        if ($updated > 0) {
            broadcast(new UserNotificationUnreadCountUpdated((int) $user->id, $this->unreadCount($user)));
        }

        return $updated;
    }

    public function unreadCount(User $user): int
    {
        return UserNotification::query()
            ->where('tenant_id', $user->tenant_id)
            ->where('user_id', $user->id)
            ->whereNull('read_at')
            ->count();
    }

    public function pin(User $user, string $id): bool
    {
        $n = UserNotification::query()
            ->where('tenant_id', $user->tenant_id)
            ->where('user_id', $user->id)
            ->where('id', $id)
            ->first();

        if (! $n) {
            return false;
        }

        $n->pinned_at = now();
        $n->save();

        return true;
    }

    public function unpin(User $user, string $id): bool
    {
        $n = UserNotification::query()
            ->where('tenant_id', $user->tenant_id)
            ->where('user_id', $user->id)
            ->where('id', $id)
            ->first();

        if (! $n) {
            return false;
        }

        $n->pinned_at = null;
        $n->save();

        return true;
    }

    public function delete(User $user, string $id): bool
    {
        return (bool) UserNotification::query()
            ->where('tenant_id', $user->tenant_id)
            ->where('user_id', $user->id)
            ->where('id', $id)
            ->delete();
    }

    /**
     * @param  array<int, array{type: string, in_app: bool, email: bool}>  $rows
     */
    public function updatePreferences(User $user, array $rows): void
    {
        $this->ensurePreferences($user);
        $allowed = array_flip(UserNotificationTypes::preferenceKeys());

        DB::transaction(function () use ($user, $rows, $allowed): void {
            foreach ($rows as $row) {
                $type = $row['type'] ?? '';
                if (! isset($allowed[$type])) {
                    continue;
                }
                NotificationPreference::query()
                    ->where('tenant_id', $user->tenant_id)
                    ->where('user_id', $user->id)
                    ->where('type', $type)
                    ->update([
                        'in_app' => ! empty($row['in_app']),
                        'email' => ! empty($row['email']),
                        'updated_at' => now(),
                    ]);
            }
        });
    }
}
