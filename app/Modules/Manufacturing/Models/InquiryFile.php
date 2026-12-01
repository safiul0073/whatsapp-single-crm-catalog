<?php

namespace App\Modules\Manufacturing\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class InquiryFile extends Model
{
    public const KINDS = ['design', 'logo', 'reference', 'tech_pack'];

    protected $table = 'mfg_inquiry_files';

    protected $guarded = ['id'];

    public function inquiry(): BelongsTo
    {
        return $this->belongsTo(Inquiry::class);
    }
}
