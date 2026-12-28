<?php

namespace App\Modules\Commerce\Storefront\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A customer's saved body measurements for Smart Fit. Only the customer sees them.
 */
class CustomerBodyProfile extends Model
{
    protected $table = 'commerce_customer_body_profiles';

    protected $guarded = ['id'];

    protected $hidden = ['measurements'];

    protected function casts(): array
    {
        return ['measurements' => 'encrypted:array', 'consented_at' => 'datetime'];
    }
}
