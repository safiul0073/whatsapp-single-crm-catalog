<?php

use App\Modules\Commerce\Models\Category;
use App\Modules\Commerce\Models\Product;
use App\Modules\Commerce\Models\ProductVariant;
use App\Modules\Commerce\Services\StoreFeatures;
use App\Modules\Commerce\Storefront\Models\Customer;
use App\Modules\Commerce\Storefront\Models\ProductReview;
use App\Modules\Commerce\Storefront\Services\SmartFitFeedbackService;
use App\Modules\Commerce\Storefront\Services\SmartFitService;
use App\Modules\Contacts\Models\Contact;
use App\Modules\Workspaces\Models\Workspace;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\StorefrontDatabase;

beforeEach(function (): void {
    config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:', 'cache.default' => 'array']);
    DB::purge('sqlite');
    StorefrontDatabase::migrate();
    Queue::fake();
    StoreFeatures::flush();
    $this->store = Workspace::query()->create(['name' => 'One', 'slug' => 'one', 'status' => 'active']);
    $this->fit = app(SmartFitService::class);
});

afterEach(function (): void {
    DB::disconnect('sqlite');
});

/** The chart of the FashionFiest tracksuit, in inches, all the way round. */
const TRACKSUIT = ['S' => [40, 26, 28, 29], 'M' => [42, 27, 30, 30], 'L' => [44, 28, 32, 31], 'XL' => [46, 29, 34, 32], '2XL' => [48, 30, 36, 32], '3XL' => [50, 31, 38, 33]];

const TRACKSUIT_COLUMNS = ['Chest', 'Body length', 'Waist (relaxed)', 'Inseam'];

/**
 * @param  array<string, list<mixed>>  $rows
 * @param  list<string>  $columns
 */
function fitProduct(array $rows = TRACKSUIT, array $columns = TRACKSUIT_COLUMNS, array $chart = [], array $smartFit = []): Product
{
    $n = Product::query()->count() + 1;
    $store = test()->store->id;
    $product = Product::query()->create([
        'workspace_id' => $store, 'name' => 'Set '.$n, 'slug' => 'set-'.$n, 'sku' => 'set-'.$n, 'status' => 'active', 'visibility' => 'published', 'selling_mode' => 'both', 'single_piece_price' => 20,
        'size_chart' => ['unit' => 'inch', 'measured' => 'round', 'columns' => $columns, 'rows' => collect($rows)->map(fn (array $v, string|int $size): array => ['size' => (string) $size, 'values' => array_map(strval(...), $v)])->values()->all(), ...$chart],
        'smart_fit' => ['enabled' => true, 'group' => 'men', 'fit' => 'regular', 'stretch' => 'none', 'elastic_waist' => true, ...$smartFit],
    ]);
    $option = $product->options()->create(['workspace_id' => $store, 'name' => 'Size', 'code' => 'size']);
    foreach (array_keys($rows) as $i => $size) {
        $option->values()->create(['workspace_id' => $store, 'value' => (string) $size, 'code' => strtolower((string) $size), 'sort_order' => $i]);
        ProductVariant::query()->create(['workspace_id' => $store, 'product_id' => $product->id, 'sku' => "set-$n-$size", 'meta_retailer_id' => "set-$n-$size", 'size' => (string) $size, 'price' => 20, 'stock_quantity' => 9, 'status' => 'active']);
    }

    return $product->fresh();
}

/** 5 ft 10 in and 176 lb. */
function fitBody(array $with = []): array
{
    return ['height' => 177.8, 'weight' => 79.8, 'body_type' => 'regular', 'preference' => 'regular', ...$with];
}

it('suggests L of the tracksuit for 5 ft 10 in and 176 lb', function (): void {
    $answer = $this->fit->recommend(fitProduct(), fitBody());

    expect($answer['status'])->toBe('recommended')->and($answer['size'])->toBe('L')
        ->and($answer['confidence'])->not->toBe('high')
        ->and($answer['improve'])->toBe(['chest', 'waist'])
        ->and($answer['adjusted'])->toBeFalse()
        ->and($answer['sizes'][0]['in_stock'])->toBeTrue()
        ->and(collect($answer['sizes'][0]['fit'])->pluck('measurement')->all())->toBe(['chest', 'waist', 'inseam']);
});

