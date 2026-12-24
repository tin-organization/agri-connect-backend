<?php

namespace Tests\Feature\Messaging;

use App\Models\Conversation;
use App\Models\Produce;
use App\Models\User;
use App\Models\UserKey;
use App\Services\Messaging\InboxService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * BE-3.9 (E22): `latest_card` on conversations, so "Contact seller → Chat" can skip sending a card
 * that is already the chat's latest one. It is the newest card the user can still see.
 */
class LatestCardTest extends TestCase
{
    use RefreshDatabase;

    private int $nid = 3000000000;

    private function chatUser(): User
    {
        $user = User::factory()->completeProfile((string) $this->nid++)->create();
        UserKey::create(['user_id' => $user->id, 'version' => 1, 'public_key' => 'cHVibGlj']);

        return $user;
    }

    private function content(): array
    {
        return ['ciphertext' => 'Y2lwaGVy', 'iv' => 'aXZpdml2aXZpdml2', 'key_version' => 1];
    }

    private function card(Produce $produce): array
    {
        return ['listing_type' => 'produce', 'listing_id' => $produce->id];
    }

    private function start(User $from, User $to, array $extra = []): TestResponse
    {
        return $this->actingAsJwt($from)->postJson('/api/conversations', array_merge(['seller_id' => $to->id, 'keys' => [
            ['user_id' => $from->id, 'wrapped_key' => 'a2V5LWE=', 'user_key_version' => 1],
            ['user_id' => $to->id, 'wrapped_key' => 'a2V5LWI=', 'user_key_version' => 1],
        ]], $this->content(), $extra))->assertCreated();
    }

    /** Sends a message and returns its id. */
    private function send(Conversation $conversation, User $from, array $extra = []): int
    {
        return $this->actingAsJwt($from)
            ->postJson("/api/conversations/{$conversation->id}/messages", array_merge($this->content(), $extra))
            ->assertCreated()
            ->json('data.id');
    }

    private function produceBy(User $user): Produce
    {
        return Produce::create([
            'title' => 'Rice', 'image_urls' => ['https://example.com/a.jpg'], 'description' => 'Fresh',
            'category' => 'grains', 'price' => 50, 'unit' => 'kg', 'available_units_left' => 10,
            'location' => 'Gazipur', 'harvest_date' => now()->subDay(), 'user_id' => $user->id,
        ]);
    }

    private function latestCard(User $user, Conversation $conversation): ?array
    {
        return $this->actingAsJwt($user)->getJson("/api/conversations/{$conversation->id}")->assertOk()->json('data.latest_card');
    }

    private function expected(int $messageId, Produce $produce): array
    {
        return ['message_id' => $messageId, 'listing_type' => 'produce', 'listing_id' => $produce->id];
    }

    public function test_null_without_a_card_and_set_by_the_first_message(): void
    {
        $buyer = $this->chatUser();

        // A chat started without a card
        $plain = $this->start($buyer, $seller = $this->chatUser())->assertJsonPath('data.conversation.latest_card', null);
        $this->assertNull($this->latestCard($seller, Conversation::findOrFail($plain->json('data.conversation.id'))));

        // A chat started by Contact seller (E22): the start response already carries the card
        $other = $this->chatUser();
        $started = $this->start($buyer, $other, $this->card($wheat = $this->produceBy($other)));
        $started->assertJsonPath('data.conversation.latest_card', $this->expected($started->json('data.message.id'), $wheat));
    }

