<?php

namespace Tests\Feature\Messaging;

use App\Enums\MessageType;
use App\Models\Conversation;
use App\Models\ConversationParticipant;
use App\Models\Message;
use App\Models\Produce;
use App\Models\User;
use App\Models\UserKey;
use CloudinaryLabs\CloudinaryLaravel\Facades\Cloudinary;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * BE-3.5 (and BE-3.8): conversations and messages endpoints (plan §3.5).
 */
class ConversationsApiTest extends TestCase
{
    use RefreshDatabase;

    private int $nid = 1000000000;

    private function chatUser(array $attributes = [], bool $keys = true): User
    {
        $user = User::factory()->completeProfile((string) $this->nid++)->create($attributes);

        if ($keys) {
            UserKey::create(['user_id' => $user->id, 'version' => 1, 'public_key' => 'cHVibGlj']);
        }

        return $user;
    }

    private function content(string $ciphertext = 'Y2lwaGVy', int $version = 1): array
    {
        return ['ciphertext' => $ciphertext, 'iv' => 'aXZpdml2aXZpdml2', 'key_version' => $version];
    }

    private function keysFor(User $a, User $b): array
    {
        return ['keys' => [
            ['user_id' => $a->id, 'wrapped_key' => 'a2V5LWE=', 'user_key_version' => 1],
            ['user_id' => $b->id, 'wrapped_key' => 'a2V5LWI=', 'user_key_version' => 1],
        ]];
    }

    private function start(User $from, User $to, array $extra = []): TestResponse
    {
        return $this->actingAsJwt($from)->postJson('/api/conversations', array_merge(
            ['seller_id' => $to->id], $this->keysFor($from, $to), $this->content(), $extra,
        ));
    }

    private function startChat(User $from, User $to): Conversation
    {
        return Conversation::findOrFail($this->start($from, $to)->assertCreated()->json('data.conversation.id'));
    }

    private function sendTo(Conversation $conversation, User $from, array $extra = []): TestResponse
    {
        return $this->actingAsJwt($from)->postJson("/api/conversations/{$conversation->id}/messages", array_merge($this->content(), $extra));
    }

    private function produceBy(User $user): Produce
    {
        return Produce::create([
            'title' => 'Rice', 'image_urls' => ['https://example.com/a.jpg'], 'description' => 'Fresh',
            'category' => 'grains', 'price' => 50, 'unit' => 'kg', 'available_units_left' => 10,
            'location' => 'Gazipur', 'harvest_date' => now()->subDay(), 'user_id' => $user->id,
        ]);
    }

    public function test_start_a_chat_with_its_first_message_and_a_listing_card(): void
    {
        $buyer = $this->chatUser(['name' => 'Rahim']);
        $seller = $this->chatUser(['name' => 'Karim', 'last_active_at' => now()]);
        $produce = $this->produceBy($seller);

        $response = $this->start($buyer, $seller, ['listing_type' => 'produce', 'listing_id' => $produce->id])
            ->assertCreated()
            ->assertJsonPath('data.conversation.role', 'buying')
            ->assertJsonPath('data.conversation.other_user.id', $seller->id)
            ->assertJsonPath('data.conversation.other_user.name', 'Karim')
            ->assertJsonPath('data.conversation.unread_count', 0)
            ->assertJsonPath('data.conversation.key_version', 1)
            ->assertJsonPath('data.conversation.keys', [['version' => 1, 'wrapped_key' => 'a2V5LWE=', 'user_key_version' => 1]])
            ->assertJsonPath('data.message.is_mine', true)
            ->assertJsonPath('data.message.ciphertext', 'Y2lwaGVy')
            ->assertJsonPath('data.message.card.snapshot.title', 'Rice')
            ->assertJsonPath('data.message.card.available', true)
            ->assertJsonPath('data.message.body', null);

        $this->assertArrayNotHasKey('last_active_at', $response->json('data.conversation.other_user'));
        $this->assertArrayNotHasKey('email', $response->json('data.conversation.other_user'));
        $this->assertArrayNotHasKey('phone', $response->json('data.conversation.other_user'));

        $id = $response->json('data.conversation.id');
        $this->actingAsJwt($seller)->getJson("/api/conversations/{$id}")
            ->assertOk()
            ->assertJsonPath('data.role', 'selling')
            ->assertJsonPath('data.unread_count', 1)
            ->assertJsonPath('data.keys.0.wrapped_key', 'a2V5LWI=');

        // The seller's listing is deleted: the card says it is no longer available.
        $produce->delete();
        $this->actingAsJwt($seller)->getJson("/api/conversations/{$id}/messages")
            ->assertJsonPath('data.0.card.available', false)
            ->assertJsonPath('data.0.card.snapshot.title', 'Rice');
    }