it('never suggests a smaller size for a looser fit, more weight or a broader chest', function (): void {
    $product = fitProduct();
    $order = array_keys(TRACKSUIT);
    $rank = fn (array $input): int => array_search($this->fit->recommend($product, $input)['size'] ?? '3XL', $order, true);

    foreach (range(60, 100, 4) as $weight) {
        $sizes = array_map(fn (string $wish): int => $rank(fitBody(['weight' => $weight, 'preference' => $wish])), ['slim', 'regular', 'loose']);
        expect($sizes[0])->toBeLessThanOrEqual($sizes[1])->and($sizes[1])->toBeLessThanOrEqual($sizes[2]);
        expect($rank(fitBody(['weight' => $weight])))->toBeLessThanOrEqual($rank(fitBody(['weight' => $weight + 4])));
    }
    expect($rank(fitBody(['chest' => 96])))->toBeLessThan($rank(fitBody(['chest' => 110])));
});

it('does not let a barely changing inseam decide the size', function (): void {
    $answer = $this->fit->recommend(fitProduct(
        ['S' => [96, 78, 80], 'M' => [104, 86, 81], 'L' => [112, 94, 81], 'XL' => [120, 102, 82], '2XL' => [128, 110, 82]],
        ['Chest', 'Waist', 'Inseam'], ['unit' => 'cm'], ['elastic_waist' => false],
    ), fitBody(['chest' => 102, 'waist' => 92, 'inseam' => 74]));

    expect($answer['size'])->toBe('L')->and(collect($answer['sizes'][0]['fit'])->pluck('feel', 'measurement')->all())->toBe(['chest' => 'good', 'waist' => 'good', 'inseam' => 'long']);
    $near = $this->fit->recommend(fitProduct(['M' => [104, 81], 'L' => [112, 81]], ['Chest', 'Inseam'], ['unit' => 'cm']), fitBody(['chest' => 102, 'inseam' => 80]));
    expect(collect($near['sizes'][0]['fit'])->pluck('feel', 'measurement')->get('inseam'))->toBe('good');
});

it('gives the same answer for flat and round, and for inches and centimetres', function (): void {
    $round = fitProduct();
    $flat = fitProduct(array_map(fn (array $v): array => [$v[0] / 2, $v[1], $v[2] / 2, $v[3]], TRACKSUIT), ['Pit to pit', 'Body length', 'Waist', 'Inseam'], ['measured' => 'flat']);
    $metric = fitProduct(array_map(fn (array $v): array => array_map(fn (int $x): float => $x * 2.54, $v), TRACKSUIT), chart: ['unit' => 'cm']);

    foreach ([60, 75, 90, 105] as $weight) {
        $expected = $this->fit->recommend($round, fitBody(['weight' => $weight]));
        expect($this->fit->recommend($flat, fitBody(['weight' => $weight])))->toEqual($expected)
            ->and($this->fit->recommend($metric, fitBody(['weight' => $weight])))->toEqual($expected);
    }
});

it('trusts a tape measure over the estimate and is surer of it', function (): void {
    $product = fitProduct(['S' => [96], 'M' => [102], 'L' => [108], 'XL' => [114]], ['Chest'], ['unit' => 'cm'], ['elastic_waist' => false]);

    expect($this->fit->recommend($product, ['chest' => 98]))->toMatchArray(['status' => 'recommended', 'size' => 'L', 'confidence' => 'high', 'improve' => []])
        ->and($this->fit->recommend($product, fitBody(['chest' => 86]))['size'])->toBe('S');
});

