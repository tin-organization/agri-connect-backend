<?php

namespace App\Http\Requests\Produce;

use App\Http\Requests\UpdateListingImagesRequest;
use App\Models\Produce;

/** POST /produces/{produce}/images. Rules: UpdateListingImagesRequest. */
class UpdateProduceImagesRequest extends UpdateListingImagesRequest
{
    public function listing(): Produce
    {
        return $this->route('produce');
    }
}
