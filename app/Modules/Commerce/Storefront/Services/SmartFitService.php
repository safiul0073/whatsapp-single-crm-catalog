<?php

namespace App\Modules\Commerce\Storefront\Services;

use App\Modules\Commerce\Models\Product;
use App\Modules\Commerce\Models\ProductVariant;
use App\Modules\Commerce\Services\StoreFeatures;
use App\Modules\Commerce\Storefront\Jobs\RevalidateStorefront;
use App\Modules\Commerce\Storefront\Models\StorefrontSetting;
use Illuminate\Support\Collection;

/**
 * Smart Fit: suggests a size by comparing a customer's body, measured or estimated, with the
 * product's own measurement chart. The answer is always an estimate, never a promise.
 *
 * Everything inside is in centimetres and kilograms, all the way round. The website and the app
 * both ask this service, so they can never disagree.
 */
class SmartFitService
{
    public const GROUPS = ['men', 'women', 'children', 'unisex'];

    public const FITS = ['slim', 'regular', 'relaxed', 'oversized'];

    public const STRETCH = ['none', 'low', 'medium', 'high'];

    /** How the chart was measured: garment laid flat, garment all the way round, or the body it suits. */
    public const MEASURED = ['flat', 'round', 'body'];

    public const BODY_TYPES = ['slim', 'regular', 'broad'];

    public const PREFERENCES = ['slim', 'regular', 'loose'];

    public const MEASUREMENTS = ['chest', 'waist', 'hip', 'inseam'];

    /** Most the owner or the buyers' feedback can move a product, in sizes. */
    public const MAX_SHIFT = 2;

    public const INCH = 2.54;

    public const POUND = 0.45359237;

    /** The measurements that decide a size. Inseam only helps choose between sizes that already fit. */
    private const KEY = ['chest', 'waist', 'hip'];

    private const COLUMNS = ['chest' => '/chest|bust|pit/i', 'waist' => '/waist/i', 'hip' => '/\bhips?\b|\bseat\b/i', 'inseam' => '/in-?\s?seam|inside leg/i'];

    /** Believable garment or body measurements in cm; anything else is a typing or unit mistake. */
    private const LIMITS = ['chest' => [40, 220], 'waist' => [35, 220], 'hip' => [40, 230], 'inseam' => [10, 115]];

    private const WEIGHTS = ['chest' => 1.0, 'waist' => 0.8, 'hip' => 0.8, 'inseam' => 0.3];

    /** Being this many times too tight feels as bad as being once too loose. */
    private const TIGHT_FACTOR = 1.5;

    /** Two sizes whose scores are closer than this are both offered. */
    private const TIE = 0.2;

    private const LETTERS = ['XXXS' => 0, '3XS' => 0, 'XXS' => 1, '2XS' => 1, 'XS' => 2, 'S' => 3, 'SMALL' => 3, 'M' => 4, 'MEDIUM' => 4, 'L' => 5, 'LARGE' => 5, 'XL' => 6, '1XL' => 6, 'XXL' => 7, '2XL' => 7, 'XXXL' => 8, '3XL' => 8, 'XXXXL' => 9, '4XL' => 9, '5XL' => 10, '6XL' => 11, '7XL' => 12, '8XL' => 13];

    /**
     * The store's rules: the defaults from config/smart_fit.php with the owner's changes on top.
     *
     * @return array{rules: array<string, mixed>, stretch: array<string, int|float>, elastic_waist: array<string, int|float>, feedback: array<string, int>}
     */
    public function settings(int $workspaceId): array
    {
        $saved = (array) data_get(StorefrontSetting::query()->where('workspace_id', $workspaceId)->first()?->config, 'smart_fit', []);

        return array_replace_recursive($this->defaults(), array_intersect_key($saved, $this->defaults()));
    }

    /**
     * @return array<string, mixed>
     */
    public function defaults(): array
    {
        return collect(config('smart_fit'))->only(['rules', 'stretch', 'elastic_waist', 'feedback'])->all();
    }

    /**
     * @param  array<string, mixed>  $changes  Any of enabled, rules, stretch, elastic_waist and feedback
     */
    public function saveSettings(int $workspaceId, array $changes): void
    {
        $setting = StorefrontSetting::query()->firstOrNew(['workspace_id' => $workspaceId]);
        $config = (array) ($setting->config ?? []);
        $setting->config = [...$config, 'smart_fit' => [...(array) ($config['smart_fit'] ?? []), ...$changes]];
        $setting->save();
        StoreFeatures::flush();
        CmsService::forgetSettingsCache($workspaceId);
        RevalidateStorefront::dispatchAfterResponse($workspaceId, ['all']);
    }

