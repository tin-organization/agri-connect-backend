<?php

namespace App\Http\Requests\Equipment;

use App\Http\Requests\UpdateListingImagesRequest;
use App\Models\Equipment;

/** POST /equipment/{equipment}/images (BE-2.4.4). Rules: UpdateListingImagesRequest. */
class UpdateEquipmentImagesRequest extends UpdateListingImagesRequest
{
    public function listing(): Equipment
    {
        return $this->route('equipment');
    }
}
