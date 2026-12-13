<?php

namespace App\Http\Controllers\Concerns;

use App\Http\Requests\UpdateListingImagesRequest;
use CloudinaryLabs\CloudinaryLaravel\Facades\Cloudinary;

/**
 * Sets a listing's photos (BE-2.4): keep the request's `image_urls` (in order) and append
 * the uploaded `images`. The request has already checked the 1..max total and that the kept
 * URLs are the listing's own; the controller checks ownership.
 * Removed photos stay on Cloudinary (listings don't store public_ids; known issue).
 */
trait UpdatesListingImages
{
    protected function replaceListingImages(UpdateListingImagesRequest $request, string $folder): void
    {
        $uploaded = [];
        foreach ($request->file('images', []) as $image) {
            $uploaded[] = Cloudinary::upload($image->getRealPath(), ['folder' => $folder])->getSecurePath();
        }

        $request->listing()->update(['image_urls' => [...$request->keptUrls(), ...$uploaded]]);
    }
}