    public function resetSettings(int $workspaceId): void
    {
        $setting = StorefrontSetting::query()->where('workspace_id', $workspaceId)->first();
        if ($setting) {
            $setting->config = [...(array) $setting->config, 'smart_fit' => ['enabled' => StoreFeatures::smartFitEnabled($workspaceId)]];
            $setting->save();
        }
    }

    /**
     * A product's Smart Fit answers, filled up with safe values.
     *
     * @return array{enabled: bool, group: ?string, fit: string, stretch: string, elastic_waist: bool, shift: float, adjusted_at: ?string}
     */
    public function productSettings(Product $product): array
    {
        $saved = (array) ($product->smart_fit ?? []);

        return [
            'enabled' => (bool) ($saved['enabled'] ?? true),
            'group' => in_array($saved['group'] ?? null, self::GROUPS, true) ? $saved['group'] : null,
            'fit' => in_array($saved['fit'] ?? null, self::FITS, true) ? $saved['fit'] : 'regular',
            'stretch' => in_array($saved['stretch'] ?? null, self::STRETCH, true) ? $saved['stretch'] : 'none',
            'elastic_waist' => (bool) ($saved['elastic_waist'] ?? false),
            'shift' => max(-self::MAX_SHIFT, min(self::MAX_SHIFT, (float) ($saved['shift'] ?? 0))),
            'adjusted_at' => $saved['adjusted_at'] ?? null,
        ];
    }

    /**
     * Owner-facing names of every choice.
     *
     * @return array<string, array<string, string>>
     */
    public static function labels(): array
    {
        return [
            'measured' => [
                'round' => __('Clothing, all the way round'),
                'flat' => __('Clothing, laid flat (one side)'),
                'body' => __('Body sizes, not the clothing'),
            ],
            'group' => ['men' => __('Men'), 'women' => __('Women'), 'children' => __('Children'), 'unisex' => __('Men and women')],
            'fit' => ['slim' => __('Slim'), 'regular' => __('Regular'), 'relaxed' => __('Relaxed'), 'oversized' => __('Oversized')],
            'stretch' => ['none' => __('No stretch'), 'low' => __('A little'), 'medium' => __('Medium'), 'high' => __('Very stretchy')],
            'measurement' => ['chest' => __('Chest'), 'waist' => __('Waist'), 'hip' => __('Hip'), 'inseam' => __('Inseam')],
            'body_type' => ['slim' => __('Slim'), 'regular' => __('Regular'), 'broad' => __('Broad / Athletic')],
            'preference' => ['slim' => __('Slim Fit'), 'regular' => __('Regular Fit'), 'loose' => __('Loose Fit')],
            'feel' => ['snug' => __('snug'), 'good' => __('fits well'), 'roomy' => __('roomy'), 'short' => __('short'), 'long' => __('long')],
        ];
    }

    /** "Suggest half a size bigger", for the size adjustment list. */
    public static function shiftLabel(float $shift): string
    {
        return match (true) {
            $shift > 0 => __(':n size bigger', ['n' => '+'.$shift]),
            $shift < 0 => __(':n size smaller', ['n' => $shift]),
            default => __('No change'),
        };
    }

    /** Who the product is probably for, to pre-fill the form. The owner confirms it. */
    public function guessGroup(Product $product): string
    {
        $categories = [];
        for ($category = $product->category, $depth = 0; $category && $depth < 10; $category = $category->parent, $depth++) {
            $categories[] = $category->name;
        }
        // Every new product starts with this gender text, so it says nothing.
        $gender = $product->gender === 'Unisex (Boys & Girls)' ? null : $product->gender;
        foreach ([implode(' ', $categories), $product->audienceRecord?->name, $gender, $product->name] as $text) {
            $group = match (true) {
                blank($text) => null,
                (bool) preg_match('/\b(kids?|child(ren)?|boys?|girls?|infants?|toddlers?|baby|babies|youth)\b/i', $text) => 'children',
                (bool) preg_match('/\bunisex\b/i', $text) => 'unisex',
                (bool) preg_match('/\b(wom[ae]n\'?s?|lad(y|ies)|female)\b/i', $text) => 'women',
                (bool) preg_match('/\b(m[ae]n\'?s?|gents?|male)\b/i', $text) => 'men',
                default => null,
            };
            if ($group) {
                return $group;
            }
        }

        return 'unisex';
    }

