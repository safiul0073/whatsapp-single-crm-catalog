<?php

namespace App\Modules\Commerce\Http\Controllers\Api\Owner;

use App\Http\Controllers\Controller;
use App\Modules\Commerce\Http\Requests\CustomerRetentionRequest;
use App\Modules\Commerce\Http\Requests\FollowUpSettingsRequest;
use App\Modules\Commerce\Models\FollowUp;
use App\Modules\Commerce\Models\FollowUpSetting;
use App\Modules\Commerce\Services\CustomerRetentionService;
use App\Modules\Crm\Http\Requests\StoreCrmTaskRequest;
use App\Modules\Crm\Services\TaskService;
use App\Modules\MessageTemplates\Models\MessageTemplate;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Keeping customers in the owner web app: who to contact, reminders for the team and messages after delivery. */
class OwnerCustomerRetentionController extends Controller
{
    public function __construct(protected CustomerRetentionService $retention) {}

    public function index(CustomerRetentionRequest $request): JsonResponse
    {
        $user = $request->user();
        $list = $request->listKey();
        $summary = $this->retention->summary($this->storeId($request));
        $people = $this->retention->page($this->storeId($request), $list, $user, trim((string) $request->validated('search')));
        $chats = $user->can('commerce.live-sales.view');

        return response()->json([
            'data' => $people->getCollection()->map(fn (array $row): array => [
                ...collect($row)->only(['contact_id', 'customer_id', 'name', 'phone', 'orders', 'spent', 'favorites', 'agreed', 'refused'])->all(),
                'last_order_at' => $row['last_order']->toIso8601String(),
                'last_contact_at' => $row['last_contact']?->toIso8601String(),
                'reminder_at' => $row['task']?->due_at?->toIso8601String(),
                'chat_url' => $chats && $row['visitor_id'] ? route('user.commerce.live-chat.index', ['visitor' => $row['visitor_id']]) : null,
            ])->values(),
            'meta' => [
                'list' => $list,
                'lists' => collect(CustomerRetentionService::lists())->map(fn (array $item, string $key): array => ['key' => $key, ...$item, 'count' => $summary['lists'][$key]])->values(),
                'customers' => $summary['customers'],
                'repeat_rate' => $summary['repeat_rate'],
                'can' => [
                    'save_category' => $user->can('commerce.customers.manage'),
                    'remind' => $user->can('crm.manage'),
                ],
                'page' => $people->currentPage(),
                'pages' => $people->lastPage(),
                'from' => $people->firstItem(),
                'to' => $people->lastItem(),
                'total' => $people->total(),
            ],
        ]);
    }

    public function saveCategory(CustomerRetentionRequest $request): JsonResponse
    {
        $saved = $this->retention->saveAsCategory($this->storeId($request), $request->listKey());

        return response()->json([
            'message' => trans_choice('The category “:name” now holds :count customer.|The category “:name” now holds :count customers.', $saved['count'], $saved),
            'data' => ['campaign_url' => $request->user()->can('campaigns.create') ? route('user.campaigns.create', ['audience_type' => 'tags', 'audience_ids' => [$saved['tag_id']]]) : null],
        ]);
    }

    /** A reminder for the team, kept with the other tasks of the CRM. */
    public function remind(StoreCrmTaskRequest $request, TaskService $tasks): JsonResponse
    {
        $task = $tasks->create($this->storeId($request), $request->validated(), $request->user());

        return response()->json(['message' => __('Reminder saved.'), 'data' => ['id' => $task->id]], 201);
    }

    public function followUps(Request $request): JsonResponse
    {
        $storeId = $this->storeId($request);
        $log = $this->retention->followUpLog($storeId);

        return response()->json([
            'data' => $this->settings(FollowUpSetting::forWorkspace($storeId)),
            'meta' => [
                'templates' => $this->retention->followUpTemplates($storeId)->map(fn (MessageTemplate $template): array => $template->only(['id', 'name', 'language'])),
                'can_manage' => $request->user()->can('commerce.customers.manage'),
                'log' => $log->getCollection()->map(fn (FollowUp $row): array => [
                    'id' => $row->id,
                    'name' => $row->contact?->name,
                    'days' => $row->days,
                    'order' => $row->order?->number,
                    'status' => $row->status,
                    'channel' => $row->channel,
                    'reason' => $row->reasonLabel(),
                    'created_at' => $row->created_at?->toIso8601String(),
                ])->values(),
                'page' => $log->currentPage(),
                'pages' => $log->lastPage(),
                'from' => $log->firstItem(),
                'to' => $log->lastItem(),
                'total' => $log->total(),
            ],
        ]);
    }

    public function updateFollowUps(FollowUpSettingsRequest $request): JsonResponse
    {
        $settings = $this->retention->saveFollowUps($this->storeId($request), $request->validated());

        return response()->json([
            'message' => $settings->enabled ? __('Saved. Follow-ups are on.') : __('Saved. Follow-ups are off.'),
            'data' => $this->settings($settings),
        ]);
    }

    /** @return array<string, mixed> */
    private function settings(FollowUpSetting $settings): array
    {
        return [
            'enabled' => (bool) $settings->enabled,
            'first_channel' => $settings->first_channel,
            'whatsapp_template_id' => $settings->whatsapp_template_id,
            'task_when_unreachable' => (bool) $settings->task_when_unreachable,
            'steps' => collect($settings->allSteps())->map(fn (array $step, int $days): array => ['days' => $days, 'offer' => FollowUpSetting::needsConsent($days), ...$step])->values(),
        ];
    }

    private function storeId(Request $request): int
    {
        return (int) $request->attributes->get('mobile_workspace_id');
    }
}
