<?php

namespace App\Modules\Manufacturing\Services;

use App\Models\User;
use App\Modules\Commerce\Services\OrderMoney;
use App\Modules\Manufacturing\Models\FabricPlan;
use App\Modules\Manufacturing\Models\Inquiry;
use Illuminate\Validation\ValidationException;

/**
 * Works out how much fabric an inquiry needs from its garment, sizes, colours and GSM.
 * resources/js/components/manufacturing-fabric.js shows the same sums live on the page:
 * keep the two in step.
 */
class FabricConsumptionService
{
    /**
     * Finished measurements in cm for size M. `length` is body length, outside leg or skirt
     * length, `width` half chest, thigh, hip or waist, `sleeve_width` half the upper arm.
     * `extra` covers collar, rib, hood and pockets. Garments cut from many small pieces start
     * from `panels` (name, length, width, count) instead. First match wins.
     */
    private const GARMENTS = [
        'hoodie' => ['match' => '/hood/', 'shape' => 'top', 'length' => 70, 'width' => 58, 'sleeve' => 62, 'extra' => 25],
        'shorts' => ['match' => '/\bshorts\b|sweatshort/', 'shape' => 'bottom', 'length' => 50, 'width' => 34, 'extra' => 10],
        'pants' => ['match' => '/pant|trouser|jogger|legging|jean|chino/', 'shape' => 'bottom', 'length' => 102, 'width' => 32, 'extra' => 10],
        'jacket' => ['match' => '/jacket|\bcoat|blazer/', 'shape' => 'set_in', 'length' => 70, 'width' => 58, 'sleeve' => 63, 'sleeve_width' => 24, 'extra' => 20],
        'sweatshirt' => ['match' => '/sweat|crew ?neck|pullover/', 'shape' => 'top', 'length' => 68, 'width' => 56, 'sleeve' => 60, 'extra' => 12],
        'polo' => ['match' => '/polo/', 'shape' => 'top', 'length' => 72, 'width' => 53, 'sleeve' => 22, 'extra' => 8],
        'tank' => ['match' => '/tank|singlet|sleeveless|\bvest\b/', 'shape' => 'top', 'length' => 70, 'width' => 50, 'extra' => 3],
        'flared_skirt' => ['match' => '/(circle|flare|flared|skater|umbrella).*skirt/', 'shape' => 'circle', 'length' => 55, 'width' => 36, 'extra' => 5],
        'skirt' => ['match' => '/skirt/', 'shape' => 'skirt', 'length' => 60, 'width' => 50, 'extra' => 8],
        'long_sleeve' => ['match' => '/(long|full)[ -]?sleeved? (t-?\s?shirt|tee)/', 'shape' => 'top', 'length' => 72, 'width' => 52, 'sleeve' => 62, 'extra' => 3],
        'oversized' => ['match' => '/oversize|drop ?-?sho/', 'shape' => 'top', 'length' => 74, 'width' => 60, 'sleeve' => 24, 'extra' => 3],
        'tshirt' => ['match' => '/\b(t|tee)-?\s?shirt|\btees?\b|jersey/', 'shape' => 'top', 'length' => 72, 'width' => 52, 'sleeve' => 21, 'extra' => 3],
        'shirt' => ['match' => '/\bshirts?\b/', 'shape' => 'set_in', 'length' => 76, 'width' => 56, 'sleeve' => 64, 'sleeve_width' => 22, 'extra' => 12],
        'dress' => ['match' => '/dress|gown/', 'shape' => 'top', 'length' => 100, 'width' => 50, 'sleeve' => 21, 'extra' => 5],
        'cap' => ['match' => '/\b(cap|caps|hat|hats|beanie|beanies)\b/', 'shape' => 'flat', 'length' => 40, 'width' => 45, 'extra' => 10,
            'panels' => [['Crown panel', 18, 12, 6], ['Brim', 20, 9, 2], ['Sweatband', 60, 4, 1]]],
        'bag' => ['match' => '/\bbags?\b|tote/', 'shape' => 'flat', 'length' => 90, 'width' => 42, 'extra' => 15,
            'panels' => [['Front and back', 44, 42, 2], ['Handle', 65, 8, 2]]],
        'apron' => ['match' => '/apron/', 'shape' => 'flat', 'length' => 90, 'width' => 70, 'extra' => 10,
            'panels' => [['Body', 90, 70, 1], ['Pocket', 22, 35, 1], ['Ties', 90, 6, 3]]],
        'towel' => ['match' => '/towel|blanket|scarf|bandana|flag|bed ?sheet/', 'shape' => 'flat', 'length' => 140, 'width' => 70, 'extra' => 3],
        'other' => ['match' => null, 'shape' => 'top', 'length' => 72, 'width' => 52, 'sleeve' => 21, 'extra' => 5],
    ];