it('asks for what it needs instead of guessing', function (): void {
    $product = fitProduct();
    expect($this->fit->recommend($product, []))->toBe(['status' => 'needs_more', 'fields' => ['height', 'weight']])
        ->and($this->fit->recommend($product, ['height' => 178]))->toBe(['status' => 'needs_more', 'fields' => ['weight']])
        // Far outside a usual build, the averages say nothing.
        ->and($this->fit->recommend($product, fitBody(['height' => 150, 'weight' => 160])))->toBe(['status' => 'needs_more', 'fields' => ['chest', 'waist']])
        ->and($this->fit->recommend($product, fitBody(['height' => 150, 'weight' => 160, 'chest' => 104])))->toBe(['status' => 'needs_more', 'fields' => ['waist']]);
});

it('offers both sizes when someone is between them, unless their usual size decides', function (): void {
    $product = fitProduct(['S' => [96], 'M' => [102], 'L' => [108], 'XL' => [114]], ['Chest'], ['unit' => 'cm']);
    $body = ['chest' => 94.4];
    $answer = $this->fit->recommend($product, $body);

    expect($answer['status'])->toBe('between')->and(array_column($answer['sizes'], 'size'))->toBe(['M', 'L'])->and($answer['confidence'])->toBe('medium')
        ->and($this->fit->recommend($product, [...$body, 'usual_size' => 'L']))->toMatchArray(['status' => 'recommended', 'size' => 'L'])
        ->and($this->fit->recommend($product, [...$body, 'usual_size' => 'M']))->toMatchArray(['status' => 'recommended', 'size' => 'M'])
        // A usual size far from the measurements changes nothing.
        ->and($this->fit->recommend($product, [...$body, 'usual_size' => 'XL'])['status'])->toBe('between');
});

it('says so when no size is likely to fit', function (): void {
    $product = fitProduct();
    expect($this->fit->recommend($product, ['chest' => 145, 'waist' => 140]))->toBe(['status' => 'no_size', 'reason' => 'too_small'])
        ->and($this->fit->recommend($product, ['chest' => 70, 'waist' => 55]))->toBe(['status' => 'no_size', 'reason' => 'too_large']);
});

it('never suggests a size the body cannot get into', function (): void {
    $stiff = fitProduct(['S' => [90], 'M' => [96], 'L' => [102]], ['Chest'], ['unit' => 'cm'], ['fit' => 'slim']);
    $stretchy = fitProduct(['S' => [90], 'M' => [96], 'L' => [102]], ['Chest'], ['unit' => 'cm'], ['fit' => 'slim', 'stretch' => 'high']);

    expect($this->fit->recommend($stiff, ['chest' => 97])['size'])->toBe('L')
        ->and($this->fit->recommend($stretchy, ['chest' => 97])['size'])->toBe('S');
});

it('sizes women and children with their own averages', function (): void {
    $dress = fitProduct(['S' => ['84-88', '66-70', '92-96'], 'M' => ['89-94', '71-76', '97-102'], 'L' => ['95-101', '77-83', '103-109']], ['Bust', 'Waist', 'Hips'], ['unit' => 'cm', 'measured' => 'body'], ['group' => 'women', 'elastic_waist' => false]);
    $kids = fitProduct(['6' => [72, 54], '8' => [77, 60], '10' => [83, 66], '12' => [89, 72]], ['Chest', 'Inseam'], ['unit' => 'cm'], ['group' => 'children']);

    expect($this->fit->recommend($dress, ['height' => 163, 'weight' => 62])['size'])->toBe('M')
        ->and($this->fit->recommend($dress, ['chest' => 98, 'waist' => 80, 'hip' => 106]))->toMatchArray(['size' => 'L', 'confidence' => 'high'])
        ->and($this->fit->recommend($kids, ['height' => 128, 'weight' => 26])['size'])->toBe('6')
        ->and($this->fit->recommend($kids, ['height' => 146, 'weight' => 38])['size'])->toBe('10')
        // An adult's build on a child's product is not guessed at.
        ->and($this->fit->recommend($kids, ['height' => 178, 'weight' => 80])['status'])->toBe('needs_more');
});