    /** Whether the store shows Find My Size on this product. */
    public function ready(Product $product): bool
    {
        // Most products of a store have no chart, so those are settled without any further work.
        return is_array($product->size_chart)
            && $this->productSettings($product)['enabled']
            && StoreFeatures::smartFitEnabled($product->workspace_id)
            && $this->issues($product) === [];
    }

    /**
     * What stops Smart Fit from trusting this product's chart. Empty when it can be used.
     *
     * @return list<array{code: string, size?: string, column?: string}>
     */
    public function issues(Product $product): array
    {
        $chart = $product->size_chart;
        if (! is_array($chart) || empty($chart['columns']) || empty($chart['rows'])) {
            return [['code' => 'missing_chart']];
        }

        $issues = [];
        if (! in_array($chart['measured'] ?? null, self::MEASURED, true)) {
            $issues[] = ['code' => 'not_measured'];
        }
        if ($this->productSettings($product)['group'] === null) {
            $issues[] = ['code' => 'no_group'];
        }

        $columns = $this->columns($chart);
        if (array_intersect(array_keys($columns), self::KEY) === []) {
            return [...$issues, ['code' => 'no_key_column']];
        }

        $rows = $this->rows($product);
        $charted = $rows->pluck('size')->all();
        foreach ($this->sizes($product) as $size) {
            if (! in_array($size, $charted, true)) {
                $issues[] = ['code' => 'missing_size', 'size' => $size];
            }
        }
        if ($rows->count() < 2) {
            return [...$issues, ['code' => 'few_sizes']];
        }

        foreach ($columns as $measurement => $index) {
            $label = (string) $chart['columns'][$index];
            $previous = null;
            foreach ($rows as $row) {
                $range = $this->centimetres($row['values'][$index] ?? '', $measurement, $chart);
                $at = ['size' => $row['size'], 'column' => $label];
                if ($range === null) {
                    $issues[] = ['code' => 'missing_value', ...$at];

                    continue;
                }
                $middle = array_sum($range) / 2;
                // Until the owner says how it was measured, a flat width is as believable as a full round.
                $flat = in_array($measurement, self::KEY, true) && ! isset($chart['measured']) ? 2 : 1;
                if ($middle * $flat < self::LIMITS[$measurement][0] || $middle > self::LIMITS[$measurement][1]) {
                    $issues[] = ['code' => 'odd_value', ...$at];
                } elseif ($previous !== null && $middle < $previous) {
                    $issues[] = ['code' => 'smaller_than_previous', ...$at];
                }
                $previous = $middle;
            }
        }

        return $issues;
    }

    /**
     * @param  array{code: string, size?: string, column?: string}  $issue
     */
    public function issueText(array $issue): string
    {
        $names = ['size' => $issue['size'] ?? '', 'column' => $issue['column'] ?? ''];

        return match ($issue['code']) {
            'missing_chart' => __('No size chart yet.'),
            'not_measured' => __('Say how the chart was measured: flat, all the way round, or body sizes.'),
            'no_group' => __('Choose who the product is for.'),
            'no_key_column' => __('Add a Chest, Waist or Hip column.'),
            'missing_size' => __('Size :size is not in the chart.', $names),
            'few_sizes' => __('The chart needs at least two sizes.'),
            'missing_value' => __(':column of size :size is empty or not a number.', $names),
            'odd_value' => __(':column of size :size does not look right. Check the number, the unit and how it was measured.', $names),
            'smaller_than_previous' => __(':column of size :size is smaller than the size before it.', $names),
            default => __('Check the size chart.'),
        };
    }