    /** How much more fabric each bigger size takes when only size M is known. */
    private const GRADE_PERCENT = 4;

    private const CUT_LOSS_PERCENT = 12;

    private const SIZE_STEPS = [
        'XXS' => -3, '2XS' => -3, 'XS' => -2, 'S' => -1, 'SMALL' => -1, 'M' => 0, 'MEDIUM' => 0, 'L' => 1, 'LARGE' => 1, 'XL' => 2,
        'XXL' => 3, '2XL' => 3, 'XXXL' => 4, '3XL' => 4, '4XL' => 5, '5XL' => 6, 'ONE SIZE' => 0, 'FREE SIZE' => 0,
    ];

    /** Fabrics bought by length instead of weight. */
    private const WOVEN = '/denim|twill|canvas|poplin|oxford|woven|linen|chambray|corduroy|satin/';

    public function __construct(private InquiryService $inquiries, private CostingService $costings) {}

    /**
     * @return list<string>
     */
    public static function garments(): array
    {
        return array_keys(self::GARMENTS);
    }

    /**
     * @return array<string, array{label: string, shape: string, method: string, length: int, width: int, sleeve: int, sleeve_width: int, extra: int, grade: int, panels: list<array{name: string, length: int, width: int, count: int}>}>
     */
    public function garmentOptions(): array
    {
        $labels = [
            'hoodie' => __('Hoodie'), 'shorts' => __('Shorts'), 'pants' => __('Pants / joggers'), 'jacket' => __('Jacket'), 'sweatshirt' => __('Sweatshirt'),
            'polo' => __('Polo shirt'), 'tank' => __('Tank top'), 'dress' => __('Dress'), 'long_sleeve' => __('Long sleeve T-shirt'), 'oversized' => __('Oversized / drop shoulder T-shirt'),
            'cap' => __('Cap / hat'), 'bag' => __('Bag'), 'shirt' => __('Shirt (woven, button-up)'), 'skirt' => __('Straight skirt'), 'flared_skirt' => __('Flared / circle skirt'), 'apron' => __('Apron'), 'towel' => __('Towel, scarf or blanket'), 'tshirt' => __('T-shirt'), 'other' => __('Something else'),
        ];

        return array_map(
            fn (string $key): array => ['label' => $labels[$key], ...$this->defaults($key)],
            array_combine(self::garments(), self::garments()),
        );
    }

    /**
     * @return array{shape: string, method: string, length: int, width: int, sleeve: int, sleeve_width: int, extra: int, grade: int, panels: list<array{name: string, length: int, width: int, count: int}>}
     */
    private function defaults(string $garment): array
    {
        $values = self::GARMENTS[$garment];

        return [
            'shape' => $values['shape'],
            'method' => isset($values['panels']) ? 'panels' : 'measure',
            'length' => $values['length'],
            'width' => $values['width'],
            'sleeve' => $values['sleeve'] ?? 0,
            'sleeve_width' => $values['sleeve_width'] ?? 0,
            'extra' => $values['extra'],
            'grade' => $values['shape'] === 'flat' ? 0 : self::GRADE_PERCENT,
            'panels' => array_map(fn (array $panel): array => ['name' => __($panel[0]), 'length' => $panel[1], 'width' => $panel[2], 'count' => $panel[3]], $values['panels'] ?? []),
        ];
    }

    public function detectGarment(string $productName): string
    {
        $name = mb_strtolower($productName);
        foreach (self::GARMENTS as $key => $garment) {
            if ($garment['match'] !== null && preg_match($garment['match'], $name)) {
                return $key;
            }
        }

        return 'other';
    }

    /**
     * How many size steps a size is away from M, or null for one we cannot place (kids, waist sizes).
     */
    public function sizeStep(string $size): ?int
    {
        return self::SIZE_STEPS[mb_strtoupper(trim($size))] ?? null;
    }

    /**
     * The saved plan, or an unsaved one filled in from the inquiry and from what this factory
     * last used for the same garment and the same fabric.
     */
    public function planFor(Inquiry $inquiry): FabricPlan
    {
        return $inquiry->fabricPlan ?? $this->suggest($inquiry);
    }

