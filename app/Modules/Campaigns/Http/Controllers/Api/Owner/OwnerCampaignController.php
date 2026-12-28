<?php

namespace App\Modules\Campaigns\Http\Controllers\Api\Owner;

use App\Http\Controllers\Controller;
use App\Modules\Automations\Models\Automation;
use App\Modules\Campaigns\Http\Requests\Api\Owner\OwnerCampaignAudienceRequest;
use App\Modules\Campaigns\Http\Requests\StoreCampaignRequest;
use App\Modules\Campaigns\Models\Campaign;
use App\Modules\Campaigns\Models\CampaignRecipient;
use App\Modules\Campaigns\Services\AudienceResolver;
use App\Modules\Campaigns\Services\CampaignDoctorService;
use App\Modules\Campaigns\Services\CampaignReportService;
use App\Modules\Campaigns\Services\CampaignService;
use App\Modules\Commerce\Models\ProductVariant;
use App\Modules\Contacts\Models\Contact;
use App\Modules\MarketingChannels\Models\ChannelAccount;
use App\Modules\MessageTemplates\Models\MessageTemplate;
use App\Modules\PlansSubscriptions\Services\PlanLimitService;
use App\Modules\Shared\Traits\AnswersOwnerApi;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

class OwnerCampaignController extends Controller
{
    use AnswersOwnerApi;

    public function __construct(
        protected CampaignService $campaigns,
        protected CampaignReportService $reports,
        protected AudienceResolver $audiences,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $totals = Campaign::query()->where('workspace_id', $this->storeId($request))
            ->selectRaw('COUNT(*) as campaigns, SUM(sent_count) as sent, SUM(delivered_count) as delivered, SUM(failed_count) as failed')->toBase()->first();
        $page = $this->campaigns->listForUser($request->user());
        $page->getCollection()->loadMissing('channelAccount');

        return $this->page($page, fn (Campaign $campaign): array => $this->row($campaign), [
            'stats' => ['campaigns' => (int) $totals->campaigns, 'sent' => (int) $totals->sent, 'delivered' => (int) $totals->delivered, 'failed' => (int) $totals->failed],
        ]);
    }

    /** The choices for writing a campaign. */
    public function create(Request $request): JsonResponse
    {
        $data = $this->campaigns->builderData($request->user());

        return response()->json(['data' => [
            'channels' => $data['channels']->map(fn (ChannelAccount $channel): array => [
                ...$channel->only(['id', 'name', 'provider']),
                'warning' => in_array('campaigns', (array) data_get($channel->settings, 'readiness.blocked_features', []), true)
                    ? (data_get($channel->settings, 'readiness.headline') ?: __('This channel cannot send campaigns right now.')) : null,
            ])->values(),
            'templates' => $data['templates']->map(fn (MessageTemplate $template): array => [
                ...$template->only(['id', 'name', 'provider', 'language', 'category', 'body']),
                'kind' => $template->template_kind,
                'status' => $template->status?->value,
                'header' => $this->header($template),
                'buttons' => collect($template->buttons ?? [])->pluck('text')->filter()->values(),
            ])->values(),
            'automations' => $data['automations']->map(fn (Automation $automation): array => $automation->only(['id', 'name', 'is_active']))->values(),
            'products' => $data['commerceVariants']->filter(fn (ProductVariant $variant): bool => filled($variant->meta_retailer_id))
                ->map(fn (ProductVariant $variant): array => ['id' => $variant->id, 'retailer_id' => $variant->meta_retailer_id, 'name' => $variant->product?->name, 'sku' => $variant->sku])->values(),
            'tags' => $data['tags']->map(fn ($tag): array => ['id' => $tag->id, 'name' => $tag->name, 'people' => (int) $tag->contacts_count])->values(),
            'groups' => $data['groups']->map(fn ($group): array => ['id' => $group->id, 'name' => $group->name, 'people' => null])->values(),
            'badges' => $data['customerBadges']->map(fn ($badge): array => ['id' => $badge->id, 'name' => $badge->name, 'people' => (int) $badge->holders_count])->values(),
            'can_use_doctor' => (bool) $data['canUseCampaignDoctor'],
            'timezone' => config('app.timezone'),
        ]]);
    }

