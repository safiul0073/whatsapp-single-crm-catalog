<?php

namespace App\Modules\AuthApi\Http\Resources\Api\Owner;

use App\Modules\AuthApi\Http\Resources\Api\V1\Auth\AuthenticatedUserResource;
use Illuminate\Http\Request;

class OwnerUserResource extends AuthenticatedUserResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [...parent::toArray($request), 'avatar_url' => avatar_url($this->avatar)];
    }
}
