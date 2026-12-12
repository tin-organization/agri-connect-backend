<?php

namespace Tests\Feature\Profile;

use App\Models\Media;
use App\Models\User;
use CloudinaryLabs\CloudinaryLaravel\Facades\Cloudinary;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

/** POST/DELETE /api/profile/avatar (BE-1.6.4, plan §1.2a, Q10, Q11). Cloudinary is mocked. */
class AvatarTest extends TestCase
{
    use RefreshDatabase;

    /** Mock Cloudinary once per test: each upload returns the next public id in $publicIds. */
    private function expectUploads(string ...$publicIds): void
    {
        $current = null;

        Cloudinary::shouldReceive('upload')
            ->times(count($publicIds))
            ->withArgs(fn (string $path, array $options) => $options['folder'] === 'avatars'
                && $options['transformation'] === ['width' => 400, 'height' => 400, 'crop' => 'fill', 'gravity' => 'face'])
            ->andReturnUsing(function () use (&$current, &$publicIds) {
                $current = array_shift($publicIds);

                return Cloudinary::getFacadeRoot();
            });
        Cloudinary::shouldReceive('getPublicId')->andReturnUsing(function () use (&$current) {
            return $current;
        });
        Cloudinary::shouldReceive('getResponse')->andReturnUsing(function () use (&$current) {
            return [
                'secure_url' => "https://res.cloudinary.com/test-cloud/image/upload/{$current}.jpg",
                'format' => 'jpg',
                'bytes' => 12345,
            ];
        });
    }

    private function photo(string $name = 'me.png'): UploadedFile
    {
        return UploadedFile::fake()->create($name, 200, 'image/png');
    }

    public function test_uploading_stores_a_media_row_and_links_it(): void
    {
        $user = User::factory()->create();
        $this->expectUploads('avatars/first');

        $this->actingAsJwt($user)->post('/api/profile/avatar', ['avatar' => $this->photo()])
            ->assertOk()
            ->assertJsonPath('user.avatar_url', 'https://res.cloudinary.com/test-cloud/image/upload/avatars/first.jpg');

        $media = Media::sole();
        $this->assertSame($media->id, $user->fresh()->avatar_media_id);
        $this->assertSame('user', $media->medially_type);
        $this->assertSame($user->id, $media->medially_id);
        $this->assertSame('avatars/first', $media->public_id);
        $this->assertSame('image/jpg', $media->file_type);
        $this->assertSame(12345, $media->size);
    }

    public function test_replacing_deletes_the_old_file_and_row(): void
    {
        $user = User::factory()->create();
        $this->expectUploads('avatars/first', 'avatars/second');
        Cloudinary::shouldReceive('destroy')->once()->with('avatars/first');

        $this->actingAsJwt($user)->post('/api/profile/avatar', ['avatar' => $this->photo()])->assertOk();
        $old = Media::sole();

        $this->actingAsJwt($user)->post('/api/profile/avatar', ['avatar' => $this->photo('new.png')])
            ->assertOk()
            ->assertJsonPath('user.avatar_url', 'https://res.cloudinary.com/test-cloud/image/upload/avatars/second.jpg');

        $this->assertModelMissing($old);
        $this->assertSame('avatars/second', Media::sole()->public_id);
    }

    public function test_removing_the_avatar(): void
    {
        $user = User::factory()->create();
        $this->expectUploads('avatars/first');
        Cloudinary::shouldReceive('destroy')->once()->with('avatars/first');

        $this->actingAsJwt($user)->post('/api/profile/avatar', ['avatar' => $this->photo()])->assertOk();

        $this->actingAsJwt($user)->deleteJson('/api/profile/avatar')
            ->assertOk()
            ->assertJsonPath('user.avatar_url', null);

        $this->assertNull($user->fresh()->avatar_media_id);
        $this->assertSame(0, Media::count());
    }

    public function test_invalid_files_are_rejected_before_any_upload(): void
    {
        $user = User::factory()->create();
        Cloudinary::shouldReceive('upload')->never();

        $this->actingAsJwt($user)->post('/api/profile/avatar', ['avatar' => UploadedFile::fake()->create('cv.pdf', 10, 'application/pdf')])
            ->assertUnprocessable()->assertJsonPath('errors.avatar.0', 'The avatar must be an image');

        $this->actingAsJwt($user)->post('/api/profile/avatar', ['avatar' => UploadedFile::fake()->create('big.png', 6000, 'image/png')])
            ->assertUnprocessable()->assertJsonPath('errors.avatar.0', 'The avatar must be no larger than 5 MB');

        $this->actingAsJwt($user)->post('/api/profile/avatar', [])
            ->assertUnprocessable()->assertJsonPath('errors.avatar.0', 'Please choose an image');
    }
}
