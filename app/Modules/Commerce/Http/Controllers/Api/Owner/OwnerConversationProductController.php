<?php

namespace App\Modules\Commerce\Http\Controllers\Api\Owner;

use App\Http\Controllers\Controller;
use App\Modules\Commerce\Http\Controllers\User\CommerceController;
use App\Modules\Commerce\Http\Requests\SendProductListRequest;
use App\Modules\Commerce\Http\Requests\SendProductMessageRequest;
use App\Modules\Commerce\Http\Requests\SendProductVideoRequest;
use App\Modules\Commerce\Services\CatalogMessageService;
use App\Modules\Inbox\Models\Conversation;
use App\Modules\Inbox\Services\InboxService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Products sent from an inbox chat, for people who may open that chat. */
class OwnerConversationProductController extends Controller
{
    public function __construct(protected CommerceController $commerce, protected InboxService $inbox, protected CatalogMessageService $messages) {}

    public function index(Request $request, string $workspace, string $conversation): JsonResponse
    {
        return $this->commerce->conversationProducts($request, $this->chat($request, $conversation));
    }

    public function catalog(Request $request, string $workspace, string $conversation): JsonResponse
    {
        return $this->commerce->sendCatalog($request, $this->chat($request, $conversation), $this->messages);
    }

    public function product(SendProductMessageRequest $request, string $workspace, string $conversation): JsonResponse
    {
        return $this->commerce->sendProduct($request, $this->chat($request, $conversation), $this->messages);
    }

    public function productList(SendProductListRequest $request, string $workspace, string $conversation): JsonResponse
    {
        return $this->commerce->sendProductList($request, $this->chat($request, $conversation), $this->messages);
    }

    public function video(SendProductVideoRequest $request, string $workspace, string $conversation): JsonResponse
    {
        return $this->commerce->sendProductVideo($request, $this->chat($request, $conversation), $this->messages);
    }

    protected function chat(Request $request, string $conversation): Conversation
    {
        return $this->inbox->conversationModelForUser($request->user(), $conversation);
    }
}
