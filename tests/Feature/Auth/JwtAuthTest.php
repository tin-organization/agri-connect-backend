<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** The app's JWT API auth (routes/user.php). Replaces Breeze's session-auth tests (BE-1.7.3). */
class JwtAuthTest extends TestCase
{
    use RefreshDatabase;

    public function test_register_returns_a_token_and_the_private_user(): void
    {
        $response = $this->postJson('/api/register', [
            'name' => 'Rahim',
            'email' => 'rahim@example.com',
            'password' => 'secret123',
        ]);

        $response->assertCreated()
            ->assertJsonStructure(['message', 'token', 'user' => ['id', 'name', 'email', 'profile_complete', 'missing_fields']])
            ->assertJsonPath('user.profile_complete', false)
            ->assertJsonMissingPath('user.password')
            ->assertJsonMissingPath('user.nid');

        $this->assertDatabaseHas('users', ['email' => 'rahim@example.com']);
    }

    public function test_register_rejects_a_duplicate_email_and_a_short_password(): void
    {
        User::factory()->create(['email' => 'taken@example.com']);

        $this->postJson('/api/register', ['name' => 'A', 'email' => 'taken@example.com', 'password' => 'secret123'])
            ->assertUnprocessable()->assertJsonValidationErrors('email');

        $this->postJson('/api/register', ['name' => 'A', 'email' => 'new@example.com', 'password' => 'short'])
            ->assertUnprocessable()->assertJsonValidationErrors('password');
    }

    public function test_login_with_the_right_and_the_wrong_password(): void
    {
        User::factory()->create(['email' => 'karim@example.com', 'password' => bcrypt('secret123')]);

        $this->postJson('/api/login', ['email' => 'karim@example.com', 'password' => 'secret123'])
            ->assertOk()
            ->assertJsonStructure(['token', 'user' => ['id', 'email']]);

        $this->postJson('/api/login', ['email' => 'karim@example.com', 'password' => 'wrong-password'])
            ->assertUnauthorized();
    }

    public function test_protected_routes_need_a_token_and_logout_works(): void
    {
        $this->getJson('/api/profile')->assertUnauthorized();

        $user = User::factory()->create();

        $this->actingAsJwt($user)->getJson('/api/profile')->assertOk()->assertJsonPath('id', $user->id);
        $this->actingAsJwt($user)->postJson('/api/logout')->assertOk();
    }
}