    private function suggest(Inquiry $inquiry): FabricPlan
    {
        $garment = $this->detectGarment($inquiry->product_name);
        $defaults = $this->defaults($garment);
        $woven = preg_match(self::WOVEN, mb_strtolower((string) $inquiry->fabric)) === 1;
        $history = fn () => FabricPlan::query()->where('workspace_id', $inquiry->workspace_id)->latest('updated_at')->latest('id');
        $sameGarment = $garment === 'other' ? null : $history()->where('garment', $garment)->first();
        $sameFabric = $inquiry->fabric === null ? null : $history()->where('fabric', $inquiry->fabric)->where('currency', $inquiry->currency)->whereNotNull('price_minor')->first();

        // A marker belongs to one order's sizes and fabric, so it is never carried over.
        $sameMethod = $sameGarment && $sameGarment->method !== 'marker' ? $sameGarment : null;

        return new FabricPlan([
            'method' => $sameMethod?->method ?? $defaults['method'],
            'details' => [...$this->defaultDetails($garment), ...array_diff_key($sameGarment?->details ?? [], ['marker_length_cm' => true, 'marker_pieces' => true])],
            'workspace_id' => $inquiry->workspace_id,
            'inquiry_id' => $inquiry->id,
            'garment' => $garment,
            'fabric' => $inquiry->fabric,
            'gsm' => $inquiry->gsm,
            'unit' => $sameFabric?->unit ?? ($woven ? 'm' : 'kg'),
            'length_cm' => $sameGarment?->length_cm ?? $defaults['length'],
            'width_cm' => $sameGarment?->width_cm ?? $defaults['width'],
            'sleeve_cm' => $sameGarment?->sleeve_cm ?? $defaults['sleeve'],
            'extra_percent' => $sameGarment?->extra_percent ?? $defaults['extra'],
            'wastage_percent' => $sameFabric?->wastage_percent ?? ($woven ? 15 : 10),
            'fabric_width_cm' => $sameFabric?->fabric_width_cm ?? 150,
            'price_minor' => $sameFabric?->price_minor,
            'currency' => $inquiry->currency,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function defaultDetails(string $garment): array
    {
        $defaults = $this->defaults($garment);

        return ['sleeve_width_cm' => $defaults['sleeve_width'], 'panels' => $defaults['panels'], 'marker_length_cm' => null, 'marker_pieces' => null, 'sample_weight_g' => null, 'cut_loss_percent' => self::CUT_LOSS_PERCENT, 'grade_percent' => $defaults['grade']];
    }

    /**
     * Per piece figures are net, in grams (kg plans) or centimetres (metre plans). Wastage is
     * added per colour, because each colour is dyed and bought on its own, and rounded up to 0.1.
     *
     * @return array{ready: bool, sizes: list<array{size: string, qty: int, step: int|null, per_piece: float, overridden: bool}>, colors: list<array{color: string, qty: int, buy: float}>, pieces: int, buy: float, per_piece: float, cost_minor: int|null}
     */
    public function calculate(FabricPlan $plan, Inquiry $inquiry): array
    {
        $rows = collect($inquiry->size_breakdown)->map(fn (array $row): array => ['color' => (string) ($row['color'] ?? ''), 'size' => (string) ($row['size'] ?? ''), 'qty' => (int) $row['qty']]);
        $sizes = $rows->groupBy('size')->map(function ($group, $size) use ($plan): array {
            $override = (float) ($plan->overrides[$size] ?? 0);

            return [
                'size' => (string) $size,
                'qty' => $group->sum('qty'),
                'step' => $this->sizeStep((string) $size),
                'per_piece' => $override > 0 ? $override : $this->perPiece($plan, $this->sizeStep((string) $size) ?? 0),
                'overridden' => $override > 0,
            ];
        });
        $colors = $rows->groupBy('color')->map(function ($group, $color) use ($plan, $sizes): array {
            $net = $group->sum(fn (array $row): float => $row['qty'] * $sizes[$row['size']]['per_piece']);

            return ['color' => (string) $color, 'qty' => $group->sum('qty'), 'buy' => $this->roundUp($net * (1 + $plan->wastage_percent / 100) / ($plan->unit === 'm' ? 100 : 1000), 1)];
        })->values()->all();
        $pieces = (int) $rows->sum('qty');
        $buy = round(array_sum(array_column($colors, 'buy')), 1);

        return [
            'ready' => $pieces > 0 && $sizes->every(fn (array $size): bool => $size['per_piece'] > 0),
            'sizes' => $sizes->values()->all(),
            'colors' => $colors,
            'pieces' => $pieces,
            'buy' => $buy,
            'per_piece' => $pieces > 0 ? $this->roundUp($buy / $pieces, 3) : 0.0,
            'cost_minor' => $plan->price_minor === null ? null : $this->costings->lineAmount((string) $buy, $plan->price_minor, 'per_order', $pieces),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function save(Inquiry $inquiry, array $data, User $actor): FabricPlan
    {
        $plan = $inquiry->fabricPlan()->firstOrNew();
        if ($plan->exists && ! empty($plan->actuals) && $plan->unit !== $data['unit']) {
            throw ValidationException::withMessages(['unit' => __('Fabric for this order is already recorded in :unit. The unit cannot change now.', ['unit' => $plan->unit])]);
        }
        $sizes = collect($inquiry->size_breakdown)->pluck('size')->map(fn ($size): string => (string) $size)->all();
        $overrides = collect($data['overrides'] ?? [])
            ->filter(fn (array $row): bool => (float) ($row['value'] ?? 0) > 0 && in_array((string) ($row['size'] ?? ''), $sizes, true))
            ->mapWithKeys(fn (array $row): array => [(string) $row['size'] => (float) $row['value']])->all();
        $price = $data['price'] ?? null;
        $defaults = $this->defaults($data['garment']);
        $decimal = fn (string $key, int|float|null $fallback): ?float => ($data[$key] ?? null) === null ? $fallback : (float) $data[$key];
        $panels = collect($data['panels'] ?? [])
            ->map(fn (array $row): array => ['name' => (string) ($row['name'] ?? ''), 'length' => (float) ($row['length'] ?? 0), 'width' => (float) ($row['width'] ?? 0), 'count' => (int) ($row['count'] ?? 0)])
            ->filter(fn (array $row): bool => $row['length'] > 0 && $row['width'] > 0 && $row['count'] > 0)->values()->all();

        $plan->fill([
            ...collect($data)->only(['garment', 'gsm', 'unit', 'method', 'wastage_percent'])->all(),
            'workspace_id' => $inquiry->workspace_id,
            'fabric' => $inquiry->fabric,
            'length_cm' => $decimal('length_cm', $defaults['length']),
            'width_cm' => $decimal('width_cm', $defaults['width']),
            'extra_percent' => $decimal('extra_percent', 0),
            'sleeve_cm' => $decimal('sleeve_cm', 0),
            'details' => [
                'sleeve_width_cm' => $decimal('sleeve_width_cm', 0),
                'panels' => $panels,
                'marker_length_cm' => $decimal('marker_length_cm', null),
                'marker_pieces' => $decimal('marker_pieces', null),
                'sample_weight_g' => $decimal('sample_weight_g', null),
                'cut_loss_percent' => $decimal('cut_loss_percent', 0),
                'grade_percent' => $decimal('grade_percent', 0),
            ],
            'fabric_width_cm' => $data['fabric_width_cm'] ?? 150,
            'price_minor' => $price === null || $price === '' ? null : OrderMoney::minor((string) $price, $this->costings->precision($inquiry)),
            'currency' => $inquiry->currency,
            'overrides' => $overrides === [] ? null : $overrides,
            'updated_by' => $actor->id,
        ]);
        if (! $this->calculate($plan, $inquiry)['ready']) {
            throw ValidationException::withMessages(['method' => __('Some fabric figures are missing. Fill in the fabric weight and the fields of the chosen method.')]);
        }
        $plan->save();
        $inquiry->setRelation('fabricPlan', $plan);
        $total = $this->calculate($plan, $inquiry)['buy'];
        $this->inquiries->event($inquiry, 'fabric_plan_saved', __('Fabric planned: :total :unit', ['total' => $total, 'unit' => $plan->unit]), 'internal', 'staff', $actor->id);

        return $plan;
    }

    /**
     * What the factory really received and used, per colour.
     *
     * @param  list<array{color?: string|null, received?: int|float|string|null, used?: int|float|string|null}>  $rows
     */
    public function recordActuals(FabricPlan $plan, Inquiry $inquiry, array $rows, User $actor): void
    {
        $colors = collect($inquiry->size_breakdown)->pluck('color')->map(fn ($color): string => (string) $color)->unique()->all();
        $number = fn (mixed $value): ?float => $value === null || $value === '' ? null : (float) $value;
        $actuals = collect($rows)
            ->filter(fn (array $row): bool => in_array((string) ($row['color'] ?? ''), $colors, true))
            ->mapWithKeys(fn (array $row): array => [(string) ($row['color'] ?? '') => ['received' => $number($row['received'] ?? null), 'used' => $number($row['used'] ?? null)]])
            ->filter(fn (array $row): bool => $row['received'] !== null || $row['used'] !== null)->all();
        $plan->update(['actuals' => $actuals === [] ? null : $actuals]);
        $this->inquiries->event($inquiry, 'fabric_recorded', __('Fabric received and used was updated'), 'internal', 'staff', $actor->id);
    }

    /**
     * The plan as a costing line, or null while it cannot be worked out.
     *
     * @return array{category: string, description: string, basis: string, qty: string, unit_cost: string}|null
     */
    public function costingLine(FabricPlan $plan, Inquiry $inquiry): ?array
    {
        $result = $this->calculate($plan, $inquiry);
        if (! $result['ready']) {
            return null;
        }

        return [
            'category' => 'fabric',
            'description' => trim(__(':fabric, :unit per piece with wastage', ['fabric' => trim($plan->fabric.($plan->gsm ? ' '.$plan->gsm.' GSM' : '')) ?: __('Fabric'), 'unit' => $plan->unit])),
            'basis' => 'per_piece',
            'qty' => (string) $result['per_piece'],
            'unit_cost' => $plan->price_minor === null ? '' : OrderMoney::decimal($plan->price_minor, $this->costings->precision($inquiry)),
        ];
    }

    /**
     * Net fabric for one piece, by the plan's own method. `$step` is the distance from size M.
     */
    private function perPiece(FabricPlan $plan, int $step): float
    {
        $details = $plan->details ?? [];
        $grade = max(0, 1 + $step * (float) ($details['grade_percent'] ?? 0) / 100);
        $gsm = (int) $plan->gsm;

        if ($plan->method === 'sample') {
            $grams = (float) ($details['sample_weight_g'] ?? 0) / (1 - min(80, (float) ($details['cut_loss_percent'] ?? 0)) / 100) * $grade;
            if ($plan->unit === 'kg') {
                return round($grams, 1);
            }
            $area = $gsm > 0 ? $grams * 10000 / $gsm : 0;
        } else {
            $area = match ($plan->method) {
                'panels' => array_sum(array_map(fn (array $panel): float => $panel['length'] * $panel['width'] * $panel['count'], $details['panels'] ?? [])) * $grade,
                'marker' => (float) ($details['marker_length_cm'] ?? 0) * $plan->fabric_width_cm / max(1, (float) ($details['marker_pieces'] ?? 0)),
                default => $this->measuredArea($plan, $step) * (1 + $plan->extra_percent / 100),
            };
        }

        return round($plan->unit === 'm' ? $area / max(1, $plan->fabric_width_cm) : $area * $gsm / 10000, 1);
    }

    /**
     * Fabric area in cm² from finished measurements, with seams and hems added. A bigger size
     * is 2 cm longer and 2.5 cm wider (thigh 1.5 cm), with 1 cm more on the sleeve.
     */
    private function measuredArea(FabricPlan $plan, int $step): float
    {
        $length = $plan->length_cm + 2 * $step;
        $width = $plan->width_cm + 2.5 * $step;
        $sleeve = $plan->sleeve_cm > 0 ? $plan->sleeve_cm + $step : 0;
        $sleeveWidth = (float) ($plan->details['sleeve_width_cm'] ?? 0) + $step;

        return match (self::GARMENTS[$plan->garment]['shape']) {
            'flat' => $plan->length_cm * $plan->width_cm,
            'bottom' => 4 * ($length + 10) * ($plan->width_cm + 1.5 * $step + 4),
            'skirt' => 2 * ($length + 8) * ($width + 4),
            // A full circle is cut from a square as wide as the circle; the waist sets the inner radius.
            'circle' => (2 * ($length + 3 + $width / M_PI)) ** 2,
            // Woven tops: body and sleeves are separate panels.
            'set_in' => 2 * ($length + 8) * ($width + 6) + ($sleeve > 0 ? 2 * ($sleeve + 8) * (2 * $sleeveWidth + 4) : 0),
            default => 2 * ($length + $sleeve + 10) * ($width + 4),
        };
    }

    private function roundUp(float $value, int $decimals): float
    {
        $scale = 10 ** $decimals;

        return ceil(round($value * $scale, 6)) / $scale;
    }
}
