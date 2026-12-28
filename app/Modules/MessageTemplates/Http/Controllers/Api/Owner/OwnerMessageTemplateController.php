<?php

namespace App\Modules\MessageTemplates\Http\Controllers\Api\Owner;

use App\Http\Controllers\Controller;
use App\Modules\MarketingChannels\Models\ChannelAccount;
use App\Modules\Media\Models\Media;
use App\Modules\MessageTemplates\Http\Requests\Api\Owner\OwnerGenerateTemplateRequest;
use App\Modules\MessageTemplates\Http\Requests\StoreMessageTemplateRequest;
use App\Modules\MessageTemplates\Http\Requests\SubmitMessageTemplateRequest;
use App\Modules\MessageTemplates\Models\MessageTemplate;
use App\Modules\MessageTemplates\Services\MessageTemplateAiGeneratorService;
use App\Modules\MessageTemplates\Services\MessageTemplateService;
use App\Modules\MessageTemplates\Services\MessageTemplateTokenService;
use App\Modules\PlansSubscriptions\Services\PlanLimitService;
use App\Modules\Shared\Traits\AnswersOwnerApi;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class OwnerMessageTemplateController extends Controller
{
    use AnswersOwnerApi;

    public function __construct(protected MessageTemplateService $templates, protected MessageTemplateTokenService $tokens) {}

    public function index(Request $request): JsonResponse
    {
        $provider = $request->query('provider') === 'telegram' ? 'telegram' : 'whatsapp';

        return $this->page($this->templates->listForUser($request->user(), $provider, $request->only(['search', 'status', 'category'])), fn (MessageTemplate $template): array => [
            ...$template->only(['id', 'name', 'provider', 'language', 'category', 'body']),
            'kind' => $template->template_kind,
            'status' => $template->status?->value,
            'reason' => $template->rejection_reason ?: $template->submissions->map(fn ($submission): ?string => $this->templates->metaErrorMessage($submission->meta_response ?? []))->filter()->first(),
            'updated_at' => $template->updated_at?->toIso8601String(),
        ], ['stats' => $this->templates->statsForUser($request->user(), $provider), 'accounts' => $this->accounts($request)]);
    }

    public function edit(Request $request, string $workspace, string $template): JsonResponse
    {
        $template = $this->template($request, $template);
        $parts = collect($template->components ?? []);
        $header = $parts->firstWhere('type', 'HEADER') ?? [];
        $body = $parts->firstWhere('type', 'BODY') ?? [];
        $footer = $parts->firstWhere('type', 'FOOTER') ?? [];
        $buttons = collect(data_get($parts->firstWhere('type', 'BUTTONS'), 'buttons', []));
        $media = filled($header['media_id'] ?? null) ? Media::query()->find($header['media_id']) : null;
        $examples = array_values((array) data_get($body, 'example.body_text.0', []));

        return response()->json(['data' => [
            ...$template->only(['id', 'name', 'provider', 'language', 'category']),
            'kind' => $template->template_kind,
            'status' => $template->status?->value,
            'on_whatsapp' => $template->submissions()->whereNotNull('whatsapp_template_id')->exists(),
            'body' => (string) ($body['text'] ?? ''),
            'body_examples' => (object) collect($this->tokens->extract((string) ($body['text'] ?? '')))->values()
                ->mapWithKeys(fn (string $token, int $index): array => [$token => $examples[$index] ?? ''])->all(),
            'header' => [
                'type' => strtolower((string) ($header['format'] ?? 'none')),
                'text' => $header['text'] ?? '',
                'example' => (string) data_get($header, 'example.header_text.0', ''),
                'media_id' => $media?->id,
                'handle' => (string) data_get($header, 'example.header_handle.0', ''),
                'file_name' => $media?->original_name,
                'url' => $media?->url ?? $header['media_url'] ?? data_get($header, 'example.header_url.0'),
            ],
            'footer' => (string) ($footer['text'] ?? ''),
            'buttons' => $buttons->reject(fn (array $button): bool => ($button['type'] ?? null) === 'OTP')->map(fn (array $button): array => [
                'type' => strtolower((string) ($button['type'] ?? 'quick_reply')),
                'text' => $button['text'] ?? '',
                'url' => $button['url'] ?? '',
                'phone_number' => $button['phone_number'] ?? '',
                'callback_data' => $button['callback_data'] ?? '',
                'example' => (string) data_get($button, 'example.0', ''),
            ])->values(),
            'security_recommendation' => (bool) ($body['add_security_recommendation'] ?? true),
            'code_expiration_minutes' => $footer['code_expiration_minutes'] ?? 10,
            'otp_button_text' => $buttons->firstWhere('type', 'OTP')['text'] ?? 'Copy code',
        ]]);
    }

    public function store(StoreMessageTemplateRequest $request): JsonResponse
    {
        $data = $request->validated();
        $this->ownMedia($request, $data);

        // The service replaces a template that has the same name and language, so stop before that happens by mistake.
        if (MessageTemplate::query()->where(['workspace_id' => $this->storeId($request), 'provider' => $data['provider'] ?? 'whatsapp', 'name' => $data['name'], 'language' => $data['language']])->exists()) {
            throw ValidationException::withMessages(['name' => __('You already have a template with this name and language.')]);
        }

        return $this->saved($this->templates->store($request->user(), $data, $request->boolean('submit_to_meta')), $request->boolean('submit_to_meta'), 201);
    }

    public function update(StoreMessageTemplateRequest $request, string $workspace, string $template): JsonResponse
    {
        $template = $this->template($request, $template);
        $this->ownMedia($request, $request->validated(), $template);

        return $this->saved($this->templates->update($request->user(), $template, $request->validated(), $request->boolean('submit_to_meta')), $request->boolean('submit_to_meta'));
    }

    public function destroy(Request $request, string $workspace, string $template): JsonResponse
    {
        $this->templates->delete($request->user(), $this->template($request, $template));

        return $this->done(__('Template deleted.'));
    }

    public function submit(SubmitMessageTemplateRequest $request, string $workspace, string $template): JsonResponse
    {
        $result = $this->templates->submit($request->user(), $this->template($request, $template), $request->validated('provider_account_id'));

        return $result['ok'] ? $this->done(__('Template sent to WhatsApp for approval.')) : response()->json([
            'message' => $this->templates->metaErrorMessage($result['response'] ?? []) ?: __('WhatsApp did not say why. Check your WhatsApp connection and the template text.'),
        ], 422);
    }

    public function sync(Request $request): JsonResponse
    {
        $result = $this->templates->sync($request->user());

        return $result['ok'] ? $this->done(__(':count templates updated from WhatsApp.', ['count' => $result['synced']])) : response()->json(['message' => __('WhatsApp could not update the templates. Try again.')], 422);
    }

    public function generate(OwnerGenerateTemplateRequest $request, MessageTemplateAiGeneratorService $generator, PlanLimitService $limits): JsonResponse
    {
        $limits->ensurePlatformAiCredits($this->storeId($request));
        $provider = $request->validated('provider');
        $language = $request->validated('language') ?? ($provider === 'whatsapp' ? 'en_US' : 'en');
        $category = $provider === 'whatsapp' ? ($request->validated('category') ?? 'marketing') : 'utility';
        $draft = $generator->generate(['provider' => $provider, 'language' => $language, 'category' => $category, 'instruction' => $request->validated('prompt')]);
        $template = $this->templates->store($request->user(), [
            'provider' => $provider,
            'name' => $this->templates->uniqueNameForUser($request->user(), $provider, $language, $draft['name'] ?? 'ai_generated_template'),
            'language' => $language,
            'category' => $draft['category'] ?? $category,
            'header' => $draft['header'] ?? ['type' => 'none'],
            'body' => $draft['body'],
            'body_examples' => $draft['body_examples'] ?? [],
            'footer' => $draft['footer'] ?? ['text' => ''],
            'buttons' => $draft['buttons'] ?? [],
        ]);
        $limits->consumePlatformAiCredits($this->storeId($request));

        return $this->done(__('AI wrote a draft. Check it before you use it.'), ['id' => $template->id], 201);
    }

    protected function saved(MessageTemplate $template, bool $submitted, int $status = 200): JsonResponse
    {
        $failed = $submitted && $template->status?->value === 'failed';
        $reason = $failed ? $template->submissions->map(fn ($submission): ?string => $this->templates->metaErrorMessage($submission->meta_response ?? []))->filter()->first() : null;

        return $this->done(match (true) {
            $failed => __('Saved, but WhatsApp did not accept it.').' '.$reason,
            $submitted => __('Template sent to WhatsApp for approval.'),
            default => __('Template saved.'),
        }, ['id' => $template->id, 'failed' => $failed], $status);
    }

    /** A picture may be one this person uploaded or the one the template already shows. */
    protected function ownMedia(Request $request, array $data, ?MessageTemplate $template = null): void
    {
        $id = (int) data_get($data, 'header.media_id');
        $current = (int) data_get(collect($template?->components ?? [])->firstWhere('type', 'HEADER'), 'media_id');

        if ($id > 0 && $id !== $current && ! Media::query()->whereKey($id)->where('uploaded_by', $request->user()->id)->exists()) {
            throw ValidationException::withMessages(['header.media_id' => __('Choose the file again.')]);
        }
    }

    protected function template(Request $request, string $id): MessageTemplate
    {
        return MessageTemplate::query()->where('workspace_id', $this->storeId($request))->findOrFail($id);
    }

    /** @return array<int, array{id: string, name: string}> */
    protected function accounts(Request $request): array
    {
        return $this->templates->wabasForUser($request->user())->map(fn (ChannelAccount $account): array => ['id' => (string) $account->provider_account_id, 'name' => (string) $account->name])->values()->all();
    }
}
