<?php

namespace App\Modules\Commerce\Http\Controllers\User;

use App\Http\Controllers\Controller;
use App\Modules\Commerce\Http\Requests\CustomerPreferencesRequest;
use App\Modules\Commerce\Http\Requests\CustomerRetentionRequest;
use App\Modules\Commerce\Http\Requests\FollowUpSettingsRequest;
use App\Modules\Commerce\Models\FollowUp;
use App\Modules\Commerce\Models\FollowUpSetting;
use App\Modules\Commerce\Services\CustomerRetentionService;
use App\Modules\Commerce\Services\FollowUpService;
use App\Modules\Commerce\Storefront\Models\Customer;
use App\Modules\Contacts\Services\ContactConsentService;
use App\Modules\MarketingChannels\Services\WorkspaceResolver;
use App\Modules\MessageTemplates\Models\MessageTemplate;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Keeping customers: who went quiet, what is sent after delivery and what each customer agreed to.
 */
class CustomerRetentionController extends Controller
{
    public function __construct(protected WorkspaceResolver $workspaces, protected CustomerRetentionService $retention) {}

    public function index(CustomerRetentionRequest $request): View
    {
        $workspaceId = $this->workspaceId($request);
        $list = $request->listKey();
        $search = trim((string) $request->validated('search'));

        return view('commerce::user.retention.index', [
            'summary' => $this->retention->summary($workspaceId),
            'lists' => CustomerRetentionService::lists(),
            'list' => $list,
            'search' => $search,
            'customers' => $this->retention->page($workspaceId, $list, $request->user(), $search),
        ]);
    }

    public function saveCategory(CustomerRetentionRequest $request): RedirectResponse
    {
        $saved = $this->retention->saveAsCategory($this->workspaceId($request), $request->listKey());

        return back()
            ->with('success', trans_choice('The category “:name” now holds :count customer.|The category “:name” now holds :count customers.', $saved['count'], $saved))
            ->with('retention_category', $saved);
    }

    public function followUps(Request $request): View
    {
        $workspaceId = $this->workspaceId($request);
        $templates = MessageTemplate::query()->where('workspace_id', $workspaceId)->where('provider', 'whatsapp')->where('category', 'marketing')->orderBy('name')->get();

        return view('commerce::user.retention.follow-ups', [
            'settings' => FollowUpSetting::forWorkspace($workspaceId),
            'templates' => $templates->filter(fn (MessageTemplate $template): bool => FollowUpService::usableTemplate($template)),
            'log' => FollowUp::query()->with(['order', 'contact'])->where('workspace_id', $workspaceId)->latest('id')->paginate(20),
        ]);
    }

    public function updateFollowUps(FollowUpSettingsRequest $request): RedirectResponse
    {
        $workspaceId = $this->workspaceId($request);
        $data = $request->validated();
        $templateId = $data['whatsapp_template_id'] ?? null;
        abort_if($templateId && ! MessageTemplate::query()->where('workspace_id', $workspaceId)->whereKey($templateId)->exists(), 404);
        FollowUpSetting::query()->updateOrCreate(['workspace_id' => $workspaceId], [...$data, 'whatsapp_template_id' => $templateId]);

        return back()->with('success', $data['enabled'] ? __('Saved. Follow-ups are on.') : __('Saved. Follow-ups are off.'));
    }

    public function updatePreferences(CustomerPreferencesRequest $request, int $customer, ContactConsentService $consent): RedirectResponse
    {
        $contact = Customer::query()->where('workspace_id', $this->workspaceId($request))->findOrFail($customer)->contact;
        abort_unless($contact !== null, 404);
        $consent->choose($contact, $request->channels(), ContactConsentService::BY_STAFF, $request->user()->id);

        return back()->with('success', __('Message choices saved.'));
    }

    private function workspaceId(Request $request): int
    {
        return $this->workspaces->current($request->user())->id;
    }
}