    public function test_start_is_refused_in_these_cases(): void
    {
        $buyer = $this->chatUser();
        $seller = $this->chatUser();

        $this->start($buyer, $buyer)->assertStatus(422);
        $this->start($buyer, $this->chatUser(keys: false))->assertStatus(422)->assertJsonPath('code', 'CHAT_NOT_ENABLED');
        $this->start($this->chatUser(keys: false), $seller)->assertStatus(409)->assertJsonPath('code', 'OWN_CHAT_NOT_ENABLED');
        $this->start($buyer, $seller, ['listing_type' => 'produce', 'listing_id' => $this->produceBy($buyer)->id])
            ->assertStatus(422)->assertJsonPath('code', 'LISTING_NOT_OTHERS');
        $this->start($buyer, $seller, ['listing_type' => 'produce', 'listing_id' => 999999])
            ->assertStatus(422)->assertJsonPath('code', 'LISTING_NOT_FOUND');
        $this->start($buyer, $seller, ['key_version' => 2])->assertStatus(422)->assertJsonValidationErrors('key_version');

        UserKey::create(['user_id' => $seller->id, 'version' => 2, 'public_key' => 'cHVibGljMg==']);
        $this->start($buyer, $seller)->assertStatus(422)->assertJsonPath('code', 'KEY_VERSION_MISMATCH');
        $this->assertSame(0, Conversation::count());

        $other = $this->chatUser();
        $conversation = $this->startChat($buyer, $other);
        // Either user starting again gets the existing chat's id.
        $this->start($other, $buyer)->assertStatus(409)
            ->assertJsonPath('code', 'CONVERSATION_EXISTS')->assertJsonPath('conversation_id', $conversation->id);

        $this->flushHeaders()->postJson('/api/conversations', [])->assertUnauthorized();
        $incomplete = User::factory()->create();
        UserKey::create(['user_id' => $incomplete->id, 'version' => 1, 'public_key' => 'cHVibGlj']);
        $this->start($incomplete, $other)->assertForbidden()->assertJsonPath('code', 'PROFILE_INCOMPLETE');
    }

    public function test_with_finds_the_existing_chat_or_null(): void
    {
        [$a, $b] = [$this->chatUser(), $this->chatUser()];

        $this->actingAsJwt($a)->getJson("/api/conversations/with/{$b->id}")->assertOk()->assertJsonPath('data', null);
        $conversation = $this->startChat($a, $b);
        $this->actingAsJwt($b)->getJson("/api/conversations/with/{$a->id}")->assertOk()->assertJsonPath('data.id', $conversation->id);
        $this->actingAsJwt($a)->getJson("/api/conversations/with/{$a->id}")->assertStatus(422);
    }

    public function test_only_participants_can_read_or_write(): void
    {
        $conversation = $this->startChat($a = $this->chatUser(), $this->chatUser());
        $message = Message::firstOrFail();
        $stranger = $this->chatUser();

        $this->actingAsJwt($stranger)->getJson("/api/conversations/{$conversation->id}")->assertForbidden();
        $this->actingAsJwt($stranger)->getJson("/api/conversations/{$conversation->id}/messages")->assertForbidden();
        $this->sendTo($conversation, $stranger)->assertForbidden();
        $this->actingAsJwt($stranger)->patchJson("/api/messages/{$message->id}", $this->content())->assertForbidden();
        $this->actingAsJwt($stranger)->deleteJson("/api/messages/{$message->id}?for=me")->assertForbidden();
        $this->actingAsJwt($stranger)->deleteJson("/api/conversations/{$conversation->id}")->assertForbidden();
        $this->actingAsJwt($a)->getJson('/api/conversations/999999')->assertNotFound();
    }