it('moves up when a product runs small and marks out-of-stock sizes', function (): void {
    $product = fitProduct(smartFit: ['shift' => 1]);
    $answer = $this->fit->recommend($product, fitBody());
    expect($answer['size'])->toBe('XL')->and($answer['adjusted'])->toBeTrue();

    $product->variants()->where('size', 'XL')->update(['stock_quantity' => 0]);
    expect($this->fit->recommend($product->fresh(), fitBody())['sizes'][0])->toMatchArray(['size' => 'XL', 'in_stock' => false]);
});

it('rejects charts that cannot be trusted', function (array $rows, array $columns, array $chart, array $smartFit, array $codes): void {
    $product = fitProduct($rows, $columns, $chart, $smartFit);

    expect(array_values(array_unique(array_column($this->fit->issues($product), 'code'))))->toBe($codes)
        ->and($this->fit->ready($product))->toBeFalse();
    foreach ($this->fit->issues($product) as $issue) {
        expect($this->fit->issueText($issue))->not->toMatch('/:(size|column)/');
    }
})->with([
    'not said how it was measured' => [TRACKSUIT, TRACKSUIT_COLUMNS, ['measured' => null], [], ['not_measured']],
    'not said who it is for' => [TRACKSUIT, TRACKSUIT_COLUMNS, [], ['group' => null], ['no_group']],
    'only a length' => [['S' => [60], 'M' => [62]], ['Body length'], [], [], ['no_key_column']],
    'one size' => [['M' => [42]], ['Chest'], [], [], ['few_sizes']],
    'an empty cell' => [['S' => [40], 'M' => ['']], ['Chest'], [], [], ['missing_value']],
    'words' => [['S' => [40], 'M' => ['n/a']], ['Chest'], [], [], ['missing_value']],
    'wrong unit' => [['S' => [100], 'M' => [106]], ['Chest'], [], [], ['odd_value']],
    'flat width saved as round' => [['S' => [15], 'M' => [15.5]], ['Chest'], [], [], ['odd_value']],
    'shrinking sizes' => [['S' => [44], 'M' => [42]], ['Chest'], [], [], ['smaller_than_previous']],
]);

it('is ready only with a chart, when switched on for the product and the store', function (): void {
    $product = fitProduct();
    expect($this->fit->ready($product))->toBeTrue()
        ->and($this->fit->ready(fitProduct(smartFit: ['enabled' => false])))->toBeFalse();

    $product->options()->first()->values()->create(['workspace_id' => $this->store->id, 'value' => '4XL', 'code' => '4xl', 'sort_order' => 9]);
    expect($this->fit->issues($product->fresh()))->toBe([['code' => 'missing_size', 'size' => '4XL']]);

    $this->fit->saveSettings($this->store->id, ['enabled' => false]);
    expect($this->fit->ready(fitProduct()))->toBeFalse()
        ->and($this->fit->issues(new Product(['size_chart' => null])))->toBe([['code' => 'missing_chart']]);
});

it('uses the store rules and can go back to the defaults', function (): void {
    $product = fitProduct();
    $rules = $this->fit->settings($this->store->id)['rules'];
    $rules['men']['chest']['regular'] = 20;
    $this->fit->saveSettings($this->store->id, ['rules' => $rules]);
    expect($this->fit->recommend($product, fitBody())['size'])->not->toBe('L');

    $this->fit->resetSettings($this->store->id);
    expect($this->fit->recommend($product, fitBody())['size'])->toBe('L')
        ->and($this->fit->settings($this->store->id))->toBe($this->fit->defaults());
});

