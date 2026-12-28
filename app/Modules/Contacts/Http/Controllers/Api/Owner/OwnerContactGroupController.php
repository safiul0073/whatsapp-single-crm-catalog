<?php

namespace App\Modules\Contacts\Http\Controllers\Api\Owner;

use App\Http\Controllers\Controller;
use App\Modules\Contacts\Http\Requests\Api\Owner\OwnerBulkContactsRequest;
use App\Modules\Contacts\Http\Requests\StoreContactGroupRequest;
use App\Modules\Contacts\Models\Contact;
use App\Modules\Contacts\Models\ContactGroup;
use App\Modules\Contacts\Models\ContactTag;
use App\Modules\Contacts\Services\ContactGroupService;
use App\Modules\Contacts\Services\ContactTagService;
use App\Modules\Shared\Traits\AnswersOwnerApi;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Contact groups: hand-picked people, or people who match rules. */
class OwnerContactGroupController extends Controller
{
    use AnswersOwnerApi;

    public function __construct(protected ContactGroupService $groups) {}

    public function index(Request $request, ContactTagService $tags): JsonResponse
    {
        return $this->page($this->groups->listForUser($request->user()), fn (ContactGroup $group): array => $this->row($group, (int) $group->contacts_count), [
            'tags' => $tags->allForUser($request->user())->map(fn (ContactTag $tag): array => $tag->only(['id', 'name']))->values(),
            'groups' => $this->groups->allForUser($request->user())->map(fn (ContactGroup $group): array => $group->only(['id', 'name']))->values(),
        ]);
    }

    /** The people in a group right now. */
    public function preview(Request $request, string $workspace, string $group): JsonResponse
    {
        $model = $this->find($request, $group);

        return $this->page($this->groups->contacts($request->user(), $group), fn (Contact $contact): array => $contact->only(['id', 'name', 'phone', 'email']), ['group' => $this->row($model, $this->groups->count($model))]);
    }

    public function store(StoreContactGroupRequest $request): JsonResponse
    {
        return $this->done(__('Group created.'), ['id' => $this->groups->storeForUser($request->user(), $request->validated())->id], 201);
    }

    /** People of a hand-picked group are changed on their own, so saving its name never drops anyone. */
    public function update(StoreContactGroupRequest $request, string $workspace, string $group): JsonResponse
    {
        $people = $this->find($request, $group)->contacts()->pluck('contacts.id')->all();
        $this->groups->updateForUser($request->user(), $group, ['contact_ids' => $people] + $request->validated());

        return $this->done(__('Group updated.'));
    }

    public function destroy(Request $request, string $workspace, string $group): JsonResponse
    {
        $this->groups->deleteForUser($request->user(), $group);

        return $this->done(__('Group deleted.'));
    }

    public function duplicate(Request $request, string $workspace, string $group): JsonResponse
    {
        return $this->done(__('Group duplicated.'), ['id' => $this->groups->duplicateForUser($request->user(), $group)->id], 201);
    }

    public function attach(OwnerBulkContactsRequest $request, string $workspace, string $group): JsonResponse
    {
        $this->groups->attachContacts($request->user(), $group, $request->validated('ids'));

        return $this->done(__('Added to the group.'));
    }

    public function detach(Request $request, string $workspace, string $group, string $contact): JsonResponse
    {
        $this->groups->detachContact($request->user(), $group, $contact);

        return $this->done(__('Removed from the group.'));
    }

    protected function find(Request $request, string $group): ContactGroup
    {
        return ContactGroup::query()->where('workspace_id', $this->storeId($request))->findOrFail($group);
    }

    /** @return array<string, mixed> */
    protected function row(ContactGroup $group, int $count): array
    {
        return [...$group->only(['id', 'name', 'description', 'type']), 'rules' => $group->rules ?? [], 'contacts' => $count, 'created_at' => $group->created_at?->toIso8601String()];
    }
}
