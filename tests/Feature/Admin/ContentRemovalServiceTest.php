<?php

namespace Tests\Feature\Admin;

use App\Models\Blog;
use App\Models\Equipment;
use App\Models\Produce;
use App\Models\User;
use App\Services\ContentRemovalService;
use CloudinaryLabs\CloudinaryLaravel\Facades\Cloudinary;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

/**
 * BE-9.4.1: ContentRemovalService extracted from ReportDecisionService (backend plan §3.15,
 * decision AD4). Deleting a row never touches Cloudinary for listings (K2); blog images are
 * destroyed best-effort after commit and failures are logged, never thrown.
 */
class ContentRemovalServiceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // On SQLite, an old blogs migration loses `user_id` (Postgres is fine; see BlogOwnershipTest).
        if (! Schema::hasColumn('blogs', 'user_id')) {
            Schema::table('blogs', fn (Blueprint $table) => $table->foreignId('user_id')->nullable()->constrained('users')->cascadeOnDelete());
        }
    }

    private function produceBy(User $seller): Produce
    {
        return Produce::create([
            'title' => 'Fresh Rice', 'image_urls' => ['https://cdn/a.jpg'], 'description' => 'Good rice',
            'category' => 'grains', 'price' => 50, 'unit' => 'kg', 'available_units_left' => 10,
            'location' => 'Gazipur', 'harvest_date' => '2026-12-20', 'user_id' => $seller->id,
        ]);
    }

    private function equipmentBy(User $seller): Equipment
    {
        return Equipment::create([
            'title' => 'Tractor', 'image_urls' => ['https://cdn/t.jpg'], 'category' => 'tractor',
            'type' => 'for rent', 'condition' => 'used', 'description' => 'Works well', 'price' => 2000,
            'location' => 'Gazipur', 'manufacturing_date' => '2022-01-15', 'user_id' => $seller->id,
        ]);
    }

    private function blogBy(User $author, string $publicId = 'blogs/public-id'): Blog
    {
        return Blog::create([
            'title' => 'Farming Tips', 'description' => 'Use compost for healthy soil.',
            'category' => 'Farming Tips', 'image_url' => 'https://cdn/blog.jpg', 'public_id' => $publicId,
            'user_id' => $author->id, 'blogger_name' => $author->name,
        ]);
    }

    public function test_remove_deletes_each_content_type_and_returns_only_the_blog_public_id(): void
    {
        Cloudinary::shouldReceive('destroy')->never();
        $owner = User::factory()->create();
        $produce = $this->produceBy($owner);
        $equipment = $this->equipmentBy($owner);
        $blog = $this->blogBy($owner, 'blogs/remove-me');
        $service = app(ContentRemovalService::class);

        // Listings: row deleted, no Cloudinary work (listing photos stay on Cloudinary — K2).
        $this->assertNull($service->remove('produce', $produce->id));
        $this->assertModelMissing($produce);
        $this->assertNull($service->remove('equipment', $equipment->id));
        $this->assertModelMissing($equipment);

        // Blog: row deleted, its Cloudinary public id is returned for the caller to destroy.
        $this->assertSame('blogs/remove-me', $service->remove('blog', $blog->id));
        $this->assertModelMissing($blog);

        // Missing rows and unknown types are a no-op.
        $this->assertNull($service->remove('produce', 999999));
        $this->assertNull($service->remove('equipment', 999999));
        $this->assertNull($service->remove('blog', 999999));
        $this->assertNull($service->remove('message', 1));
    }

    public function test_destroy_blog_image_destroys_the_cloudinary_file(): void
    {
        Cloudinary::shouldReceive('destroy')->once()->with('blogs/ok')->andReturnNull();

        app(ContentRemovalService::class)->destroyBlogImage('blogs/ok', ['report_id' => 1]);

        $this->assertTrue(true);
    }

    public function test_destroy_blog_image_failure_is_logged_and_never_thrown(): void
    {
        Log::spy();
        Cloudinary::shouldReceive('destroy')->once()->with('blogs/bad')->andThrow(new RuntimeException('Cloudinary down'));

        // Must not throw: the database deletion/audit has already been committed.
        app(ContentRemovalService::class)->destroyBlogImage('blogs/bad', ['admin_action' => 'blog_deleted']);

        Log::shouldHaveReceived('warning')
            ->withArgs(fn (string $message, array $context = []) => $message === 'Could not delete a removed blog image from Cloudinary'
                && ($context['error'] ?? null) === 'Cloudinary down'
                && ($context['admin_action'] ?? null) === 'blog_deleted')
            ->once();
    }

    public function test_destroy_blog_image_skips_a_null_public_id(): void
    {
        Log::spy();
        Cloudinary::shouldReceive('destroy')->never();

        app(ContentRemovalService::class)->destroyBlogImage(null, ['report_id' => 1]);

        Log::shouldNotHaveReceived('warning');
    }
}
