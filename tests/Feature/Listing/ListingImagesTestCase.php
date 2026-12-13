<?php

namespace Tests\Feature\Listing;

use App\Models\User;
use CloudinaryLabs\CloudinaryLaravel\Facades\Cloudinary;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

/**
 * POST /{market}/{id}/images: keep some photos, add new ones (BE-2.4, edit mode).
 * The same cases run for each market: ProduceImagesTest, EquipmentImagesTest.
 */
abstract class ListingImagesTestCase extends TestCase
{
    use RefreshDatabase;

    protected const A = 'https://res.cloudinary.com/demo/image/upload/listing/a.jpg';
    protected const B = 'https://res.cloudinary.com/demo/image/upload/listing/b.jpg';

    protected User $owner;

    protected Model $listing;

    /** The URL prefix: `produces` or `equipment`. */
    abstract protected function market(): string;

    /** A listing of this market owned by `$owner`, with photos A and B. */
    abstract protected function makeListing(User $owner): Model;

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = User::factory()->completeProfile()->create();
        $this->listing = $this->makeListing($this->owner);
    }

    /** Cloudinary returns new-1.jpg, new-2.jpg, … for each upload. */
    private function fakeUploads(int $times): void
    {
        $n = 0;
        $current = null;
        Cloudinary::shouldReceive('upload')->times($times)
            ->andReturnUsing(function () use (&$n, &$current) {
                $current = 'https://res.cloudinary.com/demo/image/upload/listing/new-'.(++$n).'.jpg';

                return Cloudinary::getFacadeRoot();
            });
        Cloudinary::shouldReceive('getSecurePath')->andReturnUsing(function () use (&$current) {
            return $current;
        });
    }

    /** A fake image file (the `image()` helper needs GD, which isn't installed locally). */
    private function photo(string $name): UploadedFile
    {
        return UploadedFile::fake()->create($name, 200, str_ends_with($name, '.png') ? 'image/png' : 'image/jpeg');
    }

    private function url(): string
    {
        return "/api/{$this->market()}/{$this->listing->id}/images";
    }

    public function test_the_owner_can_keep_some_photos_and_add_new_ones(): void
    {
        $this->fakeUploads(2);

        $this->actingAsJwt($this->owner)->post($this->url(), [
            'image_urls' => [self::B],
            'images' => [$this->photo('1.jpg'), $this->photo('2.png')],
        ])->assertOk()
            ->assertJsonPath('data.image_urls', [
                self::B,
                'https://res.cloudinary.com/demo/image/upload/listing/new-1.jpg',
                'https://res.cloudinary.com/demo/image/upload/listing/new-2.jpg',
            ])
            ->assertJsonPath('data.is_owner', true);
    }

    public function test_removing_only_needs_no_upload(): void
    {
        Cloudinary::shouldReceive('upload')->never();

        $this->actingAsJwt($this->owner)->post($this->url(), ['image_urls' => [self::B]])
            ->assertOk()
            ->assertJsonPath('data.image_urls', [self::B]);
    }

    public function test_all_old_photos_can_be_replaced_by_new_ones(): void
    {
        $this->fakeUploads(1);

        $this->actingAsJwt($this->owner)->post($this->url(), [
            'image_urls' => '',
            'images' => [$this->photo('1.jpg')],
        ])->assertOk()
            ->assertJsonPath('data.image_urls', ['https://res.cloudinary.com/demo/image/upload/listing/new-1.jpg']);
    }

    public function test_a_listing_keeps_at_least_one_photo(): void
    {
        Cloudinary::shouldReceive('upload')->never();

        $this->actingAsJwt($this->owner)->post($this->url(), ['image_urls' => ''])
            ->assertUnprocessable()
            ->assertJsonPath('error', 'A listing needs at least one photo');
        $this->assertSame([self::A, self::B], $this->listing->fresh()->image_urls);
    }

    public function test_at_most_the_configured_number_of_photos(): void
    {
        Cloudinary::shouldReceive('upload')->never();
        $max = config('marketplace.images.max_count');

        $this->actingAsJwt($this->owner)->post($this->url(), [
            'image_urls' => [self::A, self::B],
            'images' => array_map(fn ($i) => $this->photo("{$i}.jpg"), range(1, $max - 1)),
        ])->assertUnprocessable()
            ->assertJsonPath('error', "A listing can have at most {$max} photos");
    }

    public function test_only_the_listings_own_photos_can_be_kept(): void
    {
        Cloudinary::shouldReceive('upload')->never();

        $this->actingAsJwt($this->owner)->post($this->url(), ['image_urls' => ['https://evil.example/x.jpg']])
            ->assertUnprocessable();
        $this->assertSame([self::A, self::B], $this->listing->fresh()->image_urls);
    }

    public function test_bad_files_are_rejected_before_uploading(): void
    {
        Cloudinary::shouldReceive('upload')->never();

        $this->actingAsJwt($this->owner)->post($this->url(), [
            'image_urls' => [self::A],
            'images' => [UploadedFile::fake()->create('doc.pdf', 10, 'application/pdf')],
        ])->assertUnprocessable();
    }

    public function test_only_the_owner_and_only_logged_in(): void
    {
        Cloudinary::shouldReceive('upload')->never();

        $this->postJson($this->url(), ['image_urls' => [self::A]])->assertUnauthorized();
        $this->actingAsJwt(User::factory()->create())->post($this->url(), ['image_urls' => [self::A]])
            ->assertForbidden();
        $this->assertSame([self::A, self::B], $this->listing->fresh()->image_urls);
    }

    public function test_the_details_update_no_longer_changes_photos(): void
    {
        Cloudinary::shouldReceive('upload')->never();

        $this->actingAsJwt($this->owner)->put("/api/{$this->market()}/{$this->listing->id}", [
            'title' => 'Better title',
            'image_urls' => ['https://evil.example/x.jpg'],
            'images' => [$this->photo('1.jpg')],
        ])->assertOk()
            ->assertJsonPath('data.title', 'Better title')
            ->assertJsonPath('data.image_urls', [self::A, self::B]);
    }
}
