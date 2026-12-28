<?php

namespace App\Modules\Contacts\Http\Controllers\Api\Owner;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Contacts\Http\Requests\Api\Owner\OwnerBulkContactsRequest;
use App\Modules\Contacts\Http\Requests\StoreContactRequest;
use App\Modules\Contacts\Http\Requests\UpdateContactRequest;
use App\Modules\Contacts\Models\Contact;
use App\Modules\Contacts\Models\ContactGroup;
use App\Modules\Contacts\Models\ContactTag;
use App\Modules\Contacts\Services\ContactGroupService;
use App\Modules\Contacts\Services\ContactService;
use App\Modules\Contacts\Services\ContactTagService;
use App\Modules\Crm\Models\CrmLead;
use App\Modules\Crm\Services\ContactTimelineService;
use App\Modules\Shared\Traits\AnswersOwnerApi;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** The store's contact list: everyone it can write to, with tags, groups and permission to message. */
class OwnerContactController extends Controller
{
    use AnswersOwnerApi;

    public function __construct(protected ContactService $contacts) {}

    public function index(Request $request, ContactTagService $tags, ContactGroupService $groups): JsonResponse
    {
        return $this->page($this->contacts->listForUser($request->user(), $request->only(['q', 'tag', 'optin'])), $this->row(...), [
            'tags' => $tags->allForUser($request->user())->map(fn (ContactTag $tag): array => $tag->only(['id', 'name', 'color']))->values(),
            'groups' => $groups->allForUser($request->user())->map(fn (ContactGroup $group): array => $group->only(['id', 'name', 'type']))->values(),
        ]);
    }

    /** Short answers for the "choose a contact" boxes. */
    public function search(Request $request): JsonResponse
    {
        $found = $this->contacts->queryForUser($request->user(), $request->only('q'))->without(['tags', 'groups'])->orderBy('name')->simplePaginate(20);

        return response()->json([
            'data' => collect($found->items())->map(fn (Contact $contact): array => $contact->only(['id', 'name', 'phone', 'email'])),
            'meta' => ['more' => $found->hasMorePages()],
        ]);
    }

    public function show(Request $request, ContactTimelineService $timeline, string $workspace, int $contact): JsonResponse
    {
        $user = $request->user();
        $model = $this->find($user, $contact);
        $storeId = $this->storeId($request);
        $readsMessages = $user->can('inbox.view') || $user->can('inbox.assigned_only');

        return response()->json(['data' => $this->row($model) + ($user->can('crm.view') ? [
            'tasks' => $timeline->openTasks($storeId, $model->id),
            'timeline' => collect($timeline->timeline($storeId, $model->id))->reject(fn (array $entry): bool => ! $readsMessages && str_starts_with($entry['type'], 'message_'))->values(),
            'leads' => CrmLead::query()->with('stage:id,name')->where('workspace_id', $storeId)->where('contact_id', $model->id)->latest('updated_at')->get()
                ->map(fn (CrmLead $lead): array => ['id' => $lead->id, 'title' => $lead->title, 'status' => $lead->status->value, 'stage' => $lead->stage?->name, 'pipeline_id' => $lead->pipeline_id]),
        ] : ['tasks' => null, 'timeline' => null, 'leads' => null])]);
    }

    public function store(StoreContactRequest $request): JsonResponse
    {
        return $this->done(__('Contact saved.'), ['id' => $this->contacts->storeForUser($request->user(), $request->validated())->id], 201);
    }

    public function update(UpdateContactRequest $request, string $workspace, string $contact): JsonResponse
    {
        $this->contacts->updateForUser($request->user(), $contact, $request->validated());

        return $this->done(__('Contact updated.'));
    }

    public function destroy(Request $request, string $workspace, string $contact): JsonResponse
    {
        $this->contacts->deleteForUser($request->user(), $contact);

        return $this->done(__('Contact deleted.'));
    }

    public function bulkTag(OwnerBulkContactsRequest $request): JsonResponse
    {
        $this->contacts->bulkTag($request->user(), $ids = $this->visible($request), $request->integer('tag_id'));

        return $this->done(trans_choice(':count contact tagged.|:count contacts tagged.', count($ids)));
    }

    public function bulkGroup(OwnerBulkContactsRequest $request): JsonResponse
    {
        $group = ContactGroup::query()->where('workspace_id', $this->storeId($request))->findOrFail($request->integer('group_id'));
        abort_if($group->type === 'dynamic', 422, __('This group fills itself by its rules. Choose another group.'));
        $this->contacts->bulkGroup($request->user(), $ids = $this->visible($request), $group->id);

        return $this->done(trans_choice(':count contact added to :group.|:count contacts added to :group.', count($ids), ['group' => $group->name]));
    }

    public function bulkDelete(OwnerBulkContactsRequest $request): JsonResponse
    {
        $this->contacts->bulkDelete($request->user(), $ids = $this->visible($request));

        return $this->done(trans_choice(':count contact deleted.|:count contacts deleted.', count($ids)));
    }

    protected function find(?User $user, int $contact): Contact
    {
        return $this->contacts->queryForUser($user)->findOrFail($contact);
    }

    /** @return list<int> */
    protected function visible(OwnerBulkContactsRequest $request): array
    {
        return $this->contacts->queryForUser($request->user())->whereIn('id', $request->validated('ids'))->pluck('id')->all();
    }

    /** @return array<string, mixed> */
    protected function row(Contact $contact): array
    {
        return [
            ...$contact->only(['id', 'name', 'phone', 'email', 'country', 'city']),
            'source' => $contact->source?->value,
            'opt_in' => $contact->opt_in_status?->value ?? 'unknown',
            'blocked' => $contact->blocked_at !== null,
            'tags' => $contact->tags->map->only(['id', 'name', 'color'])->values(),
            'groups' => $contact->groups->map->only(['id', 'name', 'type'])->values(),
            'details' => (object) array_filter($contact->custom_fields ?? [], 'is_scalar'),
            'last_seen_at' => $contact->last_interaction_at?->toIso8601String(),
            'created_at' => $contact->created_at?->toIso8601String(),
        ];
    }
}
