<?php

namespace App\Modules\NotificationTemplates\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * How one team member wants to be told about each kind of store alert.
 */
class AlertPreference extends Model
{
    protected $fillable = ['user_id', 'settings'];

    protected function casts(): array
    {
        return ['settings' => 'array'];
    }
}
