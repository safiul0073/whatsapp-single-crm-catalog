<?php

namespace App\Modules\KnowledgeBases\Http\Controllers\Api\Owner;

use App\Http\Controllers\Controller;
use App\Modules\KnowledgeBases\Http\Requests\StoreKnowledgeBaseRequest;
use App\Modules\KnowledgeBases\Http\Requests\StoreKnowledgeBaseSourceRequest;
use App\Modules\KnowledgeBases\Models\KnowledgeBase;
use App\Modules\KnowledgeBases\Models\KnowledgeBaseSource;
use App\Modules\KnowledgeBases\Services\KnowledgeBaseService;
use App\Modules\Shared\Traits\AnswersOwnerApi;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class OwnerKnowledgeBaseController extends Controller
{
    use AnswersOwnerApi;

    public function __construct(protected KnowledgeBaseService $bases) {}

    public function index(Request $request): JsonResponse
    {
        return $this->page($this->bases->listForUser($request->user(), $request->only(['status', 'q'])), fn (KnowledgeBase $base): array => $this->row($base), ['stats' => $this->bases->statsForUser($request->user())]);
    }

    public function show(Request $request, string $workspace, string $knowledgeBase): JsonResponse
    {
        $base = $this->base($request, $knowledgeBase)->loadCount('chatbots')->load('chatbots');

        return $this->page($base->sources()->latest()->paginate(20), fn (KnowledgeBaseSource $source): array => [
            ...$source->only(['id', 'title', 'type', 'url', 'status', 'error']),
            'kind' => data_get($source->metadata, 'kind', $source->type),
            'managed' => (bool) data_get($source->metadata, 'managed'),
            'file_name' => data_get($source->metadata, 'original_name'),
            'preview' => Str::limit((string) $source->content, 400),
            'chunks' => (int) $source->chunks_count,
            'last_indexed_at' => $source->last_indexed_at?->toIso8601String(),
        ], ['base' => [...$this->row($base), 'used_by' => $base->chatbots->map(fn ($chatbot): array => $chatbot->only(['id', 'name']))->values()]]);
    }

    public function store(StoreKnowledgeBaseRequest $request): JsonResponse
    {
        return $this->done(__('Knowledge base created.'), ['id' => $this->bases->create($request->user(), $request->validated())->id], 201);
    }

    public function update(StoreKnowledgeBaseRequest $request, string $workspace, string $knowledgeBase): JsonResponse
    {
        $this->bases->update($request->user(), $this->base($request, $knowledgeBase), $request->validated());

        return $this->done(__('Knowledge base saved.'));
    }

    public function destroy(Request $request, string $workspace, string $knowledgeBase): JsonResponse
    {
        $this->bases->delete($request->user(), $this->base($request, $knowledgeBase));

        return $this->done(__('Knowledge base deleted.'));
    }

    public function refreshDefaults(Request $request): JsonResponse
    {
        $this->bases->refreshDefaults($request->user());

        return $this->done(__('Your store information is being updated.'));
    }

    public function storeSource(StoreKnowledgeBaseSourceRequest $request, string $workspace, string $knowledgeBase): JsonResponse
    {
        $source = $this->bases->addSource($request->user(), $this->base($request, $knowledgeBase), $request->validated(), $request->file('file'));

        return $this->done(__('Added. Your chatbot can use it in a moment.'), ['id' => $source->id], 201);
    }

    public function reindexSource(Request $request, string $workspace, string $source): JsonResponse
    {
        $this->bases->reindexSource($request->user(), $this->source($request, $source));

        return $this->done(__('This is being read again.'));
    }

    public function destroySource(Request $request, string $workspace, string $source): JsonResponse
    {
        $this->bases->deleteSource($request->user(), $this->source($request, $source));

        return $this->done(__('Removed.'));
    }

    protected function base(Request $request, string $id): KnowledgeBase
    {
        return KnowledgeBase::query()->where('workspace_id', $this->storeId($request))->findOrFail($id);
    }

    protected function source(Request $request, string $id): KnowledgeBaseSource
    {
        return KnowledgeBaseSource::query()->whereHas('knowledgeBase', fn ($query) => $query->where('workspace_id', $this->storeId($request)))->findOrFail($id);
    }

    /** @return array<string, mixed> */
    protected function row(KnowledgeBase $base): array
    {
        return [
            ...$base->only(['id', 'name', 'description', 'status']),
            'managed' => filled(data_get($base->settings, 'managed')),
            'sources' => (int) $base->sources_count,
            'chatbots' => (int) $base->chatbots_count,
            'last_indexed_at' => $base->last_indexed_at?->toIso8601String(),
        ];
    }
}
