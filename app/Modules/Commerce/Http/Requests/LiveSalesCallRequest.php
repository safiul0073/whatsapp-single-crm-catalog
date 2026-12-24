<?php

namespace App\Modules\Commerce\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class LiveSalesCallRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('commerce.live-sales.manage') ?? false;
    }

    /**
     * Media for a new call, or one WebRTC signal (SDP or ICE candidate) for a connected call.
     *
     * @return array<string, array<int, string>>
     */
    public static function signalRules(): array
    {
        return [
            'media' => ['nullable', 'in:audio,video'],
            'type' => ['nullable', 'in:offer,answer,candidate'],
            'after' => ['nullable', 'integer', 'min:0'],
            'payload' => ['nullable', 'array'],
            'payload.type' => ['nullable', 'in:offer,answer'],
            'payload.sdp' => ['nullable', 'string', 'max:20000'],
            'payload.candidate' => ['nullable', 'string', 'max:2000'],
            'payload.sdpMid' => ['nullable', 'string', 'max:100'],
            'payload.sdpMLineIndex' => ['nullable', 'integer', 'min:0', 'max:64'],
            'payload.usernameFragment' => ['nullable', 'string', 'max:256'],
        ];
    }

    /**
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        return self::signalRules();
    }
}
