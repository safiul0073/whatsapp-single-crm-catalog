<?php

namespace App\Modules\Automations\Http\Controllers\Api\Owner;

use App\Http\Controllers\Controller;
use App\Modules\Automations\Http\Requests\GenerateAutomationFlowRequest;
use App\Modules\Automations\Http\Requests\SaveAutomationRequest;
use App\Modules\Automations\Http\Requests\TestAutomationFlowRequest;
use App\Modules\Automations\Models\Automation;
use App\Modules\Automations\Services\AutomationFlowGenerator;
use App\Modules\Automations\Services\AutomationFlowTestService;
use App\Modules\Automations\Services\AutomationService;
use App\Modules\Chatbots\Models\Chatbot;
use App\Modules\Contacts\Models\ContactTag;
use App\Modules\Crm\Services\LeadAssignmentService;
use App\Modules\Crm\Services\PipelineService;
use App\Modules\MessageTemplates\Enums\MessageTemplateStatus;
use App\Modules\MessageTemplates\Models\MessageTemplate;
use App\Modules\PlansSubscriptions\Services\PlanLimitService;
use App\Modules\Shared\Traits\AnswersOwnerApi;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class OwnerAutomationController extends Controller
{
    use AnswersOwnerApi;

    private const AI_FEATURE = 'automation_ai_builder';

    public function __construct(protected AutomationService $automations, protected PlanLimitService $limits) {}

    public function index(Request $request): JsonResponse
    {
        $stats = $this->automations->statsForUser($request->user());

        return $this->page($this->automations->listForUser($request->user()), fn (Automation $automation): array => [
            ...$automation->only(['id', 'name', 'description', 'is_active']),
            'trigger' => $automation->trigger_label,
            'steps' => $automation->step_count,
            'runs' => (int) $automation->runs_count,
            'completed' => (int) $automation->completed_runs_count,
            'failed' => (int) $automation->failed_runs_count,
            'last_run_at' => $automation->last_run_at?->toIso8601String(),
        ], ['stats' => ['total' => $stats['total'], 'active' => $stats['active'], 'runs' => (int) $stats['runs'], 'completion' => $stats['completion']]]);
    }

    /** The choices the steps of a flow can use. */
    public function builder(Request $request, PipelineService $pipelines, LeadAssignmentService $people): JsonResponse
    {
        $store = $this->storeId($request);

        return response()->json(['data' => [
            'pipelines' => $pipelines->pipelinesForWorkspace($store)->map(fn ($pipeline): array => [
                ...$pipeline->only(['id', 'name', 'is_default']),
                'stages' => $pipeline->stages->map(fn ($stage): array => $stage->only(['id', 'name']))->values(),
            ])->values(),
            'tags' => ContactTag::query()->where('workspace_id', $store)->orderBy('name')->get()->map(fn (ContactTag $tag): array => $tag->only(['id', 'name'])),
            'agents' => $people->assignableUsers($store)->map(fn ($user): array => $user->only(['id', 'name']))->values(),
            'chatbots' => Chatbot::query()->where('workspace_id', $store)->where('is_active', true)->orderBy('name')->get()->map(fn (Chatbot $chatbot): array => $chatbot->only(['id', 'name'])),
            'templates' => MessageTemplate::query()->where('workspace_id', $store)->where('provider', 'whatsapp')->where('status', MessageTemplateStatus::Approved->value)->orderBy('name')->get()
                ->map(fn (MessageTemplate $template): array => $template->only(['id', 'name', 'language'])),
            'can_use_ai' => $this->limits->featureEnabled($store, self::AI_FEATURE),
        ]]);
    }

    public function edit(Request $request, string $workspace, string $automation): JsonResponse
    {
        $automation = $this->automation($request, $automation);

        return response()->json(['data' => [
            ...$automation->only(['id', 'name', 'description', 'is_active']),
            'nodes' => $automation->nodes ?? [],
            'edges' => $automation->edges ?? [],
        ]]);
    }

    public function store(SaveAutomationRequest $request): JsonResponse
    {
        return $this->done(__('Automation saved.'), ['id' => $this->automations->create($request->user(), $this->flow($request))->id], 201);
    }

    public function update(SaveAutomationRequest $request, string $workspace, string $automation): JsonResponse
    {
        $this->automations->update($request->user(), $this->automation($request, $automation), $this->flow($request));

        return $this->done(__('Automation saved.'));
    }

    public function toggle(Request $request, string $workspace, string $automation): JsonResponse
    {
        $automation = $this->automation($request, $automation);
        $types = collect($automation->nodes ?? [])->pluck('type');
        abort_if(! $automation->is_active && (! $types->contains('trigger') || ! $types->contains('action')), 422, __('Add a start and at least one action before you turn this on.'));
        $automation = $this->automations->toggle($request->user(), $automation);

        return $this->done($automation->is_active ? __('Automation is on.') : __('Automation is off.'), ['is_active' => $automation->is_active]);
    }

    public function destroy(Request $request, string $workspace, string $automation): JsonResponse
    {
        $this->automations->delete($request->user(), $this->automation($request, $automation));

        return $this->done(__('Automation deleted.'));
    }

    public function generate(GenerateAutomationFlowRequest $request, AutomationFlowGenerator $generator): JsonResponse
    {
        abort_unless($this->limits->featureEnabled($this->storeId($request), self::AI_FEATURE), 403, __('Building flows with AI is part of a higher plan.'));

        return response()->json(['data' => $generator->generate($request->user(), (string) $request->validated('prompt'))]);
    }

    public function testFlow(TestAutomationFlowRequest $request, AutomationFlowTestService $tester): JsonResponse
    {
        $result = $tester->test($request->user(), $request->validated('nodes'), $request->validated('edges') ?? [], $request->validated('message') ?? 'Can I get pricing details?');

        return response()->json(['data' => [
            'completed' => $result['completed'],
            'message' => $result['message'],
            'steps' => collect($result['steps'])->map(fn (array $step): array => [
                'node_id' => $step['node_id'], 'label' => $step['label'], 'status' => $step['status'] ?? null, 'summary' => $step['summary'] ?? null, 'port' => $step['port'] ?? null,
            ]),
        ]]);
    }

    /** @return array<string, mixed> */
    protected function flow(SaveAutomationRequest $request): array
    {
        return [...$request->validated(), 'nodes' => $request->decodedJson('nodes'), 'edges' => $request->decodedJson('edges'), 'activate' => $request->boolean('activate')];
    }

    protected function automation(Request $request, string $id): Automation
    {
        return Automation::query()->where('workspace_id', $this->storeId($request))->findOrFail($id);
    }
}
