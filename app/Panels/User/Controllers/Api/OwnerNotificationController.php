<?php

namespace App\Panels\User\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Modules\NotificationTemplates\Services\OwnerAlertService;
use App\Modules\SystemNotifications\Models\SystemNotification;
use App\Modules\SystemNotifications\Services\SystemNotificationService;
use App\Panels\User\Requests\AlertSettingsRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

class OwnerNotificationController extends Controller
{
    private const PER_PAGE = 20;

    public function __construct(
        protected SystemNotificationService $notifications,
        protected OwnerAlertService $alerts,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $status = $request->query('status');
        $page = $this->notifications->listPaginated($request->user(), ['status' => in_array($status, ['read', 'unread'], true) ? $status : null], self::PER_PAGE);

        return response()->json([
            'data' => collect($page->items())->map(fn (SystemNotification $notification): array => [
                'id' => $notification->id,
                'title' => $notification->getTitle(),
                'body' => $notification->getBody(),
                'tone' => $notification->getType(),
                'alert' => $notification->data['alert'] ?? null,
                'url' => $notification->getUrl(),
                'store_id' => $notification->data['workspace_id'] ?? null,
                'read' => $notification->isRead(),
                'at' => $notification->created_at->toIso8601String(),
            ])->all(),
            'meta' => ['page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total()],
        ]);
    }

    /** Asked for every few seconds by open pages: the unread count and alerts since the last look. */
    public function alerts(Request $request): JsonResponse
    {
        $after = max(0, $request->integer('after'));

        return response()->json(['data' => [
            'unread' => $this->notifications->getUnreadCount($request->user()),
            'alerts' => $after > 0 ? $this->alerts->since($request->user(), Carbon::createFromTimestamp($after)) : [],
            'now' => now()->getTimestamp(),
        ]]);
    }

    public function markRead(Request $request, string $notification): JsonResponse
    {
        SystemNotification::forNotifiable($request->user())->findOrFail($notification)->markAsRead();

        return response()->json(['message' => __('Marked as read.')]);
    }

    public function markAllRead(Request $request): JsonResponse
    {
        $this->notifications->markAllAsRead($request->user());

        return response()->json(['message' => __('All notifications marked as read.')]);
    }

    public function settings(Request $request): JsonResponse
    {
        $chosen = $this->alerts->preferences($request->user());

        return response()->json(['data' => [
            'types' => collect($this->alerts->types())->map(fn (array $type, string $key): array => [
                'key' => $key,
                'label' => $type['label'],
                'hint' => $type['hint'],
                'channels' => $chosen[$key],
            ])->values(),
            'push_key' => $this->alerts->pushKey(),
        ]]);
    }

    public function updateSettings(AlertSettingsRequest $request): JsonResponse
    {
        $this->alerts->savePreferences($request->user(), (array) $request->validated('alerts'));

        return response()->json(['message' => __('Alert settings saved.')]);
    }
}
