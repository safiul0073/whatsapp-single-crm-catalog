<?php

namespace App\Modules\Crm\Http\Controllers\Api\Owner;

use App\Http\Controllers\Controller;
use App\Modules\Crm\Enums\CrmTaskStatus;
use App\Modules\Crm\Http\Requests\AssignCrmLeadRequest;
use App\Modules\Crm\Http\Requests\DeleteCrmStageRequest;
use App\Modules\Crm\Http\Requests\ManageCrmRequest;
use App\Modules\Crm\Http\Requests\MarkCrmLeadLostRequest;
use App\Modules\Crm\Http\Requests\MoveCrmLeadRequest;
use App\Modules\Crm\Http\Requests\StoreCrmLeadRequest;
use App\Modules\Crm\Http\Requests\StoreCrmNoteRequest;
use App\Modules\Crm\Http\Requests\StoreCrmPipelineRequest;
use App\Modules\Crm\Http\Requests\StoreCrmStageRequest;
use App\Modules\Crm\Http\Requests\StoreCrmTaskRequest;
use App\Modules\Crm\Models\CrmActivity;
use App\Modules\Crm\Models\CrmLead;
use App\Modules\Crm\Models\CrmPipeline;
use App\Modules\Crm\Models\CrmTask;
use App\Modules\Crm\Services\ContactTimelineService;
use App\Modules\Crm\Services\CRMLeadService;
use App\Modules\Crm\Services\LeadAssignmentService;
use App\Modules\Crm\Services\PipelineService;
use App\Modules\Crm\Services\TaskService;
use App\Modules\Shared\Traits\AnswersOwnerApi;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** The sales board: deals in stages, their notes and their follow-ups. */
class OwnerCrmController extends Controller
{
    use AnswersOwnerApi;

    public function __construct(
        protected PipelineService $pipelines,
        protected CRMLeadService $leads,
        protected TaskService $tasks,
        protected LeadAssignmentService $assignments,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $storeId = $this->storeId($request);
        $pipelines = $this->pipelines->pipelinesForWorkspace($storeId);
        $current = $request->integer('pipeline') ? $pipelines->firstWhere('id', $request->integer('pipeline')) : null;
        $current ??= $pipelines->firstWhere('is_default', true);

        return response()->json(['data' => [
            'pipeline_id' => $current->id,
            'pipelines' => $pipelines->map(fn (CrmPipeline $pipeline): array => [
                ...$pipeline->only(['id', 'name', 'is_default']),
                'stages' => $pipeline->stages->map->only(['id', 'name', 'color', 'position'])->values(),
            ]),
            'leads' => $this->leads->boardLeads($storeId, $current->id, $request->only(['q', 'status', 'source', 'assigned_to']))->map($this->lead(...))->values(),
            'agents' => $this->agents($storeId),
        ]]);
    }

    public function show(Request $request, ContactTimelineService $timeline, string $workspace, int $lead): JsonResponse
    {
        $storeId = $this->storeId($request);
        $model = $this->leads->leadForWorkspace($storeId, $lead)->loadMissing('contact.tags');

        return response()->json(['data' => [
            ...$this->lead($model),
            'stages' => $model->pipeline->stages()->orderBy('position')->get(['id', 'name']),
            'agents' => $this->agents($storeId),
            'conversation_id' => $request->user()->can('inbox.view') ? $model->conversation_id : null,
            'tasks' => array_values(array_filter($timeline->openTasks($storeId, $model->contact_id), fn (array $task): bool => $task['lead_id'] === $model->id)),
            'history' => $model->activities()->with('creator')->latest('id')->limit(50)->get()->map(fn (CrmActivity $activity): array => [
                'id' => $activity->id,
                'type' => $activity->type->value,
                'title' => $activity->title,
                'description' => $activity->description,
                'actor' => $activity->creator?->name,
                'occurred_at' => $activity->created_at?->toIso8601String(),
            ]),
        ]]);
    }

    public function storeLead(StoreCrmLeadRequest $request): JsonResponse
    {
        $lead = $this->leads->createOrUpdate($this->storeId($request), (int) $request->validated('contact_id'), $request->validated(), $request->user());

        return $this->done(__('Deal saved.'), ['id' => $lead->id], 201);
    }

    public function moveLead(MoveCrmLeadRequest $request, string $workspace, int $lead): JsonResponse
    {
        $moved = $this->leads->moveStage($this->storeId($request), $lead, (int) $request->validated('stage_id'), $request->user());

        return $this->done(__('Moved to :stage.', ['stage' => $moved->stage?->name]));
    }

    public function assignLead(AssignCrmLeadRequest $request, string $workspace, int $lead): JsonResponse
    {
        $this->assignments->assign($this->storeId($request), $lead, (int) $request->validated('assigned_to'), $request->user());

        return $this->done(__('Deal given to a new person.'));
    }

