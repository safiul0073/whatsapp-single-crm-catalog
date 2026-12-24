<?php

namespace App\Modules\Commerce\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A delivery country whose customers get their own prices. */
class PriceCountry extends Model
{
    protected $table = 'commerce_price_countries';

    protected $fillable = ['workspace_id', 'country_code', 'retail_percent', 'wholesale_percent'];

    protected function casts(): array
    {
        return ['retail_percent' => 'decimal:2', 'wholesale_percent' => 'decimal:2'];
    }

    public function productPrices(): HasMany
    {
        return $this->hasMany(ProductCountryPrice::class);
    }
}
