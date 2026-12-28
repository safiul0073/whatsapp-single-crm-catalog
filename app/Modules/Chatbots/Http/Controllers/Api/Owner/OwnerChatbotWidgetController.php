<?php

namespace App\Modules\Chatbots\Http\Controllers\Api\Owner;

use App\Http\Controllers\Controller;
use App\Modules\Chatbots\Http\Requests\StoreChatbotWidgetRequest;
use App\Modules\Chatbots\Models\Chatbot;
use App\Modules\Chatbots\Models\ChatbotWidget;
use App\Modules\Chatbots\Services\ChatbotWidgetService;
use App\Modules\Shared\Traits\AnswersOwnerApi;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class OwnerChatbotWidgetController extends Controller
{
    use AnswersOwnerApi;

    public function __construct(protected ChatbotWidgetService $widgets) {}

    public function index(Request $request): JsonResponse
    {
        return $this->page($this->widgets->listForUser($request->user()), fn (ChatbotWidget $widget): array => [...$this->row($widget), 'visitors' => (int) $widget->sessions_count], [
            'chatbots' => Chatbot::query()->where('workspace_id', $this->storeId($request))->where('is_active', true)->orderBy('name')->get()->map(fn (Chatbot $chatbot): array => $chatbot->only(['id', 'name'])),
        ]);
    }

    public function store(StoreChatbotWidgetRequest $request): JsonResponse
    {
        return $this->done(__('Website chat created.'), $this->row($this->widgets->create($request->user(), $request->validated())), 201);
    }

    public function update(StoreChatbotWidgetRequest $request, string $workspace, string $widget): JsonResponse
    {
        return $this->done(__('Website chat saved.'), $this->row($this->widgets->update($request->user(), $this->widget($request, $widget), $request->validated())));
    }

    public function destroy(Request $request, string $workspace, string $widget): JsonResponse
    {
        $this->widgets->delete($request->user(), $this->widget($request, $widget));

        return $this->done(__('Website chat deleted.'));
    }

    protected function widget(Request $request, string $id): ChatbotWidget
    {
        return ChatbotWidget::query()->where('workspace_id', $this->storeId($request))->findOrFail($id);
    }

    /** @return array<string, mixed> */
    protected function row(ChatbotWidget $widget): array
    {
        return [
            ...$widget->only(['id', 'name', 'chatbot_id', 'greeting']),
            'chatbot' => $widget->chatbot?->name,
            'is_active' => (bool) $widget->is_active,
            'allowed_domains' => implode("\n", $widget->allowed_domains ?? []),
            'lead_fields' => $widget->lead_fields ?? [],
            'primary_color' => $widget->setting('primary_color', '#16a34a'),
            'position' => $widget->setting('position', 'right'),
            'launcher_label' => $widget->setting('launcher_label', 'Chat'),
            'automated_reply_enabled' => $widget->automatedReplyEnabled(),
            'code' => '<script src="'.route('widgets.chatbot.loader', $widget->public_token).'" async></script>',
        ];
    }
}