it('guesses who a product is for', function (string $category, ?string $gender, string $name, string $group): void {
    $parent = Category::query()->create(['workspace_id' => $this->store->id, 'name' => $category, 'slug' => 'c', 'is_active' => true]);
    $child = Category::query()->create(['workspace_id' => $this->store->id, 'name' => 'Hoodies', 'slug' => 'h', 'is_active' => true, 'parent_id' => $parent->id]);
    $product = new Product(['workspace_id' => $this->store->id, 'name' => $name, 'gender' => $gender]);
    $product->category_id = $child->id;

    expect($this->fit->guessGroup($product))->toBe($group);
})->with([
    ["Women's Clothing", 'Unisex (Boys & Girls)', 'Hoodie', 'women'],
    ['Men', null, 'Hoodie', 'men'],
    ['Kids', 'male', 'Hoodie', 'children'],
    ['Clothing', 'male', 'Hoodie', 'men'],
    ['Clothing', 'Unisex (Boys & Girls)', 'Boys tracksuit', 'children'],
    ['Clothing', 'Unisex (Boys & Girls)', 'Tracksuit', 'unisex'],
]);

function fitReviews(Product $product, array $answers, string $status = 'approved'): void
{
    foreach ($answers as $answer => $count) {
        foreach (range(1, $count) as $_) {
            $phone = '+1415'.random_int(1000000, 9999999);
            $contact = Contact::query()->create(['workspace_id' => $product->workspace_id, 'name' => 'Buyer', 'phone' => $phone]);
            $customer = Customer::query()->create(['workspace_id' => $product->workspace_id, 'contact_id' => $contact->id, 'source' => 'website', 'verified_at' => now(), 'verified_phone' => $phone]);
            ProductReview::query()->create(['workspace_id' => $product->workspace_id, 'customer_id' => $customer->id, 'product_id' => $product->id, 'rating' => 4, 'body' => 'ok', 'status' => $status, 'fit_feedback' => $answer, 'fit_size' => 'L', 'fit_feedback_at' => now()]);
        }
    }
}

it('suggests an adjustment from buyers, applies it once and starts counting again', function (): void {
    $service = app(SmartFitFeedbackService::class);
    $product = fitProduct();
    fitReviews($product, ['too_small' => 5, 'true_to_size' => 4]);
    expect($service->page($this->store->id)->first()['suggestion'])->toBeNull()->and($service->apply($product))->toBeFalse();

    fitReviews($product, ['too_small' => 1], 'pending');
    fitReviews($product, ['too_large' => 5], 'rejected');
    $row = $service->page($this->store->id)->first();
    expect($row['total'])->toBe(10)->and($row['counts'])->toBe(['too_small' => 6, 'true_to_size' => 4, 'too_large' => 0])
        ->and($row['sizes'])->toHaveCount(1)
        ->and($row['suggestion'])->toBe(['answer' => 'too_small', 'percent' => 60, 'replies' => 10, 'from' => 0.0, 'to' => 0.5]);

    expect($service->apply($product))->toBeTrue()->and($product->fresh()->smart_fit['shift'])->toEqual(0.5)
        ->and($service->apply($product->fresh()))->toBeFalse();

    $this->travel(1)->days();
    fitReviews($product, ['too_large' => 10]);
    expect($service->page($this->store->id)->first()['suggestion'])->toMatchArray(['answer' => 'too_large', 'percent' => 100, 'to' => 0.0]);
});

it('tells shoppers what most buyers say only when enough approved answers agree', function (): void {
    $service = app(SmartFitFeedbackService::class);
    $product = fitProduct();
    fitReviews($product, ['too_small' => 4]);
    fitReviews($product, ['too_small' => 3], 'pending');
    expect($service->publicVerdict($product))->toBeNull();
    fitReviews($product, ['true_to_size' => 1]);
    expect($service->publicVerdict($product))->toBe('runs_small');
    fitReviews($product, ['true_to_size' => 3]);
    expect($service->publicVerdict($product))->toBeNull();
});

it('asks who wears a unisex product', function (): void {
    $product = fitProduct(smartFit: ['group' => 'unisex']);
    expect($this->fit->recommend($product, fitBody()))->toBe(['status' => 'needs_more', 'fields' => ['group']])
        ->and($this->fit->recommend($product, fitBody(['group' => 'men']))['size'])->toBe('L');
});
