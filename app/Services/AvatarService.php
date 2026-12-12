<?php

namespace App\Services;

use App\Models\Media;
use App\Models\User;
use CloudinaryLabs\CloudinaryLaravel\Facades\Cloudinary;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Avatars (backend plan §1.2a, decisions AV1–AV5, Q10, Q11).
 *
 * The file lives on Cloudinary, cropped to a square on upload; a `media` row (owner = the user)
 * holds its URL and public_id; `users.avatar_media_id` points at the current one.
 */
class AvatarService
{
    /**
     * Upload a new avatar and make it the user's current one, then delete the old one.
     * If saving to the DB fails, the new upload is deleted again and the old avatar stays.
     */
    public function replace(User $user, UploadedFile $file): User
    {
        $settings = config('profile.avatar');

        $uploaded = Cloudinary::upload($file->getRealPath(), [
            'folder' => $settings['folder'],
            'resource_type' => 'image',
            // Incoming transformation: only the cropped square is stored (Q11).
            'transformation' => [
                'width' => $settings['size'],
                'height' => $settings['size'],
                'crop' => 'fill',
                'gravity' => 'face',
            ],
        ]);

        $response = $uploaded->getResponse();
        $publicId = $uploaded->getPublicId();
        $old = $user->avatar;

        try {
            DB::transaction(function () use ($user, $file, $response, $publicId) {
                $media = Media::create([
                    'medially_type' => $user->getMorphClass(),
                    'medially_id' => $user->id,
                    'file_url' => $response['secure_url'],
                    'file_name' => $file->getClientOriginalName(),
                    'file_type' => isset($response['format']) ? 'image/'.$response['format'] : $file->getMimeType(),
                    'size' => $response['bytes'] ?? $file->getSize(),
                    'public_id' => $publicId,
                ]);

                $user->avatar_media_id = $media->id;
                $user->save();
            });
        } catch (Throwable $e) {
            $this->deleteFromCloudinary($publicId);

            throw $e;
        }

        // Only after the new avatar is safely linked (decision AV2)
        if ($old) {
            $this->deleteMedia($old);
        }

        return $user->load('avatar');
    }

    /** Remove the user's avatar (Q10): the default picture shows again. */
    public function remove(User $user): User
    {
        $old = $user->avatar;

        if ($old) {
            $user->avatar_media_id = null;
            $user->save();

            $this->deleteMedia($old);
        }

        return $user->setRelation('avatar', null);
    }

    /** Delete the Cloudinary file, then the media row. A Cloudinary failure is logged, not fatal. */
    private function deleteMedia(Media $media): void
    {
        $this->deleteFromCloudinary($media->public_id);
        $media->delete();
    }

    private function deleteFromCloudinary(?string $publicId): void
    {
        if (! $publicId) {
            return;
        }

        try {
            Cloudinary::destroy($publicId);
        } catch (Throwable $e) {
            Log::warning('Could not delete an avatar from Cloudinary', ['public_id' => $publicId, 'error' => $e->getMessage()]);
        }
    }
}
