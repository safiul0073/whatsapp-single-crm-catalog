<?php

namespace App\Modules\Commerce\Storefront\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Commerce\Services\CountryPricingService;
use App\Modules\Commerce\Services\MetaConversionsService;
use App\Modules\Commerce\Services\StoreFeatures;
use App\Modules\Commerce\Storefront\Http\Requests\PackBoxesEstimateRequest;
use App\Modules\Commerce\Storefront\Http\Requests\PackFillOptionsRequest;
use App\Modules\Commerce\Storefront\Http\Requests\PackRequest;
use App\Modules\Commerce\Storefront\Models\CartGroup;
use App\Modules\Commerce\Storefront\Models\CartItem;
use App\Modules\Commerce\Storefront\Models\PackTemplate;
use App\Modules\Commerce\Storefront\Services\CartService;
use App\Modules\Commerce\Storefront\Services\PackSelectionService;
use App\Modules\Commerce\Storefront\Services\SmartBoxJourneyService;
use App\Modules\Commerce\Storefront\Services\StorefrontRegionService;
use App\Modules\Shipping\Models\ShippingZoneCountry;
use App\Modules\Shipping\Services\ShippingCalculatorService;
use App\Modules\Workspaces\Models\Workspace;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class PackController extends Controller
{
    public function __construct(private CartService $carts, private PackSelectionService $packs, private MetaConversionsService $conversions, private ShippingCalculatorService $shipping, private SmartBoxJourneyService $journeys, private CountryPricingService $pricing, private StorefrontRegionService $regions) {}

    public function templates(Request $r): JsonResponse
    {
        $workspace = $r->attributes->get('store_workspace')->id;
        if (! StoreFeatures::retailEnabled($workspace)) {
            return response()->json(['data' => []]);
        }
        $templates = PackTemplate::query()->where('workspace_id', $workspace)->where('published', true)->whereNotNull('max_weight_kg')
            ->orderBy('max_weight_kg')->orderBy('position')->orderBy('id')
            ->get(['id', 'name', 'description', 'position', 'published', 'max_weight_kg', 'min_weight_kg', 'packaging_weight_kg']);

        // Boxes accept any retail product, which the builder loads from the catalog; `products` stays for older clients.
        return response()->json([
            'data' => $templates->map(fn (PackTemplate $template): array => [...$template->toArray(), 'products' => []]),
            'meta' => ['smartbox' => SmartBoxJourneyService::settings($r->attributes->get('store_workspace'))],
        ]);
    }

    public function store(PackRequest $r): JsonResponse
    {
        return $this->mutate($r);
    }

    public function update(PackRequest $r, int $id): JsonResponse
    {
        return $this->mutate($r, $id);
    }

    public function preview(PackRequest $r): JsonResponse
    {
        return $this->mutate($r, $r->integer('replace_group_id') ?: null, true);
    }

    private function mutate(PackRequest $r, ?int $id = null, bool $preview = false): JsonResponse
    {
        $type = $r->input('selection.type');
        $workspaceId = $r->attributes->get('store_workspace')?->id;
        abort_unless(match ($type) {
            'custom_pack' => StoreFeatures::retailEnabled($workspaceId),
            'whole_lot' => StoreFeatures::retailEnabled($workspaceId) || StoreFeatures::wholesaleEnabled($workspaceId),
            default => StoreFeatures::wholesaleEnabled($workspaceId),
        }, 422, $type === 'custom_pack' ? 'Custom orders are not available in this store.' : 'Wholesale is not available in this store.');
        $connection = DB::connection();
        $connection->beginTransaction();
        try {
            $cart = $this->carts->resolve($r, true);
            $selection = $r->validated('selection');
            $key = (string) $r->header('Idempotency-Key');
            $hash = hash('sha256', json_encode($selection, JSON_THROW_ON_ERROR));
            if (! $preview && ! $id) {
                abort_unless(Str::isUuid($key), 422, 'Idempotency-Key must be a UUID.');
                $existing = CartGroup::query()->where('cart_id', $cart->id)->where('request_key', $key)->first();
                if ($existing) {
                    abort_unless(hash_equals($existing->request_hash, $hash), 409, 'This idempotency key has different contents.');
                    $summary = $this->carts->shopperSummary($r, $cart);
                    $connection->commit();

                    return response()->json(['data' => $summary]);
                }
            }
            $expanded = $this->packs->validate($cart->workspace_id, $selection);
            if ($id) {
                $group = CartGroup::query()->where('cart_id', $cart->id)->whereNull('removed_at')->find($id);
                abort_unless($group, 422, 'The specified group does not exist in your cart.');
            } else {
                abort_if(CartGroup::query()->where('cart_id', $cart->id)->whereNull('removed_at')->count() >= 50, 422, 'Cart is full.');
                // One custom box per order: change the box already in the cart instead of adding a second one.
                abort_if($type === 'custom_pack' && ! $preview && CartGroup::query()->where('cart_id', $cart->id)->whereNull('removed_at')->get(['selection'])->contains(fn (CartGroup $g): bool => ($g->selection['type'] ?? null) === 'custom_pack'), 422, 'Your cart already has a box. Edit it or remove it to start a new one.');
                if ($type === 'whole_lot' && ! $preview) {
                    $this->carts->clearProduct($cart, (int) $selection['product_id']);
                }
                $group = new CartGroup(['workspace_id' => $cart->workspace_id, 'cart_id' => $cart->id]);
            }
            $group->selection = $expanded['selection'];
            if (! $id && ! $preview) {
                $group->request_key = $key;
                $group->request_hash = $hash;
            }
            $group->save();
            CartItem::query()->where('cart_id', $cart->id)->where('group_id', $group->id)->delete();
            foreach ($expanded['rows'] as $row) {
                CartItem::query()->create(['workspace_id' => $cart->workspace_id, 'cart_id' => $cart->id, 'group_id' => $group->id, ...collect($row)->except('mode')->all()]);
            }
            $summary = $this->carts->shopperSummary($r, $cart);
            $newIds = CartItem::query()->where('group_id', $group->id)->pluck('id')->all();
            $errors = collect($summary['warnings'])->filter(fn ($w) => ($w['item_id'] ?? null) === 'cart' || ($w['group_id'] ?? null) === $group->id || in_array($w['item_id'], $newIds, true))->pluck('message')->all();
            if ($errors) {
                throw ValidationException::withMessages(['selection' => $errors]);
            }
            if ($preview) {
                $previewGroup = collect($summary['groups'])->firstWhere('id', $group->id);
                $summary['preview_group'] = $previewGroup;
                $summary['group'] = $previewGroup ? [
                    'price' => $previewGroup['total'] ?? $previewGroup['price'] ?? '0.00',
                    'total_pieces' => $previewGroup['total_pieces'] ?? 0,
                    'name' => $previewGroup['name'] ?? '',
                    'requirements' => $previewGroup['requirements'] ?? [],
                    'violations' => $previewGroup['violations'] ?? [],
                    'items' => $previewGroup['items'] ?? [],
                ] : null;
                $summary['pack_weight'] = $this->packWeight($r, $expanded);
                $connection->rollBack();
            } else {
                if (! $id) {
                    $this->conversions->queueAddToCart($r, $summary, collect($summary['items'])->where('group_id', $group->id)->values()->all());
                }
                $connection->commit();
            }

            return response()->json(['data' => $summary]);
        } catch (\Throwable $e) {
            $connection->rollBack();
            throw $e;
        }
    }

    /**
     * Every retail product light enough to top up a custom order box with the weight it still has room for.
     */
    public function fillOptions(PackFillOptionsRequest $r): JsonResponse
    {
        $workspace = $r->attributes->get('store_workspace');
        abort_unless(StoreFeatures::retailEnabled($workspace->id), 422, 'Custom orders are not available in this store.');

        return response()->json($this->journeys->fillOptions(
            $workspace,
            (float) $r->validated('remaining_kg'),
            array_map('intval', $r->validated('exclude_variant_ids') ?? []),
            $r->validated('q'),
            (int) ($r->validated('page') ?? 1),
        ));
    }

    /**
     * Checks several custom order boxes at once without touching the cart: each box's weight or its errors,
     * and one zone-rate shipping estimate for every valid box together, as checkout charges it.
     */
    public function estimate(PackBoxesEstimateRequest $r): JsonResponse
    {
        $workspace = $r->attributes->get('store_workspace');
        abort_unless(StoreFeatures::retailEnabled($workspace->id), 422, 'Custom orders are not available in this store.');

        $boxes = [];
        $rows = [];
        $totalKg = 0.0;
        foreach ($r->validated('boxes') as $index => $box) {
            try {
                $expanded = $this->packs->validate($workspace->id, ['type' => 'custom_pack', ...$box]);
            } catch (ValidationException $e) {
                $boxes[] = ['index' => $index, 'valid' => false, 'errors' => array_values(Arr::flatten($e->errors()))];

                continue;
            }
            $perPack = (float) ($expanded['requirements']['pack_weight_kg'] ?? 0);
            $boxKg = round($perPack * (int) $box['pack_count'], 3);
            $totalKg += $boxKg;
            array_push($rows, ...$expanded['rows']);
            $boxes[] = ['index' => $index, 'valid' => true, 'errors' => [], 'per_pack_kg' => $perPack, 'total_kg' => $boxKg];
        }
        $country = $this->estimateCountry($r, $workspace);
        $smartbox = SmartBoxJourneyService::settings($workspace);
        foreach ($r->validated('boxes') as $index => $box) {
            $boxes[$index]['journey'] = $smartbox['enabled'] && $country !== '' ? $this->journeys->journey($workspace, $box, $country) : null;
        }
        $estimate = $rows !== [] && $country !== '' ? $this->shippingEstimate($workspace, $rows, $country) : null;

        return response()->json(['data' => [
            'boxes' => $boxes,
            'total_kg' => round($totalKg, 3),
            'unavailable_variant_ids' => $this->packs->unavailableCustomVariantIds($workspace->id, collect($r->validated('boxes'))->flatMap(fn (array $box): array => array_column($box['items'] ?? [], 'variant_id'))->all()),
            'shipping_estimate' => $estimate,
            'size_shipping' => $country !== '' ? $this->sizeShipping($workspace, $country) : [],
            'rates_are_sample' => (bool) ($estimate['sample'] ?? false) || collect($boxes)->contains(fn (array $box): bool => (bool) data_get($box, 'journey.rates_are_sample')),
            'smartbox' => $smartbox,
        ]]);
    }

    /**
     * Shipping for one full box of each size on its own, so shoppers can compare the cost per kg between sizes.
     *
     * @return list<array{template_id: int, weight_kg: float, price: string, per_kg: string, currency: string}>
     */
    private function sizeShipping(Workspace $workspace, string $country): array
    {
        $sizes = [];
        $templates = PackTemplate::query()->where('workspace_id', $workspace->id)->where('published', true)->whereNotNull('max_weight_kg')->get(['id', 'max_weight_kg']);
        foreach ($templates as $template) {
            $kg = (float) $template->max_weight_kg;
            if ($kg <= 0) {
                continue;
            }
            $weight = ['total_physical_weight_kg' => $kg, 'total_volumetric_air_kg' => $kg, 'total_volumetric_sea_kg' => $kg];
            $rate = $this->shipping->getAvailableRates($workspace, $country, $weight, true)
                ->sortBy(fn ($rate): int => $this->shipping->rateMinor($rate))->first();
            if (! $rate) {
                continue;
            }
            $price = $this->shipping->rateTotal($rate);
            $sizes[] = ['template_id' => $template->id, 'weight_kg' => $kg, 'price' => number_format($price, 2, '.', ''), 'per_kg' => number_format($price / $kg, 2, '.', ''), 'currency' => $rate->currency];
        }

        return $sizes;
    }

    /**
     * The country asked for (a delivery address), else the shopper's country, else the store's first shipping zone country.
     */
    private function estimateCountry(PackRequest|PackBoxesEstimateRequest $r, Workspace $workspace): string
    {
        $country = $r->validated('country') ?: $this->pricing->country() ?? $this->regions->detect($r);

        return strtoupper((string) ($country ?: ShippingZoneCountry::query()->where('workspace_id', $workspace->id)->orderBy('id')->value('country_code')));
    }

    /**
     * Weight of one previewed custom order box and the zone-rate shipping estimate for one box and for all of them.
     */
    private function packWeight(PackRequest $r, array $expanded): ?array
    {
        if (($expanded['selection']['type'] ?? null) !== 'custom_pack') {
            return null;
        }
        $workspace = $r->attributes->get('store_workspace');
        $perPack = (float) ($expanded['requirements']['pack_weight_kg'] ?? 0);
        $packCount = max(1, (int) ($expanded['selection']['pack_count'] ?? 1));
        $country = $this->estimateCountry($r, $workspace);
        $oneBox = array_map(fn (array $row): array => [...$row, 'quantity' => intdiv((int) $row['quantity'], $packCount)], $expanded['rows']);

        return [
            'per_pack_kg' => $perPack,
            'total_kg' => round($perPack * $packCount, 3),
            'max_kg' => $expanded['requirements']['max_weight_kg'] ?? null,
            'min_kg' => $expanded['requirements']['min_weight_kg'] ?? null,
            'shipping_estimate' => $country !== '' ? $this->shippingEstimate($workspace, $oneBox, $country) : null,
            'total_shipping_estimate' => $country !== '' ? $this->shippingEstimate($workspace, $expanded['rows'], $country) : null,
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     *                                            The rate's weight band is sent too, so shoppers see how much more fits before shipping goes up.
     * @return array{price: string, currency: string, country: string, method: ?string, chargeable_kg: float, slab_max_kg: ?float, flat: bool}|null
     */
    private function shippingEstimate(Workspace $workspace, array $rows, string $country): ?array
    {
        $quote = $this->shipping->getQuote($workspace, $rows, $country, null, true);
        $rate = $quote['selected_rate'];
        if (! $rate) {
            return null;
        }

        return [
            'price' => number_format((float) $quote['shipping_price'], 2, '.', ''),
            'currency' => $quote['shipping_currency'],
            'country' => $country,
            'method' => $rate->method?->name,
            'chargeable_kg' => round((float) $rate->chargeable_weight_kg, 3),
            'slab_max_kg' => $rate->max_weight_kg !== null ? (float) $rate->max_weight_kg : null,
            'flat' => (float) $rate->price_per_kg == 0.0,
            'sample' => (bool) $rate->is_sample,
        ];
    }

    public function destroy(Request $r, int $id): JsonResponse
    {
        return DB::transaction(function () use ($r, $id) {
            $cart = $this->carts->resolve($r, true);
            $this->carts->removeGroup($cart, $id);

            return response()->json(['data' => $this->carts->shopperSummary($r, $cart)]);
        });
    }
}
