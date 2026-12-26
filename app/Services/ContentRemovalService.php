<?php

namespace App\Services;

use App\Models\Blog;
use App\Models\Equipment;
use App\Models\Produce;
use CloudinaryLabs\CloudinaryLaravel\Facades\Cloudinary;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Shared content removal (BE-9.4, backend plan §3.15, decision AD4): used by the report
 * `remove_content` decision and by direct admin deletion.
 *
 * Deletes the produce / equipment / blog row. For a blog post the Cloudinary image public id
 * is returned so the caller destroys it after the transaction commits, best-effort (failure is
 * logged, never thrown). Listing photos stay on Cloudinary (K2: no public ids are stored).
 * Wiping a reported message stays in the report flow (MessageService::removeContent).
 */
class ContentRemovalService
{
    /**
     * Delete a listing or blog row inside the caller's transaction.
     * Returns the blog image public id to destroy after commit (null for listings or missing rows).
     *
     * @param  string  $type  produce|equipment|blog (ReportTarget values)
     */
    public function remove(string $type, int $id): ?string
    {
        if ($type === 'produce') {
            Produce::query()->find($id)?->delete();

            return null;
        }

        if ($type === 'equipment') {
            Equipment::query()->find($id)?->delete();

            return null;
        }

        if ($type === 'blog') {
            $blog = Blog::query()->find($id);

            if (! $blog) {
                return null;
            }

            $publicId = $blog->public_id;
            $blog->delete();

            return $publicId;
        }

        return null;
    }

    /**
     * Best-effort Cloudinary destroy after the row deletion has committed (never throws).
     *
     * @param  array<string, mixed>  $context  logged with a failure (e.g. report_id / admin_id)
     */
    public function destroyBlogImage(?string $publicId, array $context = []): void
    {
        if ($publicId === null) {
            return;
        }

        try {
            Cloudinary::destroy($publicId);
        } catch (Throwable $e) {
            Log::warning('Could not delete a removed blog image from Cloudinary', array_merge($context, [
                'error' => $e->getMessage(),
            ]));
        }
    }
}
