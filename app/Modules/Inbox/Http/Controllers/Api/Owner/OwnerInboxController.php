<?php

namespace App\Modules\Inbox\Http\Controllers\Api\Owner;

use App\Http\Controllers\Controller;
use App\Modules\Contacts\Services\ContactService;
use App\Modules\Crm\Services\ContactTimelineService;
use App\Modules\Inbox\Http\Requests\ConversationAutomationRequest;
use App\Modules\Inbox\Services\InboxService;
use App\Modules\Shared\Traits\AnswersOwnerApi;
use App\Modules\Telegram\Services\TelegramOptInService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** What the owner web app inbox needs on top of the phone app's inbox. */
class OwnerInboxController extends Controller
{
    use AnswersOwnerApi;

    public function __construct(protected InboxService $inbox) {}

    /** Turns the chatbot of a website widget on or off. */
    public function automation(ConversationAutomationRequest $request, string $workspace, string $conversation): JsonResponse
    {
        return response()->json($this->inbox->updateAutomation($request->user(), $conversation, $request->boolean('automated_reply_enabled')));
    }

    /** Opens the chat with one contact, starting it when there is none. */
    public function contactConversation(Request $request, string $workspace, string $contact): JsonResponse
    {
        $thread = $this->inbox->openForContact($request->user(), $contact, $request->string('provider')->toString() ?: null);

        return response()->json(['data' => ['conversation_id' => $thread['conversation']['id']]]);
    }

    /** The customer's deals, follow-ups and history beside the chat. */
    public function crm(Request $request, ContactTimelineService $timeline, string $workspace, string $conversation): JsonResponse
    {
        $model = $this->inbox->conversationModelForUser($request->user(), $conversation);

        return response()->json(['data' => $timeline->sidebar($this->storeId($request), $model->id)]);
    }

    public function telegramLink(Request $request, ContactService $contacts, TelegramOptInService $links, string $workspace, string $contact): JsonResponse
    {
        $link = $links->linkFor($contacts->queryForUser($request->user())->findOrFail($contact));
        abort_unless($link, 422, __('Connect a Telegram bot first.'));

        return response()->json(['data' => ['url' => $link['url']]]);
    }
}