    /**
     * Suggests a size. Measurements are in cm and weight in kg.
     *
     * @param  array{group?: ?string, height?: ?float, weight?: ?float, body_type?: ?string, preference?: ?string, usual_size?: ?string, chest?: ?float, waist?: ?float, hip?: ?float, inseam?: ?float}  $input
     * @return array<string, mixed>
     */
    public function recommend(Product $product, array $input): array
    {
        $own = $this->productSettings($product);
        // Men and women of one height and weight are shaped differently, so a unisex product has to ask.
        if ($own['group'] === 'unisex' && ! in_array($input['group'] ?? null, ['men', 'women'], true)) {
            return ['status' => 'needs_more', 'fields' => ['group']];
        }
        $garmentGroup = $own['group'] === 'unisex' ? 'men' : $own['group'];
        $group = in_array($input['group'] ?? null, ['men', 'women'], true) && $own['group'] !== 'children' ? $input['group'] : $garmentGroup;
        $columns = $this->columns($product->size_chart);
        $body = $this->body($group, $input);

        $missing = array_values(array_diff(array_intersect(self::KEY, array_keys($columns)), array_keys($body)));
        if ($missing !== []) {
            // Height and weight fill in everything, so ask for those first unless they were already given.
            $asked = array_values(array_filter(['height', 'weight'], fn (string $key): bool => empty($input[$key])));

            return ['status' => 'needs_more', 'fields' => $asked !== [] ? $asked : $missing];
        }

        $preference = in_array($input['preference'] ?? null, self::PREFERENCES, true) ? $input['preference'] : 'regular';
        $scored = $this->score($product, $own, $garmentGroup, $group, $body, $preference);
        $wearable = $scored->reject(fn (array $size): bool => $size['blocked']);
        if ($wearable->isEmpty()) {
            return ['status' => 'no_size', 'reason' => 'too_small'];
        }

        $best = $wearable->sortBy('score')->keys()->first();
        $key = collect($scored[$best]['fit'])->whereIn('measurement', self::KEY);
        if ($best === $scored->keys()->last() && $key->min('off') < -1) {
            return ['status' => 'no_size', 'reason' => 'too_small'];
        }
        if ($best === $scored->keys()->first() && $key->min('off') > 1.5) {
            return ['status' => 'no_size', 'reason' => 'too_large'];
        }

        $other = collect([$best - 1, $best + 1])->filter(fn (int $i): bool => $wearable->has($i))->sortBy(fn (int $i): float => $wearable[$i]['score'])->first();
        $margin = $other === null ? INF : $wearable[$other]['score'] - $scored[$best]['score'];
        $estimated = $key->where('measured', false)->pluck('measurement')->values()->all();
        $chosen = [$best];
        if ($margin < self::TIE) {
            $usual = self::sizeKey((string) ($input['usual_size'] ?? ''));
            $match = collect([$best, $other])->first(fn (int $i): bool => $usual !== '' && self::sizeKey($scored[$i]['size']) === $usual);
            $chosen = $match === null ? [min($best, $other), max($best, $other)] : [$match];
        }

        $spread = $key->where('measured', false)->max('doubt') ?? 0;
        $stock = $this->stock($product);

        return [
            'status' => count($chosen) === 2 ? 'between' : 'recommended',
            'size' => $scored[count($chosen) === 2 ? $best : $chosen[0]]['size'],
            'confidence' => match (true) {
                $estimated === [] => $margin < self::TIE ? 'medium' : 'high',
                $margin >= 0.5 && $spread <= 1.2 => 'medium',
                default => 'low',
            },
            // The product was moved because of what buyers said, so nobody should size up or down again.
            'adjusted' => $own['shift'] != 0,
            // Measuring these would make the estimate better.
            'improve' => $estimated,
            'sizes' => collect($chosen)->map(fn (int $i): array => [
                'size' => $scored[$i]['size'],
                'in_stock' => $stock[$scored[$i]['size']] ?? false,
                'fit' => collect($scored[$i]['fit'])->map(fn (array $part): array => [
                    'measurement' => $part['measurement'],
                    'feel' => $part['feel'],
                    'body_cm' => round($part['body'], 1),
                    'measured' => $part['measured'],
                ])->values()->all(),
            ])->all(),
        ];
    }

    /** Letters mean the same size however they are written: XXL, 2XL and "xxl". */
    public static function sizeKey(string $size): string
    {
        $size = strtoupper(trim($size));

        return isset(self::LETTERS[$size]) ? 'letter-'.self::LETTERS[$size] : $size;
    }

