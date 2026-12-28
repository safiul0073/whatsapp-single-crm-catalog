<?php

namespace App\Modules\AutoReplies\Http\Controllers\Api\Owner;

use App\Http\Controllers\Controller;
use App\Modules\AutoReplies\Http\Requests\Api\Owner\OwnerReplyFileRequest;
use App\Modules\AutoReplies\Http\Requests\StoreAutoReplyRuleRequest;
use App\Modules\AutoReplies\Http\Requests\UpdateAutoReplyRuleRequest;
use App\Modules\AutoReplies\Models\AutoReplyRule;
use App\Modules\AutoReplies\Services\AutoReplyService;
use App\Modules\Media\Models\Media;
use App\Modules\Media\Services\MediaService;
use App\Modules\MessageTemplates\Enums\MessageTemplateStatus;
use App\Modules\MessageTemplates\Models\MessageTemplate;
use App\Modules\Shared\Traits\AnswersOwnerApi;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class OwnerAutoReplyController extends Controller
{
    use AnswersOwnerApi;

    public function __construct(protected AutoReplyService $replies) {}

    public function index(Request $request): JsonResponse
    {
        return $this->page($this->replies->listForUser($request->user()), fn (AutoReplyRule $rule): array => $this->row($rule));
    }

    /** The approved templates and files a reply can use. */
    public function create(Request $request): JsonResponse
    {
        return response()->json(['data' => [
            'templates' => MessageTemplate::query()->where('workspace_id', $this->storeId($request))->where('provider', 'whatsapp')->where('status', MessageTemplateStatus::Approved->value)->orderBy('name')->get()
                ->map(fn (MessageTemplate $template): array => $template->only(['id', 'name', 'language', 'body'])),
            'files' => Media::query()->where('uploaded_by', $request->user()->id)->whereIn('type', ['image', 'video', 'audio', 'document'])->latest()->limit(50)->get()
                ->map(fn (Media $file): array => $this->file($file)),
        ]]);
    }

    public function edit(Request $request, string $workspace, string $autoReply): JsonResponse
    {
        return response()->json(['data' => $this->row($this->rule($request, $autoReply))]);
    }

    public function store(StoreAutoReplyRuleRequest $request): JsonResponse
    {
        return $this->done(__('Auto reply saved.'), ['id' => $this->replies->create($request->user(), $request->validated())->id], 201);
    }

    public function update(UpdateAutoReplyRuleRequest $request, string $workspace, string $autoReply): JsonResponse
    {
        $this->replies->update($request->user(), $this->rule($request, $autoReply), $request->validated());

        return $this->done(__('Auto reply saved.'));
    }

    public function toggle(Request $request, string $workspace, string $autoReply): JsonResponse
    {
        $rule = $this->replies->toggle($request->user(), $this->rule($request, $autoReply));

        return $this->done($rule->is_active ? __('Auto reply is on.') : __('Auto reply is off.'), ['is_active' => $rule->is_active]);
    }

    public function destroy(Request $request, string $workspace, string $autoReply): JsonResponse
    {
        $this->replies->delete($request->user(), $this->rule($request, $autoReply));

        return $this->done(__('Auto reply deleted.'));
    }

    public function upload(OwnerReplyFileRequest $request, MediaService $media): JsonResponse
    {
        return $this->done(__('File added.'), $this->file($media->upload($request->file('file'))), 201);
    }

    protected function rule(Request $request, string $id): AutoReplyRule
    {
        return AutoReplyRule::query()->where('workspace_id', $this->storeId($request))->findOrFail($id);
    }

    /** @return array<string, mixed> */
    protected function row(AutoReplyRule $rule): array
    {
        $payload = $rule->reply_payload ?? [];

        return [
            ...$rule->only(['id', 'name', 'trigger_type', 'trigger_value', 'match_type', 'reply_type', 'reply_text', 'priority']),
            'is_active' => (bool) $rule->is_active,
            'message_template_id' => $payload['message_template_id'] ?? null,
            'template_name' => $payload['template_name'] ?? null,
            'media_id' => $payload['media_id'] ?? null,
            'media_url' => $payload['media_url'] ?? $payload['url'] ?? null,
            'media_type' => $payload['type'] ?? null,
            'media_caption' => $payload['caption'] ?? null,
        ];
    }

    /** @return array<string, mixed> */
    protected function file(Media $file): array
    {
        return ['id' => $file->id, 'name' => $file->original_name, 'type' => $file->type, 'url' => $file->url];
    }
}
