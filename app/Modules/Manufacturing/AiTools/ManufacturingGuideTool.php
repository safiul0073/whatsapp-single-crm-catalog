<?php

namespace App\Modules\Manufacturing\AiTools;

use App\Modules\Commerce\Services\StorefrontUrl;
use App\Modules\Manufacturing\Models\ManufacturingSetting;
use App\Modules\Manufacturing\Models\ProductType;
use App\Modules\Shared\Support\ModuleRegistry;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;

/**
 * What the store can manufacture as a custom/private-label order and how the process works. Never includes
 * costing, margins or price guesses: prices only come from a quotation.
 */
class ManufacturingGuideTool implements Tool
{
    public function __construct(public int $workspaceId) {}

    /**
     * Whether the store assistant should offer the manufacturing tools: the module is on for the platform and
     * the store accepts inquiries.
     */
    public static function availableFor(int $workspaceId): bool
    {
        return app(ModuleRegistry::class)->descriptorFor('manufacturing') !== null
            && ManufacturingSetting::query()->where('workspace_id', $workspaceId)->where('enabled', true)->exists();
    }

    public function description(): string
    {
        return 'Get the custom garment manufacturing (start your own clothing brand / private label / bulk custom order) options of this store: product types with minimum order quantity, fabrics, GSM, sizes, customisation options, the step-by-step process, payment terms and the inquiry link. Use it when the customer asks about making their own brand, custom printing or embroidery in bulk, MOQ, or how to request a quotation.';
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'product' => $schema->string()->description('Optional product type the customer asked about, e.g. "hoodie".'),
        ];
    }

    public function handle(Request $request): string
    {
        $settings = ManufacturingSetting::forWorkspace($this->workspaceId);
        if (! $settings->enabled) {
            return json_encode(['available' => false, 'message' => 'This store does not take custom manufacturing orders.']);
        }
        $urls = app(StorefrontUrl::class);
        $wanted = mb_strtolower(trim((string) $request->string('product')));
        $types = ProductType::query()->where('workspace_id', $this->workspaceId)->where('active', true)->orderBy('position')->orderBy('id')->get()
            ->map(fn (ProductType $type): array => array_filter([
                'name' => $type->name,
                'description' => $type->description,
                'minimum_order_pcs' => (int) ($type->min_qty ?: $settings->default_min_qty),
                'fabrics' => $type->fabrics ?: null,
                'gsm' => $type->gsm_options ?: null,
            ], fn ($value): bool => $value !== null && $value !== ''));
        if ($wanted !== '') {
            $matches = $types->filter(fn (array $type): bool => str_contains(mb_strtolower($type['name']), $wanted) || str_contains($wanted, mb_strtolower($type['name'])));
            $types = $matches->isNotEmpty() ? $matches : $types;
        }
        $options = $settings->resolvedOptions();
        $advance = (int) ($settings->options['advance_percent'] ?? 50);

        return json_encode([
            'available' => true,
            'product_types' => $types->values()->all(),
            'default_minimum_order_pcs' => (int) $settings->default_min_qty,
            'fabrics' => $options['fabrics'],
            'gsm' => $options['gsm'],
            'sizes' => $options['sizes'],
            'customisation' => array_map(fn (string $key): string => str_replace('_', ' ', $key), $options['customizations']),
            'process' => [
                'Send an inquiry with product, fabric, GSM, colours, quantity per size, customisation, target price, delivery date and your design/logo/tech pack files.',
                'You get an inquiry number on the spot; a merchandiser reviews it and prepares a quotation.',
                'Review the quotation in your account and accept it, decline it or ask for a revision.',
                'Optional: request a sample before bulk production and approve it.',
                'After acceptance you get a proforma invoice and purchase order. Pay the '.$advance.'% advance (upload the payment proof) to start production.',
                'Follow production stage by stage (fabric, cutting, printing/embroidery, sewing, quality control, finishing, packing) with photos and videos, and chat with your merchandiser.',
                'Pay the balance before shipment; you get the carrier and tracking number when it ships.',
            ],
            'pricing' => 'Prices are given only in the quotation after the inquiry is reviewed. Do not quote or estimate a price.',
            'landing_page' => $urls->path($this->workspaceId, 'custom-manufacturing'),
            'start_inquiry' => $urls->path($this->workspaceId, 'custom-manufacturing/inquiry'),
            'my_inquiries' => $urls->path($this->workspaceId, 'account/manufacturing'),
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    }
}
