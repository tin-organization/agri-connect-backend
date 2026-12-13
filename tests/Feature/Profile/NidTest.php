<?php

namespace Tests\Feature\Profile;

use App\Models\Produce;
use App\Models\User;
use App\Support\Nid;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** NID storage and rules (BE-1.2, plan §1.2 and §1.5, decision Q3). */
class NidTest extends TestCase
{
    use RefreshDatabase;

    public function test_an_nid_is_stored_encrypted_and_only_shown_masked(): void
    {
        $user = User::factory()->create();

        $this->actingAsJwt($user)->putJson('/api/profile', ['nid' => '1234 567 890'])
            ->assertOk()
            ->assertJsonPath('user.has_nid', true)
            ->assertJsonPath('user.nid_masked', '•••••••••7890')
            ->assertJsonMissingPath('user.nid');

        $row = DB::table('users')->where('id', $user->id)->first();
        $this->assertObjectNotHasProperty('nid', $row);
        $this->assertStringNotContainsString('1234567890', $row->nid_encrypted);
        $this->assertSame(Nid::hash('1234567890'), $row->nid_hash);
        $this->assertSame('7890', $row->nid_last4);
        $this->assertSame('1234567890', $user->fresh()->nid_encrypted);
    }

    public function test_an_nid_must_have_10_13_or_17_digits(): void
    {
        $user = User::factory()->create();

        $this->actingAsJwt($user)->putJson('/api/profile', ['nid' => '12345'])
            ->assertUnprocessable()
            ->assertJsonPath('errors.nid.0', 'NID must be 10, 13 or 17 digits');

        $this->actingAsJwt($user)->putJson('/api/profile', ['nid' => str_repeat('1', 17)])->assertOk();
    }

    public function test_an_nid_cant_be_changed_once_saved(): void
    {
        $user = User::factory()->completeProfile('1111111111')->create();

        $this->actingAsJwt($user)->putJson('/api/profile', ['nid' => '2222222222'])
            ->assertUnprocessable()
            ->assertJsonPath('errors.nid.0', "Your NID can't be changed once it's saved");

        $this->assertSame(Nid::hash('1111111111'), $user->fresh()->nid_hash);
    }

    public function test_an_nid_can_belong_to_only_one_account(): void
    {
        User::factory()->completeProfile('1234567890')->create();
        $user = User::factory()->create();

        // Same digits, written differently
        $this->actingAsJwt($user)->putJson('/api/profile', ['nid' => '12345-67890'])
            ->assertUnprocessable()
            ->assertJsonPath('errors.nid.0', 'This NID is already registered to another account');
    }

    public function test_no_response_ever_contains_the_nid_or_its_stored_forms(): void
    {
        $seller = User::factory()->completeProfile('9876543210')->create(['password' => bcrypt('secret123')]);
        Produce::create([
            'title' => 'Rice', 'image_urls' => ['https://example.com/a.jpg'], 'description' => 'Fresh rice from the field',
            'category' => 'grains', 'price' => 50, 'unit' => 'kg', 'available_units_left' => 10,
            'location' => 'Gazipur', 'harvest_date' => now()->subDay(), 'user_id' => $seller->id,
        ]);

        $responses = [
            $this->postJson('/api/login', ['email' => $seller->email, 'password' => 'secret123']),
            $this->actingAsJwt($seller)->getJson('/api/profile'),
            $this->actingAsJwt($seller)->putJson('/api/profile', ['address_line' => 'New road']),
            $this->getJson('/api/produces'),
        ];

        $stored = $seller->fresh();
        foreach ($responses as $response) {
            $response->assertOk();
            $body = $response->getContent();
            $this->assertStringNotContainsString('9876543210', $body);
            $this->assertStringNotContainsString($stored->nid_hash, $body);
            $this->assertStringNotContainsString($stored->getRawOriginal('nid_encrypted'), $body);
            $this->assertStringNotContainsString('"nid"', $body);
        }

        // Public listings don't even show the masked NID or the phone
        $seller_json = $this->getJson('/api/produces')->json('data.0.seller');
        $this->assertSame(['id', 'name', 'avatar_url', 'district', 'member_since'], array_keys($seller_json));
    }
}
