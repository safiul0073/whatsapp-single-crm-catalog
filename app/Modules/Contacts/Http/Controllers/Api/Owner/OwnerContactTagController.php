<?php

namespace App\Modules\Contacts\Http\Controllers\Api\Owner;

use App\Http\Controllers\Controller;
use App\Modules\Contacts\Http\Requests\StoreContactTagRequest;
use App\Modules\Contacts\Models\ContactTag;
use App\Modules\Contacts\Services\ContactTagService;
use App\Modules\Shared\Traits\AnswersOwnerApi;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class OwnerContactTagController extends Controller
{
    use AnswersOwnerApi;

    public function __construct(protected ContactTagService $tags) {}

    public function index(Request $request): JsonResponse
    {
        return $this->page($this->tags->listForUser($request->user()), fn (ContactTag $tag): array => [...$tag->only(['id', 'name', 'color']), 'contacts' => (int) $tag->contacts_count]);
    }

    public function store(StoreContactTagRequest $request): JsonResponse
    {
        return $this->done(__('Tag created.'), ['id' => $this->tags->storeForUser($request->user(), $request->validated())->id], 201);
    }

    public function update(StoreContactTagRequest $request, string $workspace, string $tag): JsonResponse
    {
        $this->tags->updateForUser($request->user(), $tag, $request->validated());

        return $this->done(__('Tag updated.'));
    }

    public function destroy(Request $request, string $workspace, string $tag): JsonResponse
    {
        $this->tags->deleteForUser($request->user(), $tag);

        return $this->done(__('Tag deleted.'));
    }
}