    public function test_send_with_encrypted_files(): void
    {
        $conversation = $this->startChat($a = $this->chatUser(), $this->chatUser());
        $current = null;
        Cloudinary::shouldReceive('upload')->twice()->andReturnUsing(function () use (&$current) {
            $current = $current === null ? 'messages/x/1' : 'messages/x/2';

            return Cloudinary::getFacadeRoot();
        });
        Cloudinary::shouldReceive('getPublicId')->andReturnUsing(function () use (&$current) {
            return $current;
        });
        Cloudinary::shouldReceive('getResponse')->andReturnUsing(function () use (&$current) {
            return ['secure_url' => "https://cdn/{$current}", 'bytes' => 300];
        });

        $file = fn () => UploadedFile::fake()->create('blob', 100, 'application/octet-stream');

        $sent = $this->actingAsJwt($a)->post("/api/conversations/{$conversation->id}/messages", $this->content() + ['files' => [$file(), $file()]]);
        $this->assertSame(201, $sent->status(), (string) $sent->getContent());
        $sent
            ->assertJsonPath('data.type', 'attachment')
            ->assertJsonPath('data.attachments.0.url', 'https://cdn/messages/x/1')
            ->assertJsonPath('data.attachments.1.size', 300);

        $this->actingAsJwt($a)->post("/api/conversations/{$conversation->id}/messages", $this->content() + [
            'files' => array_map(fn () => $file(), range(1, 6)),
        ])->assertStatus(422)->assertJsonValidationErrors('files');

        $this->actingAsJwt($a)->post("/api/conversations/{$conversation->id}/messages", $this->content() + [
            'files' => [UploadedFile::fake()->create('big', 5200, 'application/octet-stream')],
        ])->assertStatus(422)->assertJsonValidationErrors('files.0');

        $this->sendTo($conversation, $a, ['ciphertext' => 'not base64!'])->assertStatus(422)->assertJsonValidationErrors('ciphertext');
    }

    public function test_the_contact_list_orders_filters_searches_and_counts_unread(): void
    {
        $me = $this->chatUser();
        $karim = $this->chatUser(['name' => 'Karim Uddin']);
        $salma = $this->chatUser(['name' => 'Salma Begum']);
        $rafi = $this->chatUser(['name' => 'Rafi']);

        $withKarim = $this->startChat($me, $karim);          // I'm buying
        $withSalma = $this->startChat($salma, $me);          // I'm selling
        $this->travel(1)->minutes();
        $this->sendTo($withSalma, $salma);                   // 2 unread from Salma, newest
        $withRafi = $this->startChat($rafi, $me);
        $this->actingAsJwt($me)->patchJson("/api/conversations/{$withRafi->id}/state", ['archived' => true])->assertOk();
        $this->actingAsJwt($me)->patchJson("/api/conversations/{$withKarim->id}/state", ['pinned' => true])->assertOk();

        $list = $this->actingAsJwt($me)->getJson('/api/conversations')->assertOk();
        $this->assertSame([$withKarim->id, $withSalma->id], array_column($list->json('data'), 'id'));
        $this->assertTrue($list->json('data.0.pinned'));
        $this->assertSame(2, $list->json('data.1.unread_count'));
        $this->assertSame('Y2lwaGVy', $list->json('data.1.last_message.ciphertext'));
        $this->assertSame(['current_page' => 1, 'per_page' => 20, 'total' => 2, 'last_page' => 1], $list->json('pagination'));

        $ids = fn (string $query) => array_column($this->actingAsJwt($me)->getJson('/api/conversations?'.$query)->json('data'), 'id');
        $this->assertSame([$withKarim->id], $ids('filter=buying'));
        $this->assertSame([$withSalma->id], $ids('filter=selling'));
        $this->assertSame([$withRafi->id], $ids('filter=archived'));
        $this->assertSame([$withSalma->id], $ids('search=BEGUM'));
        $this->assertSame([], $ids('search=100%25'));

        // Navbar badge: Salma's 2 + Rafi's 1 (archived still counts); muted chats don't.
        $this->actingAsJwt($me)->getJson('/api/messages/unread-count')->assertJsonPath('data.unread_count', 3);
        $this->actingAsJwt($me)->patchJson("/api/conversations/{$withSalma->id}/state", ['muted' => true])->assertJsonPath('data.muted', true);
        $this->actingAsJwt($me)->getJson('/api/messages/unread-count')->assertJsonPath('data.unread_count', 1);
    }

