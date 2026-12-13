<?php

namespace Tests\Feature\Blog;

use App\Models\Blog;
use App\Models\User;
use CloudinaryLabs\CloudinaryLaravel\Facades\Cloudinary;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** PUT / DELETE /blogs/{id}: only the author may change or delete a blog (known issue K1). */
class BlogOwnershipTest extends TestCase
{
    use RefreshDatabase;

    private User $author;

    private User $other;

    private Blog $blog;

    protected function setUp(): void
    {
        parent::setUp();

        // On SQLite, migration 2025_08_31_041309 drops `blogger_name` and adds `user_id` in one step; the drop
        // rebuilds the table and the new column is lost (Postgres is fine). That migration has run on the shared
        // DB and must not be edited, so the test DB gets the column here.
        if (! Schema::hasColumn('blogs', 'user_id')) {
            Schema::table('blogs', fn (Blueprint $table) => $table->foreignId('user_id')->nullable()->constrained('users')->cascadeOnDelete());
        }

        $this->author = User::factory()->create();
        $this->other = User::factory()->create();
        $this->blog = Blog::create([
            'title' => 'Rice prices this week',
            'description' => 'Prices went up in most markets.',
            'category' => 'Market Update',
            'image_url' => 'https://res.cloudinary.com/demo/image/upload/blogs/rice.jpg',
            'public_id' => 'blogs/rice',
            'user_id' => $this->author->id,
            'blogger_name' => $this->author->name,
        ]);
    }

    private function photo(): UploadedFile
    {
        return UploadedFile::fake()->create('cover.jpg', 200, 'image/jpeg');
    }

    public function test_the_author_can_update_their_blog(): void
    {
        $this->actingAsJwt($this->author)
            ->putJson("/api/blogs/{$this->blog->id}", ['title' => 'New title'])
            ->assertOk()
            ->assertJsonPath('data.title', 'New title');

        $this->assertSame('New title', $this->blog->fresh()->title);
    }

    public function test_another_user_cannot_update_the_blog(): void
    {
        Cloudinary::shouldReceive('upload')->never();
        Cloudinary::shouldReceive('destroy')->never();

        $this->actingAsJwt($this->other)
            ->put("/api/blogs/{$this->blog->id}", ['title' => 'Hijacked', 'image' => $this->photo()], ['Accept' => 'application/json'])
            ->assertForbidden()
            ->assertJsonPath('success', false)
            ->assertJsonPath('error', 'Unauthorized. You can only update your own blogs.');

        $this->assertSame('Rice prices this week', $this->blog->fresh()->title);
    }

    public function test_the_ownership_check_comes_before_validation(): void
    {
        // A non-author learns nothing from validation messages
        $this->actingAsJwt($this->other)
            ->putJson("/api/blogs/{$this->blog->id}", ['category' => 'Not a category'])
            ->assertForbidden();
    }

    public function test_the_author_can_delete_their_blog(): void
    {
        Cloudinary::shouldReceive('destroy')->once()->with('blogs/rice');

        $this->actingAsJwt($this->author)
            ->deleteJson("/api/blogs/{$this->blog->id}")
            ->assertOk();

        $this->assertModelMissing($this->blog);
    }

    public function test_another_user_cannot_delete_the_blog(): void
    {
        Cloudinary::shouldReceive('destroy')->never();

        $this->actingAsJwt($this->other)
            ->deleteJson("/api/blogs/{$this->blog->id}")
            ->assertForbidden()
            ->assertJsonPath('error', 'Unauthorized. You can only delete your own blogs.');

        $this->assertModelExists($this->blog);
    }

    public function test_guests_and_unknown_blogs(): void
    {
        $this->putJson("/api/blogs/{$this->blog->id}", ['title' => 'x'])->assertUnauthorized();
        $this->deleteJson("/api/blogs/{$this->blog->id}")->assertUnauthorized();

        $this->actingAsJwt($this->author)->putJson('/api/blogs/999999', ['title' => 'x'])->assertNotFound();
        $this->actingAsJwt($this->author)->deleteJson('/api/blogs/999999')->assertNotFound();

        $this->assertModelExists($this->blog);
    }
}
