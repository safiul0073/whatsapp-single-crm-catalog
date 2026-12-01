<?php

namespace App\Modules\Manufacturing\Models;

use Illuminate\Database\Eloquent\Model;

class CostingLine extends Model
{
    public const CATEGORIES = ['fabric', 'trims', 'print', 'embroidery', 'making', 'wash', 'packaging', 'freight', 'overhead', 'other'];

    public const BASES = ['per_piece', 'per_order'];

    protected $table = 'mfg_costing_lines';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['qty' => 'decimal:3'];
    }
}