    public function test_reading_marks_messages_read_and_never_moves_back(): void
    {
        $conversation = $this->startChat($seller = $this->chatUser(), $me = $this->chatUser());
        $second = $this->sendTo($conversation, $seller)->json('data.id');
        $first = Message::orderBy('id')->value('id');

        $this->actingAsJwt($me)->postJson("/api/conversations/{$conversation->id}/read", ['last_read_message_id' => $second])
            ->assertOk()->assertJsonPath('data.unread_count', 0)->assertJsonPath('data.last_read_message_id', $second);
        $this->actingAsJwt($me)->postJson("/api/conversations/{$conversation->id}/read", ['last_read_message_id' => $first])
            ->assertJsonPath('data.last_read_message_id', $second);
        $this->actingAsJwt($me)->postJson("/api/conversations/{$conversation->id}/read", ['last_read_message_id' => 999999])
            ->assertStatus(422)->assertJsonPath('code', 'INVALID_MESSAGE');

        // Read ticks: the seller sees how far I have read.
        $this->actingAsJwt($seller)->getJson("/api/conversations/{$conversation->id}")
            ->assertJsonPath('data.other_last_read_message_id', $second);

        // System messages are never unread.
        Message::create(['conversation_id' => $conversation->id, 'type' => MessageType::SYSTEM, 'body' => 'Security key changed',
            'metadata' => ['event' => 'key_changed', 'user_id' => $seller->id, 'key_version' => 2]]);
        $this->actingAsJwt($me)->getJson('/api/messages/unread-count')->assertJsonPath('data.unread_count', 0);
        $this->actingAsJwt($me)->getJson("/api/conversations/{$conversation->id}/messages")
            ->assertJsonPath('data.0.type', 'system')
            ->assertJsonPath('data.0.event', 'key_changed')
            ->assertJsonPath('data.0.body', 'Security key changed')
            ->assertJsonPath('data.0.ciphertext', null);
    }

    public function test_messages_pages_before_after_and_around(): void
    {
        $conversation = $this->startChat($a = $this->chatUser(), $b = $this->chatUser());
        foreach (range(2, 10) as $i) {
            $this->sendTo($conversation, $i % 2 ? $a : $b);
        }
        $ids = Message::orderBy('id')->pluck('id')->all(); // 10 messages
        $url = "/api/conversations/{$conversation->id}/messages";
        $page = function (string $query) use ($a, $url) {
            $response = $this->actingAsJwt($a)->getJson($url.$query);
            $this->assertSame(200, $response->status(), $query.' '.$response->getContent());

            return $response;
        };

        $latest = $page('?limit=4');
        $newestFirst = fn (array $slice) => array_reverse($slice);
        $this->assertSame($newestFirst(array_slice($ids, 6)), array_column($latest->json('data'), 'id'));
        $this->assertSame(['has_more_before' => true, 'has_more_after' => false], $latest->json('meta'));

        $older = $page("?before={$ids[6]}&limit=4");
        $this->assertSame($newestFirst(array_slice($ids, 2, 4)), array_column($older->json('data'), 'id'));

        $newer = $page("?after={$ids[7]}");
        $this->assertSame($newestFirst(array_slice($ids, 8)), array_column($newer->json('data'), 'id'));

        $around = $page("?around={$ids[4]}&limit=4");
        $this->assertSame($newestFirst(array_slice($ids, 3, 4)), array_column($around->json('data'), 'id'));
        $this->assertSame(['has_more_before' => true, 'has_more_after' => true], $around->json('meta'));

        $this->actingAsJwt($a)->getJson($url."?before={$ids[5]}&after={$ids[1]}")->assertStatus(422);

        // Hidden for me: left out, and "around" it is not found.
        $this->actingAsJwt($a)->deleteJson("/api/messages/{$ids[9]}?for=me")->assertOk();
        $this->assertNotContains($ids[9], array_column($page('')->json('data'), 'id'));
        $this->actingAsJwt($a)->getJson($url."?around={$ids[9]}")->assertNotFound();
        $this->assertContains($ids[9], array_column($this->actingAsJwt($b)->getJson($url)->json('data'), 'id'));
    }

