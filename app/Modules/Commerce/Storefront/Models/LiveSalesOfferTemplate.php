<?php

namespace App\Modules\Commerce\Storefront\Models;

use Illuminate\Database\Eloquent\Model;

/** A saved message for discount offers. The team shares it; the price and time are filled in when an offer is sent. */
class LiveSalesOfferTemplate extends Model
{
    protected $table = 'commerce_live_sales_offer_templates';

    protected $guarded = ['id'];
}
