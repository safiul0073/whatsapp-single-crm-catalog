<?php

namespace App\Modules\Commerce\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Exact prices of one product in one country; an empty price follows the country's percentage. */
class ProductCountryPrice extends Model
{
    protected $table = 'commerce_product_country_prices';

    protected $fillable = ['price_country_id', 'product_id', 'single_piece_price', 'wholesale_price', 'pack_prices'];

    protected function casts(): array
    {
        return [
            'single_piece_price' => 'decimal:4',
            'wholesale_price' => 'decimal:4',
            'pack_prices' => 'array',
        ];
    }

    public function priceCountry(): BelongsTo
    {
        return $this->belongsTo(PriceCountry::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
