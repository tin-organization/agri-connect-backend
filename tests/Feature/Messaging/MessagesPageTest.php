<?php

namespace Tests\Feature\Messaging;

use App\Enums\MessageType;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\Produce;
use App\Models\User;
use App\Models\UserKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * BE-6.3.2 / BE-6.3.3 (BE-6.3.4 tests): message pages compute `meta` with the `limit + 1` trick,
 * eager-load attachments / listing only when the page uses them, and return the same JSON shapes
 * (`attachments` is always an array, cards keep `available`, the folded `conversation` stays).
 */
class MessagesPageTest extends TestCase
{
    use RefreshDatabase;

    /** The exact Message key list, in order (BE-3.5 shape + attachments always present). */
    private const SHAPE = [
        'id', 'conversation_id', 'type', 'sender_id', 'is_mine', 'ciphertext', 'iv', 'key_version',
        'body', 'event', 'event_data', 'card', 'reply_to_message_id', 'attachments', 'edited',
        'edited_at', 'deleted', 'created_at',
    ];

    private int $nid = 5100000000;

    private function chatUser(array $attributes = []): User
    {
        $user = User::factory()->completeProfile((string) $this->nid++)->create($attributes);
        UserKey::create(['user_id' => $user->id, 'version' => 1, 'public_key' => 'cHVibGlj']);

        return $user;
    }

    private function content(string $ciphertext = 'Y2lwaGVy'): array
    {
        return ['ciphertext' => $ciphertext, 'iv' => 'aXZpdml2aXZpdml2', 'key_version' => 1];
    }

    private function startChat(User $from, User $to, array $extra = []): Conversation
    {
        $started = $this->actingAsJwt($from)->postJson('/api/conversations', array_merge([
            'seller_id' => $to->id,
            'keys' => [
                ['user_id' => $from->id, 'wrapped_key' => 'a2V5LWE=', 'user_key_version' => 1],
                ['user_id' => $to->id, 'wrapped_key' => 'a2V5LWI=', 'user_key_version' => 1],
            ],
        ], $this->content(), $extra))->assertCreated();

        return Conversation::findOrFail($started->json('data.conversation.id'));
    }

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

    private function page(User $user, Conversation $conversation, string $query = ''): TestResponse
    {
        $response = $this->actingAsJwt($user)->getJson("/api/conversations/{$conversation->id}/messages{$query}");
        $this->assertSame(200, $response->status(), $query.' '.$response->getContent());

        return $response;
    }

    /** Run a GET and return [response, SQL strings]. */
    private function traced(User $user, string $url): array
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $response = $this->actingAsJwt($user)->getJson($url);
        $sql = array_column(DB::getQueryLog(), 'query');
        DB::disableQueryLog();