    /**
     * Scores every size, smallest first. The lowest score fits best.
     *
     * @param  array<string, mixed>  $own
     * @param  array<string, array{value: float, measured: bool, spread: float}>  $body
     * @return Collection<int, array{size: string, score: float, blocked: bool, fit: list<array<string, mixed>>}>
     */
    private function score(Product $product, array $own, string $garmentGroup, string $group, array $body, string $preference): Collection
    {
        $chart = $product->size_chart;
        $settings = $this->settings($product->workspace_id);
        $rules = $settings['rules'][$garmentGroup];
        $isBody = $chart['measured'] === 'body';
        $columns = array_intersect_key($this->columns($chart), $body);
        $stretch = (float) $settings['stretch'][$own['stretch']] / 100;
        $wish = (float) ($settings['rules'][$group]['preference'][$preference] ?? 0);
        // The waist of a shirt or dress hangs like its chest; the waist of trousers sits on the body.
        $waistHangs = isset($columns['chest']) && ! isset($this->columns($chart)['inseam']) && ! $own['elastic_waist'];
        $rows = $this->rows($product);

        $plan = [];
        foreach ($columns as $measurement => $index) {
            $middles = $rows->map(fn (array $row): float => array_sum($this->centimetres($row['values'][$index], $measurement, $chart)) / 2);
            $size = $body[$measurement]['value'];
            $elastic = $measurement === 'waist' && $own['elastic_waist'];
            $ease = match (true) {
                $isBody, $measurement === 'inseam' => 0.0,
                $elastic => $size * ((float) $settings['elastic_waist']['relaxed_percent'] / 100 - 1),
                $measurement === 'waist' && ! $waistHangs => (float) $rules['waist'],
                default => (float) $rules[$measurement === 'hip' ? 'hip' : 'chest'][$own['fit']],
            };
            // A close-fitting stretchy garment is cut smaller, because it opens up when worn.
            if (! $isBody && ! $elastic && $own['fit'] === 'slim' && in_array($measurement, self::KEY, true)) {
                $ease -= $size * $stretch / 2;
            }
            $plan[$measurement] = [
                'index' => $index,
                // Inseams hardly change between sizes, and a lone size has nothing to compare with: judge those in 4 cm.
                'step' => max($measurement === 'inseam' || $middles->count() < 2 ? 4.0 : 1.0, ($middles->last() - $middles->first()) / max(1, $middles->count() - 1)),
                'neutral' => $size + $ease,
                'wish' => match (true) {
                    $measurement === 'inseam' => 0.0,
                    $measurement === 'waist' && ! $waistHangs => $wish / 2,
                    default => $wish,
                },
                'opens' => $stretch + ($elastic ? (float) $settings['elastic_waist']['stretch_percent'] / 100 : 0),
            ];
        }

        return $rows->map(function (array $row) use ($plan, $body, $chart, $own, $isBody): array {
            $total = $weight = 0.0;
            $blocked = false;
            $fit = [];
            foreach ($plan as $measurement => $part) {
                [$low, $high] = $this->centimetres($row['values'][$part['index']], $measurement, $chart);
                // A product that runs small behaves as if every size were a bit smaller than charted.
                $moved = in_array($measurement, self::KEY, true) ? $own['shift'] * $part['step'] : 0;
                [$low, $high] = [$low - $moved, $high - $moved];
                if (! $isBody) {
                    $low = $high = ($low + $high) / 2;
                }
                $off = $this->distance($low, $high, $part['neutral'] + $part['wish']) / $part['step'];
                $total += self::WEIGHTS[$measurement] * ($off < 0 ? (self::TIGHT_FACTOR * $off) ** 2 : $off ** 2);
                $weight += self::WEIGHTS[$measurement];
                $value = $body[$measurement]['value'];
                $blocked = $blocked || (! $isBody && $measurement !== 'inseam' && $high * (1 + $part['opens']) < $value);
                $neutral = $this->distance($low, $high, $part['neutral']) / $part['step'];
                $fit[] = [
                    'measurement' => $measurement,
                    'off' => $neutral,
                    'feel' => match (true) {
                        $neutral < -0.5 => $measurement === 'inseam' ? 'short' : 'snug',
                        $neutral > 0.5 => $measurement === 'inseam' ? 'long' : 'roomy',
                        default => 'good',
                    },
                    'body' => $value,
                    'measured' => $body[$measurement]['measured'],
                    'doubt' => $body[$measurement]['spread'] / $part['step'],
                ];
            }

            return ['size' => $row['size'], 'score' => $total / $weight, 'blocked' => $blocked, 'fit' => $fit];
        });
    }

    /** How far a size is from what is wanted: negative is too small. */
    private function distance(float $low, float $high, float $target): float
    {
        return match (true) {
            $high < $target => $high - $target,
            $low > $target => $low - $target,
            default => 0.0,
        };
    }

