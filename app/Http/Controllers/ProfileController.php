<?php

namespace App\Http\Controllers;

use App\Http\Requests\Profile\UpdateAvatarRequest;
use App\Http\Requests\Profile\UpdateProfileRequest;
use App\Http\Resources\UserPrivateResource;
use App\Services\AvatarService;
use Illuminate\Http\JsonResponse;

/**
 * The logged-in user's own profile (backend plan §1.6, BE-1.6). All routes behind `user.jwt`.
 */
class ProfileController extends Controller
{
    /** GET /profile */
    public function show(): JsonResponse
    {
        return response()->json(new UserPrivateResource(auth()->user()->load('avatar')));
    }

    /** PUT /profile (old alias: PUT /profile/update). Partial update, see UpdateProfileRequest. */
    public function update(UpdateProfileRequest $request): JsonResponse
    {
        $user = auth()->user();
        $data = $request->validated();

        // The NID only arrives when the user has none yet; it is stored encrypted (BE-1.2).
        if (isset($data['nid'])) {
            $user->setNid($data['nid']);
            unset($data['nid']);
        }

        // Every other validated field is fillable on User. The observer updates profile_completed_at.
        $user->fill($data)->save();

        return response()->json([
            'message' => 'Profile updated successfully',
            'user' => new UserPrivateResource($user->load('avatar')),
        ]);
    }

    /** GET /profile/completion */
    public function completion(): JsonResponse
    {
        $missing = auth()->user()->missingProfileFields();

        return response()->json([
            'complete' => $missing === [],
            'missing' => $missing,
        ]);
    }

    /** POST /profile/avatar (multipart `avatar`): upload, replacing the current one. */
    public function updateAvatar(UpdateAvatarRequest $request, AvatarService $avatars): JsonResponse
    {
        $user = $avatars->replace(auth()->user(), $request->file('avatar'));

        return response()->json([
            'message' => 'Avatar updated',
            'user' => new UserPrivateResource($user),
        ]);
    }

    /** DELETE /profile/avatar */
    public function destroyAvatar(AvatarService $avatars): JsonResponse
    {
        $user = $avatars->remove(auth()->user());

        return response()->json([
            'message' => 'Avatar removed',
            'user' => new UserPrivateResource($user),
        ]);
    }
}