        return [$response, $sql];
    }

    public function test_pages_and_meta_for_default_before_after_around_and_limit_one(): void
    {
        $a = $this->chatUser();
        $b = $this->chatUser();
        $conversation = $this->startChat($a, $b);
        foreach (range(2, 10) as $i) {
            $this->send($conversation, $i % 2 ? $a : $b);
        }
        $ids = Message::orderBy('id')->pluck('id')->all(); // 10 messages
        $meta = fn (TestResponse $r) => $r->json('meta');
        $dataIds = fn (TestResponse $r) => array_column($r->json('data'), 'id');

        // Default: newest page, newest first; `limit + 1` tells there is an older page.
        $latest = $this->page($a, $conversation, '?limit=4');
        $this->assertSame([$ids[9], $ids[8], $ids[7], $ids[6]], $dataIds($latest));
        $this->assertSame(['has_more_before' => true, 'has_more_after' => false], $meta($latest));
        // The whole conversation fits: no more on either side.
        $this->assertSame(['has_more_before' => false, 'has_more_after' => false], $meta($this->page($a, $conversation, '?limit=100')));

        // before: older page; has_more_before from limit + 1, has_more_after from one exists.
        $older = $this->page($a, $conversation, "?before={$ids[6]}&limit=4");
        $this->assertSame([$ids[5], $ids[4], $ids[3], $ids[2]], $dataIds($older));
        $this->assertSame(['has_more_before' => true, 'has_more_after' => true], $meta($older));

        $firstPage = $this->page($a, $conversation, "?before={$ids[2]}&limit=4");
        $this->assertSame([$ids[1], $ids[0]], $dataIds($firstPage));
        $this->assertSame(['has_more_before' => false, 'has_more_after' => true], $meta($firstPage));

        $beforeNothing = $this->page($a, $conversation, "?before={$ids[0]}&limit=4");
        $this->assertSame([], $dataIds($beforeNothing));
        $this->assertSame(['has_more_before' => false, 'has_more_after' => false], $meta($beforeNothing));

        // after: newer messages (polling); has_more_after from limit + 1, has_more_before from one exists.
        $newer = $this->page($a, $conversation, "?after={$ids[7]}&limit=4");
        $this->assertSame([$ids[9], $ids[8]], $dataIds($newer));
        $this->assertSame(['has_more_before' => true, 'has_more_after' => false], $meta($newer));

        $oneNewer = $this->page($a, $conversation, "?after={$ids[7]}&limit=1");
        $this->assertSame([$ids[8]], $dataIds($oneNewer));
        $this->assertSame(['has_more_before' => true, 'has_more_after' => true], $meta($oneNewer));

        $lastNewer = $this->page($a, $conversation, "?after={$ids[8]}&limit=1");
        $this->assertSame([$ids[9]], $dataIds($lastNewer));
        $this->assertSame(['has_more_before' => true, 'has_more_after' => false], $meta($lastNewer));

        $afterNothing = $this->page($a, $conversation, "?after={$ids[9]}&limit=4");
        $this->assertSame([], $dataIds($afterNothing));
        $this->assertSame(['has_more_before' => false, 'has_more_after' => false], $meta($afterNothing));

        $afterAll = $this->page($a, $conversation, "?after={$ids[2]}&limit=100");
        $this->assertSame([$ids[9], $ids[8], $ids[7], $ids[6], $ids[5], $ids[4], $ids[3]], $dataIds($afterAll));
        $this->assertSame(['has_more_before' => true, 'has_more_after' => false], $meta($afterAll));

        // around: older + newer halves, both read with limit + 1.
        $around = $this->page($a, $conversation, "?around={$ids[4]}&limit=4");
        $this->assertSame([$ids[6], $ids[5], $ids[4], $ids[3]], $dataIds($around));
        $this->assertSame(['has_more_before' => true, 'has_more_after' => true], $meta($around));

        // limit 5: 2 newer + 3 older.
        $aroundOdd = $this->page($a, $conversation, "?around={$ids[4]}&limit=5");
        $this->assertSame([$ids[6], $ids[5], $ids[4], $ids[3], $ids[2]], $dataIds($aroundOdd));
        $this->assertSame(['has_more_before' => true, 'has_more_after' => true], $meta($aroundOdd));

        $aroundFirst = $this->page($a, $conversation, "?around={$ids[0]}&limit=4");
        $this->assertSame([$ids[2], $ids[1], $ids[0]], $dataIds($aroundFirst));
        $this->assertSame(['has_more_before' => false, 'has_more_after' => true], $meta($aroundFirst));

        $aroundLast = $this->page($a, $conversation, "?around={$ids[9]}&limit=4");
        $this->assertSame([$ids[9], $ids[8]], $dataIds($aroundLast));
        $this->assertSame(['has_more_before' => true, 'has_more_after' => false], $meta($aroundLast));

        // limit = 1: `around` keeps the message itself and still reports whether newer ones exist.
        $only = $this->page($a, $conversation, "?around={$ids[5]}&limit=1");
        $this->assertSame([$ids[5]], $dataIds($only));
        $this->assertSame(['has_more_before' => true, 'has_more_after' => true], $meta($only));

        $onlyLast = $this->page($a, $conversation, "?around={$ids[9]}&limit=1");
        $this->assertSame([$ids[9]], $dataIds($onlyLast));
        $this->assertSame(['has_more_before' => true, 'has_more_after' => false], $meta($onlyLast));

        $onlyFirst = $this->page($a, $conversation, "?around={$ids[0]}&limit=1");
        $this->assertSame([$ids[0]], $dataIds($onlyFirst));
        $this->assertSame(['has_more_before' => false, 'has_more_after' => true], $meta($onlyFirst));

        // limit = 1 for the cursor modes.
        $oneBefore = $this->page($a, $conversation, "?before={$ids[5]}&limit=1");
        $this->assertSame([$ids[4]], $dataIds($oneBefore));
        $this->assertSame(['has_more_before' => true, 'has_more_after' => true], $meta($oneBefore));

        $oneAfter = $this->page($a, $conversation, "?after={$ids[5]}&limit=1");
        $this->assertSame([$ids[6]], $dataIds($oneAfter));
        $this->assertSame(['has_more_before' => true, 'has_more_after' => true], $meta($oneAfter));

        $oneLatest = $this->page($a, $conversation, '?limit=1');
        $this->assertSame([$ids[9]], $dataIds($oneLatest));
        $this->assertSame(['has_more_before' => true, 'has_more_after' => false], $meta($oneLatest));

        // Hidden for me: the meta exists queries respect visibility too.
        $this->actingAsJwt($a)->deleteJson("/api/messages/{$ids[9]}?for=me")->assertOk();
        $hidden = $this->page($a, $conversation, '?limit=4');
        $this->assertSame([$ids[8], $ids[7], $ids[6], $ids[5]], $dataIds($hidden));
        $this->assertSame(['has_more_before' => true, 'has_more_after' => false], $meta($hidden));

        $beforeHidden = $this->page($a, $conversation, "?before={$ids[9]}&limit=4");
        $this->assertSame([$ids[8], $ids[7], $ids[6], $ids[5]], $dataIds($beforeHidden));
        $this->assertSame(['has_more_before' => true, 'has_more_after' => false], $meta($beforeHidden));

        $this->actingAsJwt($a)->getJson("/api/conversations/{$conversation->id}/messages?around={$ids[9]}")
            ->assertNotFound()->assertJsonPath('code', 'MESSAGE_NOT_FOUND');

        // A chat with a single message, and a chat cleared for me (empty page).
        $single = $this->startChat($a, $this->chatUser());
        $onlyId = Message::where('conversation_id', $single->id)->value('id');
        $singlePage = $this->page($a, $single, '?limit=1');
        $this->assertSame([$onlyId], $dataIds($singlePage));
        $this->assertSame(['has_more_before' => false, 'has_more_after' => false], $meta($singlePage));

        $this->actingAsJwt($a)->deleteJson("/api/conversations/{$single->id}")->assertOk();
        foreach (['', '?after=0', "?before={$onlyId}"] as $query) {
            $empty = $this->page($a, $single, $query);
            $this->assertSame([], $dataIds($empty));
            $this->assertSame(['has_more_before' => false, 'has_more_after' => false], $meta($empty), $query);
        }
        $this->assertSame($single->id, $empty->json('conversation.id'));
    }

    public function test_messages_and_changes_keep_attachment_card_system_and_deleted_shapes(): void
    {
        $seller = $this->chatUser(['name' => 'Karim']);
        $buyer = $this->chatUser(['name' => 'Rahim']);
        $produce = $this->produceBy($seller);
        $started = $this->actingAsJwt($buyer)->postJson('/api/conversations', [
            'seller_id' => $seller->id,
            'keys' => [
                ['user_id' => $buyer->id, 'wrapped_key' => 'a2V5LWE=', 'user_key_version' => 1],
                ['user_id' => $seller->id, 'wrapped_key' => 'a2V5LWI=', 'user_key_version' => 1],
            ],
            'listing_type' => 'produce', 'listing_id' => $produce->id,
        ] + $this->content('Y2FyZA=='))->assertCreated();
        $conversation = Conversation::findOrFail($started->json('data.conversation.id'));
        $cardId = $started->json('data.message.id');

        $replyId = $this->send($conversation, $seller);
        $attachment = Message::create([
            'conversation_id' => $conversation->id, 'sender_id' => $buyer->id, 'type' => MessageType::ATTACHMENT,
            'ciphertext' => 'ZmlsZQ==', 'iv' => 'aXZpdml2aXZpdml2', 'key_version' => 1,
        ]);
        $media1 = $attachment->attachments()->create([
            'file_url' => 'https://cdn/att/1', 'file_name' => 'attachment-1', 'file_type' => 'application/octet-stream',
            'size' => 300, 'public_id' => 'messages/1/1',
        ]);
        $media2 = $attachment->attachments()->create([
            'file_url' => 'https://cdn/att/2', 'file_name' => 'attachment-2', 'file_type' => 'application/octet-stream',
            'size' => 120, 'public_id' => 'messages/1/2',
        ]);
        $system = Message::create([
            'conversation_id' => $conversation->id, 'type' => MessageType::SYSTEM, 'body' => 'Security key changed',
            'metadata' => ['event' => 'key_changed', 'user_id' => $seller->id, 'key_version' => 2],
        ]);
        $deletedId = $this->send($conversation, $buyer);
        $this->actingAsJwt($buyer)->deleteJson("/api/messages/{$deletedId}?for=everyone")->assertOk();

        $response = $this->page($buyer, $conversation, '?limit=50');
        $messages = collect($response->json('data'))->keyBy('id');
        $this->assertSame(
            [$deletedId, $system->id, $attachment->id, $replyId, $cardId],
            array_column($response->json('data'), 'id'),
        );
        foreach ($messages as $message) {
            $this->assertSame(self::SHAPE, array_keys($message));
            $this->assertIsArray($message['attachments']);
        }

        // Listing card: snapshot + availability; the listing exists here, then it is deleted.
        $card = $messages[$cardId];
        $this->assertSame('text', $card['type']);
        $this->assertSame('Rice', $card['card']['snapshot']['title']);
        $this->assertSame('produce', $card['card']['listing_type']);
        $this->assertTrue($card['card']['available']);
        $this->assertTrue($card['is_mine']);
        $this->assertSame([], $card['attachments']);

        $produce->delete();
        $afterDelete = collect($this->page($buyer, $conversation, '?limit=50')->json('data'))->keyBy('id');
        $this->assertFalse($afterDelete[$cardId]['card']['available']);
        $this->assertSame('Rice', $afterDelete[$cardId]['card']['snapshot']['title']);

        // Plain text: no card, attachments is an empty array (not missing).
        $reply = $afterDelete[$replyId];
        $this->assertNull($reply['card']);
        $this->assertSame([], $reply['attachments']);
        $this->assertSame('Y2lwaGVy', $reply['ciphertext']);
        $this->assertFalse($reply['is_mine']);
        $this->assertFalse($reply['edited']);

        // Attachment message: its files in id order.
        $sent = $afterDelete[$attachment->id];
        $this->assertSame('attachment', $sent['type']);
        $this->assertNull($sent['card']);
        $this->assertSame([
            ['id' => $media1->id, 'url' => 'https://cdn/att/1', 'size' => 300],
            ['id' => $media2->id, 'url' => 'https://cdn/att/2', 'size' => 120],
        ], $sent['attachments']);

        // System message: plain-text body / event fields, no card or files.
        $sys = $afterDelete[$system->id];
        $this->assertSame('system', $sys['type']);
        $this->assertSame('Security key changed', $sys['body']);
        $this->assertSame('key_changed', $sys['event']);
        $this->assertSame(['event' => 'key_changed', 'user_id' => $seller->id, 'key_version' => 2], $sys['event_data']);
        $this->assertNull($sys['ciphertext']);
        $this->assertNull($sys['card']);
        $this->assertSame([], $sys['attachments']);

        // Deleted for everyone: no content, no card, attachments stays [].
        $deleted = $afterDelete[$deletedId];
        $this->assertTrue($deleted['deleted']);
        $this->assertNull($deleted['ciphertext']);
        $this->assertNull($deleted['card']);
        $this->assertSame([], $deleted['attachments']);

        // The other participant sees the same shapes with is_mine flipped.
        $sellerView = collect($this->page($seller, $conversation, '?limit=50')->json('data'))->keyBy('id');
        $this->assertFalse($sellerView[$cardId]['is_mine']);
        $this->assertFalse($sellerView[$cardId]['card']['available']);
        $this->assertTrue($sellerView[$replyId]['is_mine']);
        $this->assertSame($sent['attachments'], $sellerView[$attachment->id]['attachments']);

        // changes(): edited text + deleted-for-everyone message, both with attachments [] and no card.
        $since = now()->subMinute()->toIso8601String();
        $this->actingAsJwt($seller)->patchJson("/api/messages/{$replyId}", $this->content('ZWRpdGVk'))->assertOk();
        $changes = $this->actingAsJwt($buyer)
            ->getJson("/api/conversations/{$conversation->id}/messages/changes?since=".urlencode($since))
            ->assertOk();
        $changed = collect($changes->json('data'))->keyBy('id');
        $this->assertEqualsCanonicalizing([$replyId, $deletedId], $changed->keys()->all());
        $this->assertCount(2, $changed);
        $this->assertSame(self::SHAPE, array_keys($changed[$replyId]));
        $this->assertTrue($changed[$replyId]['edited']);
        $this->assertSame('ZWRpdGVk', $changed[$replyId]['ciphertext']);
        $this->assertNull($changed[$replyId]['card']);
        $this->assertSame([], $changed[$replyId]['attachments']);
        $this->assertSame([], $changed[$deletedId]['attachments']);
        $this->assertTrue($changed[$deletedId]['deleted']);
        $this->assertNull($changed[$deletedId]['card']);
    }

    public function test_pages_load_only_the_relations_they_use_and_meta_runs_no_extra_exists(): void
    {
        $buyer = $this->chatUser();
        $seller = $this->chatUser();
        $conversation = $this->startChat($buyer, $seller);
        foreach (range(2, 5) as $i) {
            $this->send($conversation, $i % 2 ? $buyer : $seller);
        }
        $ids = Message::orderBy('id')->pluck('id')->all(); // 5 plain text messages
        $url = "/api/conversations/{$conversation->id}/messages";

        $count = fn (array $sql, string $needle) => count(array_filter($sql, fn ($q) => str_contains($q, $needle)));
        $exists = fn (array $sql) => count(array_filter($sql, fn ($q) => str_starts_with($q, 'select exists')));
        $media = fn (array $sql) => $count($sql, 'from "media"');
        $listing = fn (array $sql) => $count($sql, 'from "produce"');

        // Default newest page, plain text: JWT user + conversation + participants + page (limit + 1)
        // + keys + other user. No exists, no media (attachments / avatar), no listing.
        [$response, $sql] = $this->traced($buyer, $url.'?limit=2');
        $response->assertOk();
        $this->assertSame([$ids[4], $ids[3]], array_column($response->json('data'), 'id'));
        $this->assertSame(['has_more_before' => true, 'has_more_after' => false], $response->json('meta'));
        $this->assertCount(6, $sql);
        $this->assertSame(0, $exists($sql));
        $this->assertSame(0, $media($sql));
        $this->assertSame(0, $listing($sql));
        $pageSql = collect($sql)->first(fn ($q) => str_contains($q, 'from "messages"'));
        $this->assertStringContainsString('limit 3', $pageSql);

        // before: one exists (has_more_after); the older page itself is limit + 1.
        [$response, $sql] = $this->traced($buyer, $url."?before={$ids[4]}&limit=2");
        $response->assertOk();
        $this->assertSame([$ids[3], $ids[2]], array_column($response->json('data'), 'id'));
        $this->assertSame(['has_more_before' => true, 'has_more_after' => true], $response->json('meta'));
        $this->assertCount(7, $sql);
        $this->assertSame(1, $exists($sql));

        // after: one exists (has_more_before); the newer page itself is limit + 1.
        [$response, $sql] = $this->traced($buyer, $url."?after={$ids[1]}&limit=2");
        $response->assertOk();
        $this->assertSame([$ids[3], $ids[2]], array_column($response->json('data'), 'id'));
        $this->assertSame(['has_more_before' => true, 'has_more_after' => true], $response->json('meta'));
        $this->assertCount(7, $sql);
        $this->assertSame(1, $exists($sql));

        // around: one exists (checking that `around` itself is visible); both halves use limit + 1.
        [$response, $sql] = $this->traced($buyer, $url."?around={$ids[2]}&limit=2");
        $response->assertOk();
        $this->assertSame([$ids[3], $ids[2]], array_column($response->json('data'), 'id'));
        $this->assertSame(['has_more_before' => true, 'has_more_after' => true], $response->json('meta'));
        $this->assertCount(8, $sql);
        $this->assertSame(1, $exists($sql));

        // changes() with one edited plain text message: no attachments / listing loads.
        $since = now()->subMinute()->toIso8601String();
        $this->actingAsJwt($buyer)->patchJson("/api/messages/{$ids[0]}", $this->content('ZWRpdGVk'))->assertOk();
        [$response, $sql] = $this->traced($buyer, $url.'/changes?since='.urlencode($since));
        $response->assertOk();
        $this->assertSame([$ids[0]], array_column($response->json('data'), 'id'));
        $this->assertCount(4, $sql); // JWT user + conversation + participants + changed messages
        $this->assertSame(0, $media($sql));
        $this->assertSame(0, $listing($sql));

        // A card message adds one listing query (no attachments load).
        $produce = $this->produceBy($seller);
        $cardId = $this->send($conversation, $buyer, ['listing_type' => 'produce', 'listing_id' => $produce->id]);
        [$response, $sql] = $this->traced($buyer, $url.'?limit=2');
        $response->assertOk();
        $this->assertSame([$cardId, $ids[4]], array_column($response->json('data'), 'id'));
        $this->assertSame(['has_more_before' => true, 'has_more_after' => false], $response->json('meta'));
        $this->assertCount(7, $sql);
        $this->assertSame(1, $listing($sql));
        $this->assertSame(0, $media($sql));

        // An attachment message adds one media query (no listing load), even on a one-message page.
        $attachment = Message::create([
            'conversation_id' => $conversation->id, 'sender_id' => $buyer->id, 'type' => MessageType::ATTACHMENT,
            'ciphertext' => 'ZmlsZQ==', 'iv' => 'aXZpdml2aXZpdml2', 'key_version' => 1,
        ]);
        $attachment->attachments()->create([
            'file_url' => 'https://cdn/att/1', 'file_name' => 'attachment-1', 'file_type' => 'application/octet-stream',
            'size' => 300, 'public_id' => 'messages/1/1',
        ]);
        [$response, $sql] = $this->traced($buyer, $url.'?limit=1');
        $response->assertOk();
        $this->assertSame([$attachment->id], array_column($response->json('data'), 'id'));
        $this->assertCount(7, $sql);
        $this->assertSame(1, $media($sql));
        $this->assertSame(0, $listing($sql));

        // A page with both a card and an attachment message loads each relation once.
        [$response, $sql] = $this->traced($buyer, $url.'?limit=100');
        $response->assertOk();
        $this->assertCount(8, $sql);
        $this->assertSame(1, $media($sql));
        $this->assertSame(1, $listing($sql));
    }
}
