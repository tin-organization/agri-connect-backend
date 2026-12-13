<?php

namespace Tests\Feature\Messaging;

use App\Models\Conversation;
use App\Models\User;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Tests\TestCase;

/**
 * BE-3.2: who may use a conversation, messaging config and rate limiters.
 */
class MessagingAccessTest extends TestCase
{
    use RefreshDatabase;

    public function test_only_the_two_participants_can_view_and_send(): void
    {
        [$buyer, $seller, $stranger] = User::factory()->count(3)->create();
        $conversation = Conversation::create([
            'buyer_id' => $buyer->id,
            'seller_id' => $seller->id,
            'pair_key' => Conversation::pairKey($buyer->id, $seller->id),
        ]);

        foreach ([$buyer, $seller] as $user) {
            $this->assertTrue(Gate::forUser($user)->allows('view', $conversation));
            $this->assertTrue(Gate::forUser($user)->allows('send', $conversation));
        }

        $this->assertFalse(Gate::forUser($stranger)->allows('view', $conversation));
        $this->assertFalse(Gate::forUser($stranger)->allows('send', $conversation));
    }

    public function test_config_holds_the_owners_decisions(): void
    {
        $this->assertSame(5120, config('messaging.attachments.max_kb'));
        $this->assertSame(5, config('messaging.attachments.max_files'));
        $this->assertSame(15, config('messaging.edit_window_minutes'));
        $this->assertSame(60, config('messaging.delete_for_everyone_minutes'));
        $this->assertSame(3, config('messaging.max_pinned'));
        $this->assertSame(['digits_only' => true, 'min_length' => 6, 'max_attempts' => 5, 'lock_minutes' => 60, 'lock_max_minutes' => 1440], config('messaging.pin'));
        $this->assertNotEmpty(config('messaging.backup_key'));
    }

    /** @return list<Limit> */
    private function limits(string $name, User $user): array
    {
        $request = Request::create('/api/test', 'POST', server: ['REMOTE_ADDR' => '10.0.0.1']);
        $request->setUserResolver(fn () => $user);

        $limits = RateLimiter::limiter($name)($request);

        return $limits instanceof Limit ? [$limits] : array_values($limits);
    }

    public function test_rate_limiters_are_per_user_with_configured_limits(): void
    {
        $user = User::factory()->create();

        [$send] = $this->limits('messages-send', $user);
        $this->assertSame(60, $send->maxAttempts);
        $this->assertSame(1, $send->decayMinutes);
        $this->assertSame('user:'.$user->id, $send->key);

        [$start] = $this->limits('conversations-start', $user);
        $this->assertSame(10, $start->maxAttempts);
        $this->assertSame(60, $start->decayMinutes);

        [$perUser, $perIp] = $this->limits('key-unlock', $user);
        $this->assertSame(10, $perUser->maxAttempts);
        $this->assertSame('user:'.$user->id, $perUser->key);
        $this->assertSame(30, $perIp->maxAttempts);
        $this->assertSame('ip:10.0.0.1', $perIp->key);

        $response = ($send->responseCallback)(Request::create('/'), []);
        $this->assertSame(429, $response->getStatusCode());
        $this->assertFalse($response->getData(true)['success']);
    }
}
