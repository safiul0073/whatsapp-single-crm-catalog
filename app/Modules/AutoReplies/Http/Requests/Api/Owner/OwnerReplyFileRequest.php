<?php

namespace App\Modules\AutoReplies\Http\Requests\Api\Owner;

use Illuminate\Foundation\Http\FormRequest;

class OwnerReplyFileRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /** @return array<string, array<int, string>> */
    public function rules(): array
    {
        return ['file' => ['required', 'file', 'mimes:jpg,jpeg,png,webp,mp4,mp3,ogg,m4a,pdf', 'max:16384']];
    }
}
