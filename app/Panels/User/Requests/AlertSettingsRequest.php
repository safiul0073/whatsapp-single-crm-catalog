<?php

namespace App\Panels\User\Requests;

use App\Modules\NotificationTemplates\Services\OwnerAlertService;
use Illuminate\Foundation\Http\FormRequest;

class AlertSettingsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        $rules = ['alerts' => ['nullable', 'array:'.implode(',', array_keys(OwnerAlertService::DEFAULTS))]];
        foreach (array_keys(OwnerAlertService::DEFAULTS) as $type) {
            $rules["alerts.{$type}"] = ['array:'.implode(',', OwnerAlertService::CHANNELS)];
            $rules["alerts.{$type}.*"] = ['boolean'];
        }

        return $rules;
    }
}
