<?php

namespace App\Modules\Contacts\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ContactPreference extends Model
{
    protected $fillable = ['contact_id', 'email', 'whatsapp', 'app', 'source', 'changed_by'];

    protected function casts(): array
    {
        return ['email' => 'boolean', 'whatsapp' => 'boolean', 'app' => 'boolean'];
    }

    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class);
    }
}
