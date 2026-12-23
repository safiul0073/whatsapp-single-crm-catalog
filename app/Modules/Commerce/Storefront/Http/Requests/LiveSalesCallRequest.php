<?php

namespace App\Modules\Commerce\Storefront\Http\Requests;

use App\Modules\Commerce\Http\Requests\LiveSalesCallRequest as AgentCallRequest;
use Illuminate\Foundation\Http\FormRequest;

class LiveSalesCallRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        return ['visitor_key' => ['required', 'uuid'], ...AgentCallRequest::signalRules()];
    }
}