    public function addNote(StoreCrmNoteRequest $request, string $workspace, int $lead): JsonResponse
    {
        $this->leads->addNote($this->storeId($request), $lead, $request->validated('description'), $request->user());

        return $this->done(__('Note added.'), status: 201);
    }

    public function addContactNote(StoreCrmNoteRequest $request, string $workspace, int $contact): JsonResponse
    {
        $this->leads->addContactNote($this->storeId($request), $contact, $request->validated('description'), $request->user());

        return $this->done(__('Note added.'), status: 201);
    }

    public function markWon(ManageCrmRequest $request, string $workspace, int $lead): JsonResponse
    {
        $this->leads->markWon($this->storeId($request), $lead, $request->user());

        return $this->done(__('Deal marked as won.'));
    }

    public function markLost(MarkCrmLeadLostRequest $request, string $workspace, int $lead): JsonResponse
    {
        $this->leads->markLost($this->storeId($request), $lead, $request->validated('lost_reason'), $request->user());

        return $this->done(__('Deal marked as lost.'));
    }

    public function storeTask(StoreCrmTaskRequest $request): JsonResponse
    {
        return $this->done(__('Follow-up saved.'), ['id' => $this->tasks->create($this->storeId($request), $request->validated(), $request->user())->id], 201);
    }

    public function completeTask(ManageCrmRequest $request, string $workspace, int $task): JsonResponse
    {
        $this->tasks->updateStatus($this->storeId($request), $this->pending($request, $task), CrmTaskStatus::Completed, $request->user());

        return $this->done(__('Follow-up done.'));
    }

    public function cancelTask(ManageCrmRequest $request, string $workspace, int $task): JsonResponse
    {
        $this->tasks->updateStatus($this->storeId($request), $this->pending($request, $task), CrmTaskStatus::Cancelled, $request->user());

        return $this->done(__('Follow-up cancelled.'));
    }

    public function storePipeline(StoreCrmPipelineRequest $request): JsonResponse
    {
        return $this->done(__('Pipeline created.'), ['id' => $this->pipelines->create($this->storeId($request), $request->validated())->id], 201);
    }

    public function updatePipeline(StoreCrmPipelineRequest $request, string $workspace, int $pipeline): JsonResponse
    {
        $this->pipelines->update($this->storeId($request), $pipeline, $request->validated());

        return $this->done(__('Pipeline updated.'));
    }

    public function destroyPipeline(ManageCrmRequest $request, string $workspace, int $pipeline): JsonResponse
    {
        $this->pipelines->delete($this->storeId($request), $pipeline);

        return $this->done(__('Pipeline deleted.'));
    }

    public function storeStage(StoreCrmStageRequest $request, string $workspace, int $pipeline): JsonResponse
    {
        return $this->done(__('Stage added.'), ['id' => $this->pipelines->createStage($this->storeId($request), $pipeline, $request->validated())->id], 201);
    }

    public function updateStage(StoreCrmStageRequest $request, string $workspace, int $stage): JsonResponse
    {
        $this->pipelines->updateStage($this->storeId($request), $stage, $request->validated());

        return $this->done(__('Stage updated.'));
    }

    public function destroyStage(DeleteCrmStageRequest $request, string $workspace, int $stage): JsonResponse
    {
        $this->pipelines->deleteStage($this->storeId($request), $stage, $request->validated('replacement_stage_id'));

        return $this->done(__('Stage deleted.'));
    }

    protected function pending(Request $request, int $task): int
    {
        $model = CrmTask::query()->where('workspace_id', $this->storeId($request))->findOrFail($task);
        abort_unless($model->status === CrmTaskStatus::Pending, 422, __('This follow-up is already closed.'));

        return $model->id;
    }

    /** @return list<array{id: int, name: string}> */
    protected function agents(int $storeId): array
    {
        return $this->assignments->assignableUsers($storeId)->map(fn ($user): array => ['id' => $user->id, 'name' => $user->name])->values()->all();
    }

    /** @return array<string, mixed> */
    protected function lead(CrmLead $lead): array
    {
        return [
            ...$lead->only(['id', 'title', 'value', 'pipeline_id', 'stage_id', 'assigned_to', 'lost_reason']),
            'source' => $lead->source->value,
            'status' => $lead->status->value,
            'assignee' => $lead->assignee?->name,
            'contact' => $lead->contact ? [...$lead->contact->only(['id', 'name', 'phone', 'email']), 'tags' => $lead->contact->tags->map->only(['id', 'name', 'color'])->values()] : null,
            'next_follow_up_at' => $lead->next_follow_up_at?->toIso8601String(),
            'updated_at' => $lead->updated_at?->toIso8601String(),
        ];
    }
}