    /**
     * The customer's own measurements, and an estimate for the rest when height and weight allow one.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, array{value: float, measured: bool, spread: float}>
     */
    private function body(string $group, array $input): array
    {
        $table = config('smart_fit.body.'.$group);
        $height = (float) ($input['height'] ?? 0);
        $weight = (float) ($input['weight'] ?? 0);
        $offsets = config('smart_fit.body_types.'.($input['body_type'] ?? 'regular'), []);
        // Far from any usual build the averages say nothing, so the customer is asked to measure instead.
        $usual = $table['weight'] * ($height / $table['height']) ** $table['growth'];
        $reliable = $height >= $table['heights'][0] && $height <= $table['heights'][1] && $weight >= $usual * 0.6 && $weight <= $usual * 1.8;

        $body = [];
        foreach ($table['measurements'] as $measurement => $average) {
            if (! empty($input[$measurement])) {
                $body[$measurement] = ['value' => (float) $input[$measurement], 'measured' => true, 'spread' => 0.0];
            } elseif ($reliable) {
                $body[$measurement] = [
                    'value' => $average['average'] + $average['per_kg'] * ($weight - $table['weight']) + $average['per_cm'] * ($height - $table['height'])
                        + ($offsets[$measurement] ?? 0) * ($group === 'children' ? 0.6 : 1),
                    'measured' => false,
                    'spread' => (float) $average['spread'],
                ];
            }
        }

        return $body;
    }

    /**
     * Which chart column holds which measurement.
     *
     * @param  array<string, mixed>  $chart
     * @return array<string, int>
     */
    private function columns(array $chart): array
    {
        $found = [];
        foreach (array_values($chart['columns'] ?? []) as $index => $name) {
            foreach (self::COLUMNS as $measurement => $pattern) {
                if (! isset($found[$measurement]) && preg_match($pattern, (string) $name)) {
                    $found[$measurement] = $index;

                    break;
                }
            }
        }

        return $found;
    }

    /**
     * Chart rows of sizes the product still has, smallest first.
     *
     * @return Collection<int, array{size: string, values: list<string>}>
     */
    private function rows(Product $product): Collection
    {
        $sizes = $this->sizes($product);

        return collect($product->size_chart['rows'] ?? [])
            ->filter(fn (array $row): bool => $sizes === [] || in_array($row['size'], $sizes, true))
            ->sortBy(fn (array $row): int => $sizes === [] ? 0 : (int) array_search($row['size'], $sizes, true))
            ->values();
    }

    /**
     * The product's sizes, smallest first: letters and plain numbers by their value, others as the owner ordered them.
     *
     * @return list<string>
     */
    private function sizes(Product $product): array
    {
        $product->loadMissing('options.values');
        $sizes = collect($product->options->firstWhere('code', 'size')?->values->pluck('value')->all() ?? []);
        $rank = match (true) {
            $sizes->every(fn (string $s): bool => isset(self::LETTERS[strtoupper(trim($s))])) => fn (string $s): int => self::LETTERS[strtoupper(trim($s))],
            $sizes->every(fn (string $s): bool => is_numeric(trim($s))) => fn (string $s): float => (float) trim($s),
            default => null,
        };

        return ($rank ? $sizes->sortBy($rank) : $sizes)->values()->all();
    }

    /**
     * A chart cell such as "40", "38-40" or "20 1/2" as a low and a high value in cm, all the way round.
     *
     * @param  array<string, mixed>  $chart
     * @return array{0: float, 1: float}|null
     */
    private function centimetres(mixed $cell, string $measurement, array $chart): ?array
    {
        $cell = strtr(trim((string) $cell), ['½' => ' 1/2', '¼' => ' 1/4', '¾' => ' 3/4', ',' => '.', '–' => '-']);
        if (! preg_match_all('#(\d+(?:\.\d+)?)(?:\s+(\d)/([1-9]))?#', $cell, $matches, PREG_SET_ORDER)) {
            return null;
        }
        $numbers = array_map(fn (array $m): float => (float) $m[1] + (isset($m[3]) ? $m[2] / $m[3] : 0), array_slice($matches, 0, 2));
        $factor = (($chart['unit'] ?? 'cm') === 'inch' ? self::INCH : 1)
            * (($chart['measured'] ?? null) === 'flat' && in_array($measurement, self::KEY, true) ? 2 : 1);

        return [min($numbers) * $factor, max($numbers) * $factor];
    }

    /**
     * Whether each size can be bought in any color.
     *
     * @return array<string, bool>
     */
    private function stock(Product $product): array
    {
        $variants = $product->variants->where('status', 'active');
        $reserved = ProductVariant::reservedQuantities($variants->pluck('id'));

        return $variants->groupBy('size')
            ->map(fn (Collection $group): bool => $group->contains(fn (ProductVariant $v): bool => $v->availableQuantity($reserved[$v->id] ?? 0) > 0))
            ->all();
    }
}