    /** How many people the chosen audience reaches, and why others are left out. */
    public function audience(OwnerCampaignAudienceRequest $request): JsonResponse
    {
        $provider = ChannelAccount::query()->where('workspace_id', $this->storeId($request))->findOrFail($request->validated('channel_account_id'))->provider;
        $people = $this->audiences->contacts($this->storeId($request), ['audience_type' => $request->validated('audience_type'), 'audience_ids' => $request->validated('audience_ids', [])]);
        $reasons = $people->map(fn (Contact $contact): string => $this->audiences->sendability($contact, $provider) ?? 'ok');

        return response()->json(['data' => [
            'total' => $people->count(),
            'reachable' => $reasons->filter(fn (string $reason): bool => $reason === 'ok')->count(),
            'skipped' => $reasons->reject(fn (string $reason): bool => $reason === 'ok')->countBy(),
            'sample' => $people->take(5)->map(fn (Contact $contact): array => ['id' => $contact->id, 'name' => $contact->name, 'phone' => $contact->phone, 'email' => $contact->email])->values(),
        ]]);
    }

    public function store(StoreCampaignRequest $request): JsonResponse
    {
        $campaign = $this->campaigns->create($request->user(), $request->validated());

        return $this->done(__('Campaign saved.'), ['id' => $campaign->id, 'status' => $campaign->status->value], 201);
    }

    public function edit(Request $request, string $workspace, string $campaign): JsonResponse
    {
        $campaign = $this->campaign($request, $campaign);
        $people = $campaign->audience_type === 'contacts'
            ? Contact::query()->where('workspace_id', $campaign->workspace_id)->whereIn('id', (array) $campaign->audience_ids)->get(['id', 'name', 'phone', 'email']) : collect();

        return response()->json(['data' => [
            ...$campaign->only(['id', 'name', 'type', 'channel_account_id', 'message_type', 'message_template_id', 'automation_id', 'audience_type', 'message_subject', 'message_body']),
            'status' => $campaign->status->value,
            'audience_ids' => array_values(array_map('intval', (array) $campaign->audience_ids)),
            'people' => $people->map(fn (Contact $contact): array => $contact->only(['id', 'name', 'phone', 'email']))->values(),
            'variables' => (object) ($campaign->variables ?? []),
            'settings' => [
                'crm_create_lead_on_reply' => (bool) data_get($campaign->settings, 'crm_create_lead_on_reply'),
                'disable_unsubscribe' => (bool) data_get($campaign->settings, 'disable_unsubscribe'),
                'thumbnail' => data_get($campaign->settings, 'commerce.thumbnail_product_retailer_id'),
                'variant_ids' => array_values((array) data_get($campaign->settings, 'commerce.variant_ids', [])),
            ],
            'scheduled_at' => $campaign->scheduled_at?->toIso8601String(),
            'throttle' => (int) $campaign->send_rate_per_minute,
        ]]);
    }

    public function update(StoreCampaignRequest $request, string $workspace, string $campaign): JsonResponse
    {
        $campaign = $this->campaigns->update($this->campaign($request, $campaign), $request->validated());

        return $this->done(__('Campaign updated.'), ['id' => $campaign->id, 'status' => $campaign->status->value]);
    }

    public function destroy(Request $request, string $workspace, string $campaign): JsonResponse
    {
        $this->campaign($request, $campaign)->delete();

        return $this->done(__('Campaign deleted.'));
    }

    public function doctor(StoreCampaignRequest $request, CampaignDoctorService $doctor, PlanLimitService $limits): JsonResponse
    {
        $store = $this->storeId($request);
        abort_unless($doctor->canUse($store), 403, __('The campaign check is part of a higher plan.'));
        $limits->ensurePlatformAiCredits($store);
        $report = $doctor->diagnose($request->user(), $request->validated());
        $limits->consumePlatformAiCredits($store);

        return response()->json(['data' => $report]);
    }

