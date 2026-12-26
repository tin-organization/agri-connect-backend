<?php

namespace Tests\Feature\Admin;

use App\Http\Resources\AdminUserResource;
use App\Http\Resources\UserPublicResource;
use App\Models\Blog;
use App\Models\ContactReveal;
use App\Models\Equipment;
use App\Models\Produce;
use App\Models\Report;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * BE-9.1: config/admin.php, `is_admin` on the own profile only and AdminUserResource
 * (backend plan §3.15, decision AD1).
 */
class AdminAccessTest extends TestCase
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

    private function blogBy(User $author): Blog
    {
        return Blog::create([
            'title' => 'Farming Tips', 'description' => 'Use compost for healthy soil.',
            'category' => 'Farming Tips', 'image_url' => 'https://cdn/blog.jpg', 'public_id' => 'blogs/1',
            'user_id' => $author->id, 'blogger_name' => $author->name,
        ]);
    }

    private function report(?User $reporter = null, ?User $reported = null, ?string $hash = null): Report
    {
        $snapshot = ['title' => 'Snapshot'];

        return Report::create([
            'reporter_id' => ($reporter ?? User::factory()->create())->id,
            'reportable_type' => 'produce',
            'reportable_id' => 1,
            'reported_user_id' => ($reported ?? User::factory()->create())->id,
            'reason' => 'spam',
            'details' => 'Looks like spam',
            'snapshot' => $snapshot,
            'snapshot_hash' => $hash ?? hash('sha256', 'Snapshot'),
            'status' => 'pending_ai',
        ]);
    }

    public function test_config_admin_mirrors_the_documented_limits(): void
    {
        $this->assertSame(20, config('admin.per_page'));
        $this->assertSame(50, config('admin.max_per_page'));
        $this->assertSame(500, config('admin.reason_max'));
        $this->assertSame(30, config('admin.stats_days'));
        $this->assertSame(5, config('admin.top_limit'));
    }

    public function test_is_admin_is_in_the_profile_payload_but_the_role_stays_hidden(): void
    {
        $user = User::factory()->create();
        $this->actingAsJwt($user)->getJson('/api/profile')
            ->assertOk()
            ->assertJsonPath('is_admin', false)
            ->assertJsonMissingPath('role')
            ->assertJsonMissingPath('suspended_at');

        $admin = User::factory()->admin()->create();
        $this->actingAsJwt($admin)->getJson('/api/profile')
            ->assertOk()
            ->assertJsonPath('is_admin', true)
            ->assertJsonMissingPath('role');
    }

    public function test_is_admin_is_in_the_login_and_registration_payloads(): void
    {
        $admin = User::factory()->admin()->create([
            'email' => 'admin@example.com',
            'password' => bcrypt('secret123'),
        ]);
        $this->postJson('/api/login', ['email' => 'admin@example.com', 'password' => 'secret123'])
            ->assertOk()
            ->assertJsonPath('user.is_admin', true);

        $user = User::factory()->create([
            'email' => 'user@example.com',
            'password' => bcrypt('secret123'),
        ]);
        $this->postJson('/api/login', ['email' => 'user@example.com', 'password' => 'secret123'])
            ->assertOk()
            ->assertJsonPath('user.is_admin', false);

        $this->postJson('/api/register', [
            'name' => 'New User',
            'email' => 'new@example.com',
            'password' => 'secret123',
        ])->assertCreated()
            ->assertJsonPath('user.is_admin', false);
    }

    public function test_public_user_resources_never_include_is_admin_or_private_fields(): void
    {
        $admin = User::factory()->admin()->create();
        $this->assertSame(
            ['id', 'name', 'avatar_url', 'district', 'member_since'],
            array_keys((new UserPublicResource($admin))->resolve()),
        );

        // Listings: the seller is the public shape only.
        $produce = $this->produceBy($admin);
        $response = $this->getJson("/api/produces/{$produce->id}")->assertOk();
        $this->assertSame(
            ['id', 'name', 'avatar_url', 'district', 'member_since'],
            array_keys($response->json('data.seller')),
        );
        $this->assertStringNotContainsString('"is_admin"', $response->getContent());
        $this->assertStringNotContainsString('"role"', $response->getContent());

        // Blog posts: the author is the public shape only.
        $blog = $this->blogBy($admin);
        $response = $this->getJson("/api/blogs/{$blog->id}")->assertOk();
        $this->assertSame(
            ['id', 'name', 'avatar_url', 'district', 'member_since'],
            array_keys($response->json('user')),
        );
        $this->assertStringNotContainsString('"is_admin"', $response->getContent());
    }

    public function test_admin_user_resource_exposes_admin_fields_and_counts_without_the_full_nid(): void
    {
        Carbon::setTestNow('2026-12-26 12:00:00');
        $user = User::factory()->completeProfile('1234567890')->create([
            'name' => 'Rahim Uddin',
            'email' => 'rahim@example.com',
            'suspended_at' => now(),
            'last_active_at' => now(),
        ]);
        $other = User::factory()->completeProfile('9876543210')->create();

        $this->produceBy($user);
        $this->produceBy($user);
        $this->equipmentBy($user);
        $this->blogBy($user);

        $this->report($user, $other, hash('sha256', 'a'));
        $this->report($user, $other, hash('sha256', 'b'));
        $this->report($other, $user, hash('sha256', 'c'));

        ContactReveal::create(['viewer_id' => $user->id, 'seller_id' => $other->id, 'listing_type' => 'produce', 'listing_id' => 1]);
        ContactReveal::create(['viewer_id' => $user->id, 'seller_id' => $other->id, 'listing_type' => 'produce', 'listing_id' => 1]);
        ContactReveal::create(['viewer_id' => $other->id, 'seller_id' => $user->id, 'listing_type' => 'equipment', 'listing_id' => 2]);

        $loaded = User::query()
            ->with('avatar')
            ->withCount([
                'produces as produce_count',
                'equipment as equipment_count',
                'blogs as blog_count',
                'reportsFiled as reports_filed_count',
                'reportsAgainst as reports_against_count',
                'contactRevealsGiven as contact_reveals_given_count',
                'contactRevealsReceived as contact_reveals_received_count',
            ])
            ->findOrFail($user->id);

        $data = (new AdminUserResource($loaded))->resolve();

        $this->assertSame([
            'id', 'name', 'avatar_url', 'district', 'member_since',
            'email', 'phone', 'nid_masked', 'has_nid', 'role',
            'suspended_at', 'last_active_at', 'created_at',
            'produce_count', 'equipment_count', 'blog_count',
            'reports_filed_count', 'reports_against_count',
            'contact_reveals_given_count', 'contact_reveals_received_count',
        ], array_keys($data));

        $fresh = $user->fresh();
        $this->assertSame($user->id, $data['id']);
        $this->assertSame('Rahim Uddin', $data['name']);
        $this->assertNull($data['avatar_url']);
        $this->assertSame('Gazipur', $data['district']);
        $this->assertSame('2026-12-26', $data['member_since']);
        $this->assertSame('rahim@example.com', $data['email']);
        $this->assertSame($fresh->phone, $data['phone']);
        $this->assertSame('•••••••••7890', $data['nid_masked']);
        $this->assertTrue($data['has_nid']);
        $this->assertSame('user', $data['role']);
        $this->assertSame($fresh->suspended_at->toIso8601String(), $data['suspended_at']);
        $this->assertSame($fresh->last_active_at->toIso8601String(), $data['last_active_at']);
        $this->assertSame($fresh->created_at->toIso8601String(), $data['created_at']);
        $this->assertSame(2, $data['produce_count']);
        $this->assertSame(1, $data['equipment_count']);
        $this->assertSame(1, $data['blog_count']);
        $this->assertSame(2, $data['reports_filed_count']);
        $this->assertSame(1, $data['reports_against_count']);
        $this->assertSame(2, $data['contact_reveals_given_count']);
        $this->assertSame(1, $data['contact_reveals_received_count']);

        // The full NID is never returned, only the masked form.
        $encoded = json_encode($data);
        $this->assertStringNotContainsString('1234567890', $encoded);
        $this->assertArrayNotHasKey('nid', $data);
        $this->assertArrayNotHasKey('nid_encrypted', $data);
        $this->assertArrayNotHasKey('nid_hash', $data);
        $this->assertArrayNotHasKey('nid_last4', $data);
    }

    public function test_admin_user_resource_reports_zero_counts_and_null_times_for_an_unsuspended_user(): void
    {
        $admin = User::factory()->admin()->create();

        $data = (new AdminUserResource($admin->fresh()))->resolve();

        $this->assertSame('admin', $data['role']);
        $this->assertNull($data['suspended_at']);
        $this->assertNull($data['last_active_at']);
        $this->assertNull($data['nid_masked']);
        $this->assertFalse($data['has_nid']);
        foreach ([
            'produce_count', 'equipment_count', 'blog_count',
            'reports_filed_count', 'reports_against_count',
            'contact_reveals_given_count', 'contact_reveals_received_count',
        ] as $count) {
            $this->assertSame(0, $data[$count], "{$count} should default to 0.");
        }
    }
}
