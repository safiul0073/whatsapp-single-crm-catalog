<?php

namespace App\Modules\Commerce\Http\Controllers\Api\Owner;

use App\Http\Controllers\Controller;
use App\Modules\Commerce\Http\Requests\Api\Owner\OwnerCustomerListRequest;
use App\Modules\Commerce\Http\Requests\CustomerAccountRequest;
use App\Modules\Commerce\Http\Requests\CustomerPreferencesRequest;
use App\Modules\Commerce\Services\CustomerAccountService;
use App\Modules\Commerce\Services\OwnerCustomerPresenter;
use App\Modules\Commerce\Storefront\Models\Customer;
use App\Modules\Commerce\Storefront\Models\CustomerBadge;
use App\Modules\Commerce\Storefront\Services\OpenCartService;
use App\Modules\Commerce\Storefront\Services\StaffCustomerLoginService;
use App\Modules\Contacts\Services\ContactConsentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Store customers of the owner web app. */
class OwnerCustomerController extends Controller
{
    public function __construct(protected CustomerAccountService $accounts, protected OwnerCustomerPresenter $presenter) {}

    public function index(OwnerCustomerListRequest $request, OpenCartService $carts): JsonResponse
    {
        $storeId = (int) $request->attributes->get('mobile_workspace_id');
        $customers = $this->accounts->list($storeId, $request->filters());
        $spending = $this->accounts->spending($storeId, $customers->pluck('contact_id'));
        $pieces = $carts->pieces($storeId, $customers->pluck('id'));

        return response()->json([
            'data' => $customers->getCollection()->map(fn (Customer $customer): array => $this->presenter->row($customer, $spending, $pieces->get($customer->id, 0))),
            'meta' => [
                'badges' => CustomerBadge::query()->where('workspace_id', $storeId)->orderBy('rank')->get(['id', 'name']),
                'page' => $customers->currentPage(),
                'pages' => $customers->lastPage(),
                'from' => $customers->firstItem(),
                'to' => $customers->lastItem(),
                'total' => $customers->total(),
            ],
        ]);
    }

    public function show(Request $request, string $workspace, Customer $customer): JsonResponse
    {
        return response()->json(['data' => $this->presenter->detail($customer, $request->user())]);
    }

    public function store(CustomerAccountRequest $request): JsonResponse
    {
        $customer = $this->accounts->create((int) $request->attributes->get('mobile_workspace_id'), $request->validated());

        return response()->json(['message' => __('Customer :name added.', ['name' => $customer->contact?->name]), 'data' => ['id' => $customer->id]], 201);
    }

    public function update(CustomerAccountRequest $request, string $workspace, Customer $customer): JsonResponse
    {
        $this->accounts->update($customer, $request->validated(), clearsBlanks: true);

        return response()->json(['message' => __('Customer :name updated.', ['name' => $request->validated('name')]), 'data' => $this->presenter->detail($customer, $request->user())]);
    }

    public function destroy(string $workspace, Customer $customer): JsonResponse
    {
        $name = $customer->contact?->name;
        $this->accounts->delete($customer);

        return response()->json(['message' => __('Customer :name deleted. Their contact and orders were kept.', ['name' => $name])]);
    }

    public function preferences(CustomerPreferencesRequest $request, string $workspace, Customer $customer, ContactConsentService $consent): JsonResponse
    {
        abort_unless($customer->contact !== null, 404);
        $consent->choose($customer->contact, $request->channels(), ContactConsentService::BY_STAFF, $request->user()->id);

        return response()->json(['message' => __('Message choices saved.'), 'data' => $this->presenter->detail($customer, $request->user())]);
    }

    /** A one-time address that opens the store signed in as this customer. It works for a minute. */
    public function login(Request $request, string $workspace, Customer $customer, StaffCustomerLoginService $login): JsonResponse
    {
        abort_if(! $customer->contact || $customer->contact->blocked_at, 422, __('This customer account is not available.'));

        return response()->json(['data' => ['url' => $login->link($customer, $request->user())]]);
    }
}
