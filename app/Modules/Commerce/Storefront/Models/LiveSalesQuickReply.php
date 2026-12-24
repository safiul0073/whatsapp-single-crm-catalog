<?php

namespace App\Modules\Commerce\Storefront\Models;

use Illuminate\Database\Eloquent\Model;

/** A saved answer the whole team can put into a Live Chat message. */
class LiveSalesQuickReply extends Model
{
    protected $table = 'commerce_live_sales_quick_replies';

    protected $guarded = ['id'];
}
