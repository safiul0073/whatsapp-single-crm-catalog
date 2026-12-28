<?php

namespace App\Modules\Leads\Http\Controllers\Api\Owner;

use App\Http\Controllers\Controller;
use App\Modules\Leads\Http\Requests\BulkConvertLeadsRequest;
use App\Modules\Leads\Http\Requests\BulkDeleteLeadsRequest;
use App\Modules\Leads\Http\Requests\ConvertLeadRequest;
use App\Modules\Leads\Http\Requests\GenerateLeadsRequest;
use App\Modules\Leads\Http\Requests\SendLeadMessageRequest;
use App\Modules\Leads\Http\Requests\UpdateLeadRequest;
use App\Modules\Leads\Models\Lead;
use App\Modules\Leads\Services\LeadMessageService;
use App\Modules\Leads\Services\LeadService;
use App\Modules\Shared\Traits\AnswersOwnerApi;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/** Businesses found for the store, before they become contacts. */
class OwnerLeadController extends Controller
{
    use AnswersOwnerApi;

    public function __construct(protected LeadService $leads) {}

    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $form = $this->leads->formDataForUser($user);

        return $this->page($this->leads->listForUser($user, $request->only(['search', 'stage', 'source', 'verification_status', 'country', 'category'])), $this->row(...), [
            'stats' => $this->leads->statsForUser($user),
            'groups' => $form['groups']->map->only(['id', 'name'])->values(),
            'tags' => $form['tags']->map->only(['id', 'name'])->values(),
            'channels' => array_keys($form['connectedChannels']),
            'can_find' => (bool) ($form['placeApiStatus']['configured'] ?? false),
        ]);
    }

    public function update(UpdateLeadRequest $request, string $workspace, int $lead): JsonResponse
    {
        $kept = $this->find($request, $lead)->only(['stage', 'source', 'external_source', 'external_id', 'score', 'value', 'place']);
        $this->leads->updateForUser($request->user(), (string) $lead, [...$kept, ...$request->validated()]);

        return $this->done(__('Lead updated.'));
    }

    public function destroy(Request $request, string $workspace, string $lead): JsonResponse
    {
        $this->leads->deleteForUser($request->user(), $lead);

        return $this->done(__('Lead deleted.'));
    }

    public function generate(GenerateLeadsRequest $request): JsonResponse
    {
        $result = $this->leads->generateForUser($request->user(), $request->validated());
        $count = $result['leads']->count();
        $message = trans_choice('{0} No new leads found. Try another place or category.|{1} :count lead found.|[2,*] :count leads found.', $count);

        return $this->done($message.($count > 0 && $result['skipped'] > 0 ? ' '.trans_choice(':count was skipped because it has no phone or email, or you have it already.|:count were skipped because they have no phone or email, or you have them already.', $result['skipped']) : ''), ['count' => $count]);
    }

    public function convert(ConvertLeadRequest $request, string $workspace, string $lead): JsonResponse
    {
        $contact = $this->leads->convertForUser($request->user(), $lead, $request->validated());

        return $this->done(__('Saved as a contact.'), ['contact_id' => $contact->id]);
    }

    public function bulkConvert(BulkConvertLeadsRequest $request): JsonResponse
    {
        $count = $this->leads->bulkConvertForUser($request->user(), $request->validated('lead_ids'), $request->safe()->except('lead_ids'));

        return $this->done(trans_choice('{0} Nothing to save: these leads are contacts already, or have no phone or email.|{1} :count lead saved as a contact.|[2,*] :count leads saved as contacts.', $count));
    }

    public function bulkDelete(BulkDeleteLeadsRequest $request): JsonResponse
    {
        return $this->done(trans_choice(':count lead deleted.|:count leads deleted.', $this->leads->bulkDeleteForUser($request->user(), $request->validated('lead_ids'))));
    }

    /** Sends one message. The person becomes a contact first, so the answer lands in the inbox. */
    public function sendMessage(SendLeadMessageRequest $request, LeadMessageService $messages, string $workspace, string $lead): JsonResponse
    {
        $result = $messages->sendForUser($request->user(), $lead, $request->validated());

        return ($result['ok'] ?? false)
            ? $this->done($result['message'] ?? __('Message sent.'), ['invite_url' => $result['url'] ?? null])
            : response()->json(['message' => $result['error'] ?? __('The message could not be sent.')], 422);
    }

    protected function find(Request $request, int $lead): Lead
    {
        return Lead::query()->where('workspace_id', $this->storeId($request))->findOrFail($lead);
    }

    /** @return array<string, mixed> */
    protected function row(Lead $lead): array
    {
        $web = fn (string $key): ?string => Str::startsWith((string) data_get($lead->metadata, $key), ['https://', 'http://']) ? data_get($lead->metadata, $key) : null;

        return [
            ...$lead->only(['id', 'contact_id', 'name', 'company', 'phone', 'email', 'country', 'city', 'place', 'category', 'stage', 'source', 'score', 'value', 'notes']),
            'verified' => $lead->verification_status,
            'converted' => $lead->isConverted(),
            'website' => $web('website_uri'),
            'map_url' => $web('google_maps_uri'),
            'created_at' => $lead->created_at?->toIso8601String(),
        ];
    }
}
