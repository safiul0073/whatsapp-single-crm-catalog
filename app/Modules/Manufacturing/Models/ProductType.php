<?php

namespace App\Modules\Manufacturing\Models;

use Illuminate\Database\Eloquent\Model;

class ProductType extends Model
{
    protected $table = 'mfg_product_types';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'fabrics' => 'array',
            'gsm_options' => 'array',
            'active' => 'boolean',
        ];
    }
}