    public function test_edit_and_delete_for_everyone_show_up_in_changes(): void
    {
        $conversation = $this->startChat($a = $this->chatUser(['name' => 'Rahim']), $b = $this->chatUser());
        $message = Message::firstOrFail();
        $since = now()->subSecond()->toIso8601String();

        $this->actingAsJwt($b)->patchJson("/api/messages/{$message->id}", $this->content('bmV3'))->assertForbidden()->assertJsonPath('code', 'NOT_SENDER');
        $this->actingAsJwt($a)->patchJson("/api/messages/{$message->id}", $this->content('bmV3'))
            ->assertOk()->assertJsonPath('data.edited', true)->assertJsonPath('data.ciphertext', 'bmV3');

        $other = $this->sendTo($conversation, $a)->json('data.id');
        $this->actingAsJwt($a)->deleteJson("/api/messages/{$other}")->assertStatus(422)->assertJsonValidationErrors('for');
        $this->actingAsJwt($a)->deleteJson("/api/messages/{$other}?for=everyone")
            ->assertOk()->assertJsonPath('data.deleted', true)->assertJsonPath('data.ciphertext', null);

        $changes = $this->actingAsJwt($b)->getJson("/api/conversations/{$conversation->id}/messages/changes?since=".urlencode($since))->assertOk();
        $this->assertSame([$message->id, $other], array_column($changes->json('data'), 'id'));
        $this->assertNotNull($changes->json('server_time'));

        $this->actingAsJwt($b)->getJson("/api/conversations/{$conversation->id}/messages/changes")->assertStatus(422);
    }

    public function test_pin_limit_and_unpin(): void
    {
        $me = $this->chatUser();
        $chats = collect(range(1, 4))->map(fn () => $this->startChat($me, $this->chatUser()));
        $pin = fn (Conversation $c, bool $on = true) => $this->actingAsJwt($me)->patchJson("/api/conversations/{$c->id}/state", ['pinned' => $on]);

        $chats->take(3)->each(fn ($c) => $pin($c)->assertOk()->assertJsonPath('data.pinned', true));
        $pin($chats[0])->assertOk(); // already pinned: no change
        $pin($chats[3])->assertStatus(422)->assertJsonPath('code', 'PIN_LIMIT');
        $pin($chats[0], false)->assertOk()->assertJsonPath('data.pinned', false);
        $pin($chats[3])->assertOk();

        $this->actingAsJwt($me)->patchJson("/api/conversations/{$chats[0]->id}/state", [])->assertStatus(422);
    }

    public function test_deleting_a_chat_through_the_api(): void
    {
        $conversation = $this->startChat($a = $this->chatUser(), $b = $this->chatUser());

        $this->actingAsJwt($a)->deleteJson("/api/conversations/{$conversation->id}")->assertOk()->assertJsonPath('data.wiped', false);
        $this->assertSame([], $this->actingAsJwt($a)->getJson('/api/conversations')->json('data'));
        $this->assertCount(1, $this->actingAsJwt($b)->getJson('/api/conversations')->json('data'));
        $this->assertTrue(ConversationParticipant::where('user_id', $a->id)->sole()->deleted_at !== null);

        $this->actingAsJwt($b)->deleteJson("/api/conversations/{$conversation->id}")->assertOk()->assertJsonPath('data.wiped', true);
        $this->assertSame(0, Conversation::count());
    }
}
