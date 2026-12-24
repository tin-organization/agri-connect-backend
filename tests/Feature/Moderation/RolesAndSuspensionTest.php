<?php

namespace Tests\Feature\Moderation;

use App\Enums\UserRole;
use App\Models\Produce;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use PHPOpenSourceSaver\JWTAuth\Facades\JWTAuth;
use Tests\TestCase;

/**
 * BE-5.1: roles, the `admin` gate and suspension status (backend plan §3.10, decisions MOD3/MOD4).
 * Admin routes arrive in BE-5.6; a temporary route exercises the `admin` middleware here.
 */
class RolesAndSuspensionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Route::middleware(['user.jwt', 'admin'])->get('/api/_test/admin-only', fn () => response()->json(['success' => true]));
    }

    private function produceBy(User $user): Produce
    {
        return Produce::create([
            'title' => 'Rice', 'image_urls' => ['https://example.com/a.jpg'], 'description' => 'Fresh rice',
            'category' => 'grains', 'price' => 50, 'unit' => 'kg', 'available_units_left' => 10,
            'location' => 'Gazipur', 'harvest_date' => now()->subDay(), 'user_id' => $user->id,
        ]);
    }

    public function test_new_users_default_to_the_user_role_and_role_is_not_mass_assignable(): void
    {
        $user = User::factory()->create();

        $this->assertDatabaseHas('users', ['id' => $user->id, 'role' => 'user']);
        $this->assertSame(UserRole::USER, $user->fresh()->role);
        $this->assertFalse($user->fresh()->isAdmin());

        $user->fill(['role' => 'admin', 'suspended_at' => now()]);
        $this->assertSame(UserRole::USER, $user->fresh()->role);
        $this->assertNull($user->fresh()->suspended_at);

        $created = User::create([
            'name' => 'Rahim', 'email' => 'rahim@example.com', 'password' => bcrypt('secret123'),
            'role' => 'admin', 'suspended_at' => now(),
        ]);
        $this->assertSame(UserRole::USER, $created->fresh()->role);
        $this->assertNull($created->fresh()->suspended_at);
    }

    public function test_admin_middleware_allows_only_admins(): void
    {
        $this->getJson('/api/_test/admin-only')->assertUnauthorized();

        $user = User::factory()->create();
        $this->actingAsJwt($user)->getJson('/api/_test/admin-only')
            ->assertForbidden()
            ->assertJsonPath('success', false)
            ->assertJsonPath('code', 'FORBIDDEN');

        $admin = User::factory()->admin()->create();
        $this->assertTrue($admin->fresh()->isAdmin());

        $this->actingAsJwt($admin)->getJson('/api/_test/admin-only')
            ->assertOk()
            ->assertJsonPath('success', true);
    }

    public function test_a_suspended_user_cannot_log_in(): void
    {
        User::factory()->suspended()->create([
            'email' => 'karim@example.com',
            'password' => bcrypt('secret123'),
        ]);

        $this->postJson('/api/login', ['email' => 'karim@example.com', 'password' => 'secret123'])
            ->assertForbidden()
            ->assertJsonPath('success', false)
            ->assertJsonPath('code', 'ACCOUNT_SUSPENDED')
            ->assertJsonMissingPath('token');

        // Wrong credentials still get the ordinary 401, so suspension is not leaked.
        $this->postJson('/api/login', ['email' => 'karim@example.com', 'password' => 'wrong-password'])
            ->assertUnauthorized();
    }

    public function test_existing_tokens_of_a_suspended_user_are_rejected(): void
    {
        $user = User::factory()->create();
        $token = JWTAuth::fromUser($user);

        $user->forceFill(['suspended_at' => now()])->save();
        $this->assertTrue($user->fresh()->isSuspended());

        auth()->forgetGuards();
        $this->withHeaders(['Authorization' => 'Bearer '.$token, 'Accept' => 'application/json'])
            ->getJson('/api/profile')
            ->assertForbidden()
            ->assertJsonPath('success', false)
            ->assertJsonPath('code', 'ACCOUNT_SUSPENDED');

        // Refused before the online-status middleware records anything.
        $this->assertNull($user->fresh()->last_active_at);
    }

    public function test_an_admin_is_also_refused_while_suspended(): void
    {
        $admin = User::factory()->admin()->suspended()->create();

        $this->actingAsJwt($admin)->getJson('/api/_test/admin-only')
            ->assertForbidden()
            ->assertJsonPath('code', 'ACCOUNT_SUSPENDED');
    }

    public function test_a_suspended_token_is_treated_as_a_guest_on_public_routes(): void
    {
        $user = User::factory()->create();
        $this->produceBy($user);
        $token = JWTAuth::fromUser($user);

        $user->forceFill(['suspended_at' => now()])->save();

        auth()->forgetGuards();
        $this->withHeaders(['Authorization' => 'Bearer '.$token, 'Accept' => 'application/json'])
            ->getJson('/api/produces')
            ->assertOk()
            ->assertJsonPath('data.0.is_owner', false);

        $this->assertNull($user->fresh()->last_active_at);
    }

    public function test_clearing_the_suspension_restores_login_and_tokens(): void
    {
        $user = User::factory()->create([
            'email' => 'rahim@example.com',
            'password' => bcrypt('secret123'),
            'suspended_at' => now(),
        ]);
        $token = JWTAuth::fromUser($user);

        $this->postJson('/api/login', ['email' => 'rahim@example.com', 'password' => 'secret123'])
            ->assertForbidden();

        $user->forceFill(['suspended_at' => null])->save();

        $this->postJson('/api/login', ['email' => 'rahim@example.com', 'password' => 'secret123'])
            ->assertOk()
            ->assertJsonStructure(['token', 'user' => ['id', 'email']]);

        auth()->forgetGuards();
        $this->withHeaders(['Authorization' => 'Bearer '.$token, 'Accept' => 'application/json'])
            ->getJson('/api/profile')
            ->assertOk()
            ->assertJsonPath('id', $user->id);
    }
}
