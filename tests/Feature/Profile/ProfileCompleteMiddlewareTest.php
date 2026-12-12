<?php

namespace Tests\Feature\Profile;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** `profile.complete` on listing creation (BE-1.4). */
class ProfileCompleteMiddlewareTest extends TestCase
{
    use RefreshDatabase;

    public static function createRoutes(): array
    {
        return [
            'produce' => ['/api/produces'],
            'equipment' => ['/api/equipment'],
        ];
    }

    /** @dataProvider createRoutes */
    public function test_guests_are_rejected(string $uri): void
    {
        $this->postJson($uri, [])->assertUnauthorized();
    }

    /** @dataProvider createRoutes */
    public function test_an_incomplete_profile_gets_profile_incomplete(string $uri): void
    {
        $user = User::factory()->create(['phone' => '+8801712345678']);

        $this->actingAsJwt($user)->postJson($uri, [])
            ->assertForbidden()
            ->assertJsonPath('code', 'PROFILE_INCOMPLETE')
            ->assertJsonPath('missing', ['nid', 'division', 'district', 'address_line'])
            ->assertJsonPath('error', 'Please complete your profile first');
    }

    /** @dataProvider createRoutes */
    public function test_a_complete_profile_gets_through_to_validation(string $uri): void
    {
        $user = User::factory()->completeProfile()->create();

        // An empty body: past the middleware, stopped by the FormRequest (no upload attempted)
        $this->actingAsJwt($user)->postJson($uri, [])->assertUnprocessable();
    }
}
