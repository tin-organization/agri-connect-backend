<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use PHPOpenSourceSaver\JWTAuth\Facades\JWTAuth;
use Tests\TestCase;

/** Password reset for the JWT API (BE-1.8). */
class PasswordResetTest extends TestCase
{
    use RefreshDatabase;

    private const LINK_SENT = 'If an account exists for this email, we have sent a password reset link.';

    public function test_forgot_password_sends_a_link_to_the_frontend_page(): void
    {
        Notification::fake();
        $user = User::factory()->create(['email' => 'rahim@example.com']);

        $this->postJson('/api/forgot-password', ['email' => 'rahim@example.com'])
            ->assertOk()
            ->assertJsonPath('message', self::LINK_SENT);

        Notification::assertSentTo($user, ResetPassword::class, function (ResetPassword $notification) use ($user) {
            $url = $notification->toMail($user)->actionUrl;

            return $url === 'http://localhost:5173/reset-password?'.http_build_query([
                'token' => $notification->token,
                'email' => 'rahim@example.com',
            ]);
        });
    }

    public function test_the_reset_email_uses_agriconnect_wording_and_look(): void
    {
        $user = User::factory()->create(['name' => 'Rahim', 'email' => 'rahim@example.com']);
        $mail = (new ResetPassword('test-token'))->toMail($user);

        $this->assertSame('Reset your AgriConnect password', $mail->subject);
        $this->assertSame('Hello Rahim,', $mail->greeting);
        $this->assertSame('Set a new password', $mail->actionText);
        $this->assertStringContainsString('expires in 60 minutes', implode(' ', $mail->outroLines));

        $html = (string) $mail->render();
        $this->assertStringContainsString('#16a34a', $html);                       // green button (theme)
        $this->assertStringContainsString('http://localhost:5173/reset-password?token=test-token', $html);
        $this->assertStringContainsString('— The AgriConnect team', $html);
    }

    public function test_forgot_password_gives_the_same_answer_for_an_unknown_email(): void
    {
        Notification::fake();

        $this->postJson('/api/forgot-password', ['email' => 'nobody@example.com'])
            ->assertOk()
            ->assertJsonPath('message', self::LINK_SENT);

        Notification::assertNothingSent();
    }

    public function test_forgot_password_validates_the_email(): void
    {
        $this->postJson('/api/forgot-password', ['email' => 'not-an-email'])
            ->assertUnprocessable()
            ->assertJsonPath('error', 'Please enter a valid email address');
    }

    public function test_reset_changes_the_password_and_the_new_one_works(): void
    {
        $user = User::factory()->create(['email' => 'karim@example.com', 'password' => bcrypt('old-password')]);
        $token = Password::createToken($user);

        $this->postJson('/api/reset-password', [
            'token' => $token,
            'email' => 'karim@example.com',
            'password' => 'new-password',
            'password_confirmation' => 'new-password',
        ])->assertOk()->assertJsonPath('success', true)->assertJsonMissingPath('token');

        $user->refresh();
        $this->assertTrue(Hash::check('new-password', $user->password));
        $this->assertNotNull($user->password_changed_at);

        $this->postJson('/api/login', ['email' => 'karim@example.com', 'password' => 'new-password'])->assertOk();
        $this->postJson('/api/login', ['email' => 'karim@example.com', 'password' => 'old-password'])->assertUnauthorized();
    }

    public function test_a_reset_token_works_only_once(): void
    {
        $user = User::factory()->create(['email' => 'karim@example.com']);
        $payload = [
            'token' => Password::createToken($user),
            'email' => 'karim@example.com',
            'password' => 'new-password',
            'password_confirmation' => 'new-password',
        ];

        $this->postJson('/api/reset-password', $payload)->assertOk();
        $this->postJson('/api/reset-password', $payload)
            ->assertUnprocessable()
            ->assertJsonPath('error', 'This reset link is invalid or has expired');
    }

    public function test_reset_rejects_a_bad_token_an_unknown_email_and_an_expired_token(): void
    {
        $user = User::factory()->create(['email' => 'karim@example.com', 'password' => bcrypt('old-password')]);
        $token = Password::createToken($user);
        $body = fn (array $over) => array_merge([
            'token' => $token,
            'email' => 'karim@example.com',
            'password' => 'new-password',
            'password_confirmation' => 'new-password',
        ], $over);

        $this->postJson('/api/reset-password', $body(['token' => 'wrong']))
            ->assertUnprocessable()->assertJsonPath('error', 'This reset link is invalid or has expired');

        $this->postJson('/api/reset-password', $body(['email' => 'nobody@example.com']))
            ->assertUnprocessable()->assertJsonPath('error', 'This reset link is invalid or has expired');

        $this->travel(61)->minutes();
        $this->postJson('/api/reset-password', $body([]))
            ->assertUnprocessable()->assertJsonPath('error', 'This reset link is invalid or has expired');

        $this->assertTrue(Hash::check('old-password', $user->fresh()->password));
    }

    public function test_reset_validates_the_new_password(): void
    {
        $user = User::factory()->create(['email' => 'karim@example.com']);
        $token = Password::createToken($user);

        $this->postJson('/api/reset-password', [
            'token' => $token, 'email' => 'karim@example.com',
            'password' => 'short', 'password_confirmation' => 'short',
        ])->assertUnprocessable()->assertJsonPath('error', 'The password must be at least 8 characters');

        $this->postJson('/api/reset-password', [
            'token' => $token, 'email' => 'karim@example.com',
            'password' => 'new-password', 'password_confirmation' => 'different',
        ])->assertUnprocessable()->assertJsonPath('error', 'The passwords do not match');
    }

    public function test_a_reset_ends_logins_made_before_it(): void
    {
        $user = User::factory()->create(['email' => 'karim@example.com']);
        $oldToken = JWTAuth::fromUser($user);

        $this->travel(5)->seconds();
        $this->postJson('/api/reset-password', [
            'token' => Password::createToken($user),
            'email' => 'karim@example.com',
            'password' => 'new-password',
            'password_confirmation' => 'new-password',
        ])->assertOk();

        $this->travel(5)->seconds();
        auth()->forgetGuards();
        $this->withHeaders(['Authorization' => 'Bearer '.$oldToken, 'Accept' => 'application/json'])
            ->getJson('/api/profile')
            ->assertUnauthorized()
            ->assertJsonPath('message', 'Your password was changed. Please log in again.');

        auth()->forgetGuards();
        $newToken = $this->postJson('/api/login', ['email' => 'karim@example.com', 'password' => 'new-password'])
            ->assertOk()->json('token');

        auth()->forgetGuards();
        $this->withHeaders(['Authorization' => 'Bearer '.$newToken])->getJson('/api/profile')->assertOk();
    }

    public function test_forgot_password_is_rate_limited_per_email(): void
    {
        Notification::fake();
        User::factory()->create(['email' => 'rahim@example.com']);

        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/forgot-password', ['email' => 'rahim@example.com'])->assertOk();
        }

        $this->postJson('/api/forgot-password', ['email' => 'rahim@example.com'])
            ->assertStatus(429)
            ->assertJsonPath('error', 'Too many attempts. Please try again later.');

        // Another email from the same IP still works (IP limit is 20 an hour).
        $this->postJson('/api/forgot-password', ['email' => 'other@example.com'])->assertOk();
    }
}
