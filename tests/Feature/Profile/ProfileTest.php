<?php

namespace Tests\Feature\Profile;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** GET/PUT /api/profile and /api/profile/completion (BE-1.3, BE-1.6). */
class ProfileTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_new_user_sees_every_required_field_as_missing(): void
    {
        $user = User::factory()->create();

        $this->actingAsJwt($user)->getJson('/api/profile')
            ->assertOk()
            ->assertJsonPath('profile_complete', false)
            ->assertJsonPath('missing_fields', ['phone', 'nid', 'division', 'district', 'address_line'])
            ->assertJsonPath('has_nid', false)
            ->assertJsonPath('nid_masked', null);

        $this->actingAsJwt($user)->getJson('/api/profile/completion')
            ->assertOk()
            ->assertExactJson(['complete' => false, 'missing' => ['phone', 'nid', 'division', 'district', 'address_line']]);
    }

    public function test_filling_in_every_field_completes_the_profile(): void
    {
        $user = User::factory()->create();

        $this->actingAsJwt($user)->putJson('/api/profile', [
            'phone' => '01712-345678',
            'nid' => '1234567890',
            'division' => 'Dhaka',
            'district' => 'Gazipur',
            'upazila' => 'Kaliakair',
            'address_line' => 'House 1, Road 2',
            'show_phone_on_listings' => true,
        ])
            ->assertOk()
            ->assertJsonPath('user.phone', '+8801712345678')
            ->assertJsonPath('user.upazila', 'Kaliakair')
            ->assertJsonPath('user.show_phone_on_listings', true)
            ->assertJsonPath('user.profile_complete', true)
            ->assertJsonPath('user.missing_fields', []);

        $this->assertNotNull($user->fresh()->profile_completed_at);

        $this->actingAsJwt($user)->getJson('/api/profile/completion')
            ->assertExactJson(['complete' => true, 'missing' => []]);
    }

    public function test_clearing_a_required_field_makes_the_profile_incomplete_again(): void
    {
        $user = User::factory()->completeProfile()->create();
        $this->assertNotNull($user->fresh()->profile_completed_at);

        $this->actingAsJwt($user)->putJson('/api/profile', ['address_line' => ''])
            ->assertOk()
            ->assertJsonPath('user.profile_complete', false)
            ->assertJsonPath('user.missing_fields', ['address_line']);

        $this->assertNull($user->fresh()->profile_completed_at);
    }

    public function test_phone_must_be_a_bangladeshi_mobile_and_unique(): void
    {
        User::factory()->create(['phone' => '+8801812345678']);
        $user = User::factory()->create();

        $this->actingAsJwt($user)->putJson('/api/profile', ['phone' => '01212345678'])
            ->assertUnprocessable()->assertJsonValidationErrors('phone');

        // Same number written differently is still a duplicate
        $this->actingAsJwt($user)->putJson('/api/profile', ['phone' => '+880 1812 345678'])
            ->assertUnprocessable()
            ->assertJsonPath('errors.phone.0', 'This phone number is already used by another account');
    }

    public function test_the_address_is_checked_as_a_group(): void
    {
        $user = User::factory()->completeProfile()->create();

        // A district from another division
        $this->actingAsJwt($user)->putJson('/api/profile', ['division' => 'Dhaka', 'district' => 'Barguna'])
            ->assertUnprocessable()->assertJsonValidationErrors('district');

        // A district without its division
        $this->actingAsJwt($user)->putJson('/api/profile', ['district' => 'Gazipur'])
            ->assertUnprocessable()->assertJsonValidationErrors('division');

        // Changing division and district without an upazila clears the old upazila
        $this->actingAsJwt($user)->putJson('/api/profile', ['division' => 'Barishal', 'district' => 'Barguna'])
            ->assertOk()
            ->assertJsonPath('user.district', 'Barguna')
            ->assertJsonPath('user.upazila', null);
    }

    public function test_the_old_update_path_still_works(): void
    {
        $user = User::factory()->create();

        $this->actingAsJwt($user)->putJson('/api/profile/update', ['address_line' => 'House 12, Road 3'])
            ->assertOk()
            ->assertJsonPath('user.address_line', 'House 12, Road 3');
    }

    public function test_the_old_location_field_is_ignored_and_not_returned(): void
    {
        $user = User::factory()->create();
        $user->forceFill(['location' => 'Old text'])->save();

        $this->actingAsJwt($user)->putJson('/api/profile', ['location' => 'Gazipur'])
            ->assertOk()
            ->assertJsonMissingPath('user.location');

        $this->assertSame('Old text', $user->fresh()->location);
        $this->actingAsJwt($user)->getJson('/api/profile')->assertOk()->assertJsonMissingPath('location');
    }
}
