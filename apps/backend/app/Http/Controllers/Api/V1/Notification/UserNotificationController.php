<?php

namespace App\Http\Controllers\Api\V1\Notification;

use App\Http\Controllers\Controller;
use App\Models\UserNotification;
use App\Services\UserNotificationDeliveryService;
use App\Support\UserNotificationTypes;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class UserNotificationController extends Controller
{
    public function __construct(
        private readonly UserNotificationDeliveryService $notifications,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $this->notifications->ensurePreferences($user);

        $unreadOnly  = filter_var($request->query('unread_only', false), FILTER_VALIDATE_BOOL);
        $pinnedOnly  = filter_var($request->query('pinned_only', false), FILTER_VALIDATE_BOOL);
        $typeGroup   = $request->query('type_group', ''); // e.g. 'order', 'staff', 'billing'
        $perPage     = min(50, max(5, (int) $request->query('per_page', 20)));

        $q = UserNotification::query()
            ->where('tenant_id', $user->tenant_id)
            ->where('user_id', $user->id)
            ->orderByDesc('pinned_at')   // pinned items float to top within their group
            ->orderByDesc('created_at');

        if ($unreadOnly) {
            $q->whereNull('read_at');
        }

        if ($pinnedOnly) {
            $q->whereNotNull('pinned_at');
        }

        // Filter by type-group prefix: 'order' matches 'order.placed', 'order.ready', etc.
        if ($typeGroup !== '' && $typeGroup !== null) {
            $safePrefix = preg_replace('/[^a-z_]/', '', strtolower($typeGroup));
            if ($safePrefix !== '') {
                $q->where('type', 'like', $safePrefix . '.%');
            }
        }

        $paginator = $q->paginate($perPage);

        return response()->json([
            'data' => $paginator->items(),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page'    => $paginator->lastPage(),
                'per_page'     => $paginator->perPage(),
                'total'        => $paginator->total(),
            ],
        ]);
    }

    public function unreadCount(Request $request): JsonResponse
    {
        return response()->json([
            'count' => $this->notifications->unreadCount($request->user()),
        ]);
    }

    public function markRead(Request $request, string $id): JsonResponse
    {
        $ok = $this->notifications->markRead($request->user(), $id);

        if (! $ok) {
            return response()->json(['message' => 'Notification not found.'], 404);
        }

        return response()->json(['message' => 'OK']);
    }

    public function markAllRead(Request $request): JsonResponse
    {
        $n = $this->notifications->markAllRead($request->user());

        return response()->json(['message' => 'OK', 'updated' => $n]);
    }

    public function destroy(Request $request, string $id): JsonResponse
    {
        $deleted = $this->notifications->delete($request->user(), $id);

        if (! $deleted) {
            return response()->json(['message' => 'Notification not found.'], 404);
        }

        return response()->json(['message' => 'OK']);
    }

    public function pin(Request $request, string $id): JsonResponse
    {
        $ok = $this->notifications->pin($request->user(), $id);

        if (! $ok) {
            return response()->json(['message' => 'Notification not found.'], 404);
        }

        return response()->json(['message' => 'OK']);
    }

    public function unpin(Request $request, string $id): JsonResponse
    {
        $ok = $this->notifications->unpin($request->user(), $id);

        if (! $ok) {
            return response()->json(['message' => 'Notification not found.'], 404);
        }

        return response()->json(['message' => 'OK']);
    }
}