    public function test_the_newest_card_wins_on_every_conversation_endpoint(): void
    {
        $buyer = $this->chatUser();
        $seller = $this->chatUser();
        [$rice, $wheat] = [$this->produceBy($seller), $this->produceBy($seller)];

        $conversation = Conversation::findOrFail($this->start($buyer, $seller, $this->card($rice))->json('data.conversation.id'));
        $this->send($conversation, $seller);
        $wheatCard = $this->send($conversation, $buyer, $this->card($wheat));
        $this->send($conversation, $seller); // a later plain message doesn't change it

        $expected = $this->expected($wheatCard, $wheat);

        foreach ([$buyer, $seller] as $user) {
            $this->assertSame($expected, $this->latestCard($user, $conversation));
        }
        $this->actingAsJwt($buyer)->getJson('/api/conversations')->assertJsonPath('data.0.latest_card', $expected);
        $this->actingAsJwt($buyer)->getJson("/api/conversations/with/{$seller->id}")->assertJsonPath('data.latest_card', $expected);
        $this->actingAsJwt($buyer)->patchJson("/api/conversations/{$conversation->id}/state", ['pinned' => true])
            ->assertJsonPath('data.latest_card', $expected);
    }

    public function test_a_card_the_seller_sends_about_the_buyers_listing_counts_too(): void
    {
        $buyer = $this->chatUser();
        $seller = $this->chatUser();

        $conversation = Conversation::findOrFail($this->start($buyer, $seller, $this->card($this->produceBy($seller)))->json('data.conversation.id'));
        $back = $this->send($conversation, $seller, $this->card($buyersRice = $this->produceBy($buyer)));

        $this->assertSame($this->expected($back, $buyersRice), $this->latestCard($buyer, $conversation));
    }

    public function test_deleted_hidden_and_cleared_cards_are_skipped_for_that_user_only(): void
    {
        $buyer = $this->chatUser();
        $seller = $this->chatUser();
        [$rice, $wheat] = [$this->produceBy($seller), $this->produceBy($seller)];

        $start = $this->start($buyer, $seller, $this->card($rice));
        $conversation = Conversation::findOrFail($start->json('data.conversation.id'));
        $riceCard = $start->json('data.message.id');
        $wheatCard = $this->send($conversation, $buyer, $this->card($wheat));

        // Deleted for everyone → the older card is the latest again, for both users
        $this->actingAsJwt($buyer)->deleteJson("/api/messages/{$wheatCard}?for=everyone")->assertOk();
        $this->assertSame($this->expected($riceCard, $rice), $this->latestCard($buyer, $conversation));
        $this->assertSame($this->expected($riceCard, $rice), $this->latestCard($seller, $conversation));

        // Hidden ("delete for me") by the seller → none for the seller, the buyer still has it
        $this->actingAsJwt($seller)->deleteJson("/api/messages/{$riceCard}?for=me")->assertOk();
        $this->assertNull($this->latestCard($seller, $conversation));
        $this->assertSame($this->expected($riceCard, $rice), $this->latestCard($buyer, $conversation));

        // Chat deleted by the buyer, then a new plain message brings it back: the old card is gone for the buyer
        $this->actingAsJwt($buyer)->deleteJson("/api/conversations/{$conversation->id}")->assertOk();
        $this->send($conversation, $seller);
        $this->assertNull($this->latestCard($buyer, $conversation));

        // Contact seller again now sends a new card, which becomes the latest for both
        $again = $this->send($conversation, $buyer, $this->card($rice));
        $this->assertSame($this->expected($again, $rice), $this->latestCard($buyer, $conversation));
        $this->assertSame($this->expected($again, $rice), $this->latestCard($seller, $conversation));
    }

    /** 3.9.2, BE-6.1.3: the contact list doesn't add a query per chat for the latest card. */
    public function test_latest_cards_for_many_chats_take_one_query(): void
    {
        $buyer = $this->chatUser();
        $ids = [];

        foreach (range(1, 4) as $i) {
            $seller = $this->chatUser();
            $ids[] = $this->start($buyer, $seller, $this->card($this->produceBy($seller)))->json('data.conversation.id');
        }

        DB::enableQueryLog();
        $cards = app(InboxService::class)->latestCards($buyer, $ids);
        $queries = count(DB::getQueryLog());
        DB::disableQueryLog();

        $this->assertCount(4, $cards);
        $this->assertSame(1, $queries);
        $this->assertSame([], app(InboxService::class)->latestCards($buyer, []));
    }
}
