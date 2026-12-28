<?php

namespace App\Modules\Chatbots\Http\Controllers\Api\Owner;

use App\Http\Controllers\Controller;
use App\Modules\AiSettings\Services\AiSettingsService;
use App\Modules\Chatbots\Http\Requests\Api\Owner\OwnerChatbotPersonaRequest;
use App\Modules\Chatbots\Http\Requests\Api\Owner\OwnerChatbotTestRequest;
use App\Modules\Chatbots\Http\Requests\ChannelAiSettingsRequest;
use App\Modules\Chatbots\Http\Requests\StoreChatbotRequest;
use App\Modules\Chatbots\Models\Chatbot;
use App\Modules\Chatbots\Services\ChannelAiReplyService;
use App\Modules\Chatbots\Services\ChatbotPersonaGeneratorService;
use App\Modules\Chatbots\Services\ChatbotService;
use App\Modules\Chatbots\Services\ClaudeReplyService;
use App\Modules\KnowledgeBases\Models\KnowledgeBase;
use App\Modules\MarketingChannels\Services\WorkspaceResolver;
use App\Modules\Shared\Traits\AnswersOwnerApi;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class OwnerChatbotController extends Controller
{
    use AnswersOwnerApi;

    public function __construct(protected ChatbotService $chatbots, protected WorkspaceResolver $workspaces) {}

    public function index(Request $request): JsonResponse
    {
        return $this->page($this->chatbots->listForUser($request->user(), $request->only(['status', 'q'])), fn (Chatbot $chatbot): array => [
            ...$chatbot->only(['id', 'name', 'persona']),
            'is_active' => (bool) $chatbot->is_active,
            'knowledge' => $chatbot->knowledgeBases->map(fn (KnowledgeBase $base): array => $base->only(['id', 'name']))->values(),
            'updated_at' => $chatbot->updated_at?->toIso8601String(),
        ], ['stats' => $this->chatbots->statsForUser($request->user())]);
    }

    public function create(Request $request): JsonResponse
    {
        return response()->json(['data' => ['knowledge' => $this->knowledge($request)]]);
    }

    public function config(Request $request, string $workspace, string $chatbot): JsonResponse
    {
        $chatbot = $this->chatbot($request, $chatbot)->load('knowledgeBases');

        return response()->json(['data' => [
            ...$chatbot->only(['id', 'name', 'persona', 'greeting', 'max_tokens']),
            'temperature' => (float) $chatbot->temperature,
            'confidence_threshold' => (float) $chatbot->confidence_threshold,
            'fallback_only_knowledge_base' => (bool) $chatbot->fallback_only_knowledge_base,
            'handoff_on_request' => $chatbot->handoffEnabled('on_request'),
            'handoff_on_unsure' => $chatbot->handoffEnabled('on_unsure'),
            'handoff_off_hours' => (bool) data_get($chatbot->handoff_rules, 'off_hours', false),
            'handoff_message' => data_get($chatbot->handoff_rules, 'message'),
            'is_active' => (bool) $chatbot->is_active,
            'knowledge_bases' => $chatbot->knowledgeBases->pluck('id'),
            'knowledge' => $this->knowledge($request),
        ]]);
    }

    public function store(StoreChatbotRequest $request): JsonResponse
    {
        return $this->done(__('Chatbot created.'), ['id' => $this->chatbots->create($request->user(), $request->validated())->id], 201);
    }

    public function update(StoreChatbotRequest $request, string $workspace, string $chatbot): JsonResponse
    {
        $this->chatbots->update($request->user(), $this->chatbot($request, $chatbot), $request->validated());

        return $this->done(__('Chatbot saved.'));
    }

    public function toggle(Request $request, string $workspace, string $chatbot): JsonResponse
    {
        $chatbot = $this->chatbots->toggle($request->user(), $this->chatbot($request, $chatbot));

        return $this->done($chatbot->is_active ? __('Chatbot is on.') : __('Chatbot is paused.'), ['is_active' => (bool) $chatbot->is_active]);
    }

    public function destroy(Request $request, string $workspace, string $chatbot): JsonResponse
    {
        $this->chatbots->delete($request->user(), $this->chatbot($request, $chatbot));

        return $this->done(__('Chatbot deleted.'));
    }

    public function test(OwnerChatbotTestRequest $request, ClaudeReplyService $replies, AiSettingsService $settings, string $workspace, string $chatbot): JsonResponse
    {
        $chatbot = $this->chatbot($request, $chatbot)->load('knowledgeBases');
        abort_if(! app()->runningUnitTests() && ! $settings->hasConfiguredProvider($settings->textProvider()), 422, __('AI is not set up on this platform yet. Ask support.'));
        $draft = $replies->draftReply($request->validated('message'), ['chatbot' => $chatbot, 'charge' => false]);

        return response()->json(['data' => ['reply' => $draft['reply'] ?? '', 'handoff' => (bool) ($draft['handoff'] ?? false), 'sources' => array_values((array) data_get($draft, 'context.sources_used', []))]]);
    }

    public function persona(OwnerChatbotPersonaRequest $request, ChatbotPersonaGeneratorService $personas): JsonResponse
    {
        $bases = KnowledgeBase::query()->where('workspace_id', $this->storeId($request))->whereIn('id', $request->validated('knowledge_bases') ?? [])->get();

        return response()->json(['data' => ['persona' => $personas->generate($request->validated(), $bases, $this->storeId($request))['persona'] ?? '']]);
    }

    public function channels(Request $request, ChannelAiReplyService $channels): JsonResponse
    {
        return response()->json(['data' => [
            'channels' => $channels->settings($this->workspaces->current($request->user())),
            'chatbots' => Chatbot::query()->where('workspace_id', $this->storeId($request))->where('is_active', true)->orderBy('name')->get()->map(fn (Chatbot $chatbot): array => $chatbot->only(['id', 'name'])),
        ]]);
    }

    public function updateChannels(ChannelAiSettingsRequest $request, ChannelAiReplyService $channels): JsonResponse
    {
        $channels->updateSettings($this->workspaces->current($request->user()), (array) $request->validated('channels', []));

        return $this->done(__('AI replies saved.'));
    }

    protected function chatbot(Request $request, string $id): Chatbot
    {
        return Chatbot::query()->where('workspace_id', $this->storeId($request))->findOrFail($id);
    }

    /** @return array<int, array<string, mixed>> */
    protected function knowledge(Request $request): array
    {
        return KnowledgeBase::query()->where('workspace_id', $this->storeId($request))->latest()->get()
            ->map(fn (KnowledgeBase $base): array => $base->only(['id', 'name', 'status', 'sources_count']))->all();
    }
}
