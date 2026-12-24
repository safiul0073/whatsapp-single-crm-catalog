<?php

namespace App\Panels\User\Requests;

use Illuminate\Foundation\Http\FormRequest;

class PushSubscriptionRequest extends FormRequest
{
    /** The browsers' own push services. The server posts to this address, so no other host is taken. */
    public const HOSTS = '/^https:\/\/(fcm\.googleapis\.com|([a-z0-9-]+\.)*(push\.services\.mozilla\.com|push\.apple\.com|notify\.windows\.com))\//i';

    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        $needsKeys = $this->isMethod('post') ? 'required' : 'nullable';

        return [
            'endpoint' => ['required', 'string', 'max:500', 'regex:'.self::HOSTS],
            'keys' => [$needsKeys, 'array'],
            'keys.p256dh' => [$needsKeys, 'string', 'max:200'],
            'keys.auth' => [$needsKeys, 'string', 'max:100'],
            'encoding' => ['nullable', 'in:aes128gcm,aesgcm'],
        ];
    }
}