    public function report(Request $request, string $workspace, string $campaign): JsonResponse
    {
        $campaign = $this->campaign($request, $campaign)->load(['channelAccount', 'messageTemplate', 'automation']);
        $people = $campaign->recipients()->with('contact')
            ->when($request->string('status')->toString(), fn ($query, string $status) => $query->where('status', $status))->orderBy('id')->paginate(20);

        return $this->page($people, fn (CampaignRecipient $person): array => [
            'id' => $person->id,
            'name' => $person->contact?->name,
            'address' => $person->recipient_address ?: $person->to,
            'status' => $person->status?->value,
            'error' => $person->error_message,
            'at' => ($person->replied_at ?? $person->read_at ?? $person->delivered_at ?? $person->failed_at ?? $person->sent_at)?->toIso8601String(),
        ], ['campaign' => [
            ...$this->row($campaign),
            'message_type' => $campaign->message_type,
            'subject' => $campaign->message_subject,
            'body' => $campaign->message_body ?: $campaign->messageTemplate?->body,
            'template' => $campaign->messageTemplate?->name,
            'automation' => $campaign->automation?->name,
            'audience_type' => $campaign->audience_type,
            'started_at' => $campaign->started_at?->toIso8601String(),
            'completed_at' => $campaign->completed_at?->toIso8601String(),
            'summary' => $this->reports->summary($campaign),
        ]]);
    }

    public function export(Request $request, string $workspace, string $campaign): StreamedResponse
    {
        return $this->reports->exportCsv($this->campaign($request, $campaign));
    }

    public function pause(Request $request, string $workspace, string $campaign): JsonResponse
    {
        return $this->move($request, $campaign, ['sending'], __('Campaign paused.'), fn (Campaign $found) => $this->campaigns->pause($found));
    }

    public function resume(Request $request, string $workspace, string $campaign): JsonResponse
    {
        return $this->move($request, $campaign, ['paused'], __('Campaign is sending again.'), fn (Campaign $found) => $this->campaigns->resume($found));
    }

    public function cancel(Request $request, string $workspace, string $campaign): JsonResponse
    {
        return $this->move($request, $campaign, ['draft', 'scheduled', 'queued', 'sending', 'paused'], __('Campaign cancelled.'), fn (Campaign $found) => $this->campaigns->cancel($found));
    }

    public function duplicate(Request $request, string $workspace, string $campaign): JsonResponse
    {
        return $this->done(__('Campaign copied as a draft.'), ['id' => $this->campaigns->duplicate($this->campaign($request, $campaign))->id], 201);
    }

    public function reRun(Request $request, string $workspace, string $campaign): JsonResponse
    {
        return $this->done(__('Campaign is being sent again.'), ['id' => $this->campaigns->rerun($this->campaign($request, $campaign))->id]);
    }

    /** The service ignores a move that does not fit the status, so say it instead of pretending it worked. */
    protected function move(Request $request, string $campaign, array $from, string $message, callable $run): JsonResponse
    {
        $campaign = $this->campaign($request, $campaign);
        abort_unless(in_array($campaign->status->value, $from, true), 409, __('This campaign has already changed. Refresh the page.'));
        $run($campaign);

        return $this->done($message, ['status' => $campaign->fresh()->status->value]);
    }

    protected function campaign(Request $request, string $id): Campaign
    {
        return Campaign::query()->where('workspace_id', $this->storeId($request))->findOrFail($id);
    }

    /** @return array<string, mixed> */
    protected function row(Campaign $campaign): array
    {
        return [
            ...$campaign->only(['id', 'name', 'provider']),
            'channel' => $campaign->channelAccount?->name,
            'status' => $campaign->status->value,
            'people' => (int) $campaign->total_recipients,
            'sent' => (int) $campaign->sent_count,
            'delivered' => (int) $campaign->delivered_count,
            'read' => (int) $campaign->read_count,
            'replied' => (int) $campaign->replied_count,
            'failed' => (int) $campaign->failed_count,
            'skipped' => (int) $campaign->skipped_count,
            'scheduled_at' => $campaign->scheduled_at?->toIso8601String(),
            'created_at' => $campaign->created_at?->toIso8601String(),
        ];
    }

    /** @return array{type: string, text: ?string}|null */
    protected function header(MessageTemplate $template): ?array
    {
        $header = collect($template->components ?? [])->firstWhere('type', 'HEADER');

        return $header ? ['type' => strtolower((string) ($header['format'] ?? 'text')), 'text' => $header['text'] ?? null] : null;
    }
}
