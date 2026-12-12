<?php

namespace App\Http\Controllers\Api\V1\Notification;

use App\Http\Controllers\Controller;
use App\Models\NotificationPreference;
use App\Services\UserNotificationDeliveryService;
use App\Support\UserNotificationTypes;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class NotificationPreferenceController extends Controller
{
    public function __construct(
        private readonly UserNotificationDeliveryService $notifications,
    ) {}

    public function show(Request $request): JsonResponse
    {
        $user = $request->user();
        $this->notifications->ensurePreferences($user);

        $rows = NotificationPreference::query()
            ->where('user_id', $user->id)
            ->whereIn('type', UserNotificationTypes::preferenceKeys())
            ->orderBy('type')
            ->get(['type', 'in_app', 'email']);

        return response()->json(['data' => $rows]);
    }

    public function update(Request $request): JsonResponse
    {
        $user = $request->user();

        $validated = $request->validate([
            'preferences'   => ['required', 'array', 'min:1'],
            'preferences.*.type' => ['required', 'string', Rule::in(UserNotificationTypes::preferenceKeys())],
            'preferences.*.in_app' => ['required', 'boolean'],
            'preferences.*.email'  => ['required', 'boolean'],
        ]);

        $this->notifications->updatePreferences($user, $validated['preferences']);

        return $this->show($request);
    }
}
