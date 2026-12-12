<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Keeps the existing Equipment response fields, but replaces the nested user with
 * the public user shape so no private user data leaks.
 */
class EquipmentResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return array_merge(parent::toArray($request), [
            'user' => new UserPublicResource($this->whenLoaded('user')),
        ]);
    }
}
