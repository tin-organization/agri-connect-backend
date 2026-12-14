<?php

namespace Tests\Feature\Messaging;

use App\Enums\MessageType;
use App\Models\Conversation;
use App\Models\ConversationKey;
use App\Models\ConversationParticipant;
use App\Models\KeyBackup;
use App\Models\Media;
use App\Models\Message;
use App\Models\Produce;
use App\Models\User;
use App\Models\UserKey;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * BE-3.1: messaging tables and models (no endpoints yet).
 */
class MessagingModelsTest extends TestCase
{
    use RefreshDatabase;

    private function conversation(User $buyer, User $seller): Conversation
    {
        $conversation = Conversation::create([
            'buyer_id' => $buyer->id,
            'seller_id' => $seller->id,
            'pair_key' => Conversation::pairKey($buyer->id, $seller->id),
        ]);

        foreach ([$buyer, $seller] as $user) {
            ConversationParticipant::create(['conversation_id' => $conversation->id, 'user_id' => $user->id]);
        }

        return $conversation;
    }

    public function test_between_finds_the_pair_in_either_order(): void
    {
        [$a, $b, $c] = User::factory()->count(3)->create();
        $conversation = $this->conversation($a, $b);

        $this->assertTrue(Conversation::between($a, $b)->first()->is($conversation));
        $this->assertTrue(Conversation::between($b->id, $a->id)->first()->is($conversation));
        $this->assertNull(Conversation::between($a, $c)->first());
        $this->assertSame($b->id, $conversation->otherParticipantId($a));
        $this->assertTrue($conversation->hasParticipant($b));
        $this->assertFalse($conversation->hasParticipant($c));
    }

    public function test_a_pair_cant_get_a_second_conversation_in_the_other_order(): void
    {
        [$a, $b] = User::factory()->count(2)->create();
        $this->conversation($a, $b);

        $this->expectException(QueryException::class);
        $this->conversation($b, $a);
    }

    public function test_user_conversations_go_through_participants(): void
    {
        [$a, $b, $c] = User::factory()->count(3)->create();
        $ab = $this->conversation($a, $b);
        $this->conversation($b, $c);

        $this->assertSame([$ab->id], $a->conversations()->pluck('conversations.id')->all());
        $this->assertCount(2, $b->conversations);
        $this->assertCount(2, Conversation::forUser($b)->get());
    }

    public function test_message_with_card_attachments_reply_and_hidden_state(): void
    {
        [$buyer, $seller] = User::factory()->count(2)->create();
        $conversation = $this->conversation($buyer, $seller);
        $produce = Produce::create([
            'title' => 'Rice', 'image_urls' => ['https://example.com/a.jpg'], 'description' => 'Fresh',
            'category' => 'grains', 'price' => 50, 'unit' => 'kg', 'available_units_left' => 10,
            'location' => 'Gazipur', 'harvest_date' => now()->subDay(), 'user_id' => $seller->id,
        ]);

        $first = Message::create([
            'conversation_id' => $conversation->id, 'sender_id' => $buyer->id, 'type' => 'text',
            'ciphertext' => 'b64-ciphertext', 'iv' => 'b64-iv', 'key_version' => 1,
            'listing_type' => 'produce', 'listing_id' => $produce->id,
            'metadata' => ['listing_type' => 'produce', 'listing_id' => $produce->id, 'snapshot' => ['title' => 'Rice']],
        ]);
        $reply = Message::create([
            'conversation_id' => $conversation->id, 'sender_id' => $seller->id, 'type' => 'attachment',
            'ciphertext' => 'b64-ciphertext-2', 'iv' => 'b64-iv-2', 'key_version' => 1,
            'reply_to_message_id' => $first->id,
        ]);
        $reply->attachments()->create([
            'file_url' => 'https://example.com/enc.bin', 'file_name' => 'attachment-1',
            'file_type' => 'application/octet-stream', 'size' => 1234, 'public_id' => 'messages/1/x',
        ]);
        $first->hiddenFor()->attach($buyer->id, ['created_at' => now()]);

        $this->assertSame(MessageType::TEXT, $first->fresh()->type);
        $this->assertTrue($first->listing->is($produce));
        $this->assertSame('Rice', $first->fresh()->metadata['snapshot']['title']);
        $this->assertTrue($reply->replyTo->is($first));
        $this->assertSame('message', Media::first()->medially_type);
        $this->assertTrue(Media::first()->medially->is($reply));
        $this->assertSame([$buyer->id], $first->hiddenFor()->pluck('users.id')->all());
        $this->assertSame(2, $conversation->messages()->count());
    }

    public function test_deleting_a_conversation_removes_its_messages_participants_and_keys(): void
    {
        [$a, $b] = User::factory()->count(2)->create();
        $conversation = $this->conversation($a, $b);
        $message = Message::create([
            'conversation_id' => $conversation->id, 'sender_id' => $a->id, 'type' => 'text',
            'ciphertext' => 'x', 'iv' => 'y', 'key_version' => 1,
        ]);
        $conversation->forceFill(['last_message_id' => $message->id, 'last_message_at' => now()])->save();
        ConversationKey::create([
            'conversation_id' => $conversation->id, 'user_id' => $a->id, 'version' => 1,
            'wrapped_key' => 'k', 'user_key_version' => 1,
        ]);

        $this->assertTrue($conversation->fresh()->lastMessage->is($message));

        $conversation->delete();

        $this->assertSame(0, Message::count());
        $this->assertSame(0, ConversationParticipant::count());
        $this->assertSame(0, ConversationKey::count());
    }

    public function test_current_key_is_the_latest_version_and_backups_hide_secrets(): void
    {
        $user = User::factory()->create();
        $this->assertNull($user->currentKey);

        UserKey::create(['user_id' => $user->id, 'version' => 1, 'public_key' => 'pk1']);
        UserKey::create(['user_id' => $user->id, 'version' => 2, 'public_key' => 'pk2']);
        $backup = KeyBackup::create([
            'user_id' => $user->id, 'encrypted_private_key' => 'secret', 'kdf_salt' => 'salt',
            'kdf_params' => ['iterations' => 600000], 'pin_check' => 'hash',
        ]);

        $this->assertSame('pk2', $user->fresh()->currentKey->public_key);
        $this->assertTrue($user->fresh()->keyBackup->is($backup));
        $this->assertFalse($backup->fresh()->isLocked());
        $this->assertArrayNotHasKey('encrypted_private_key', $backup->toArray());
        $this->assertArrayNotHasKey('pin_check', $backup->toArray());
    }

    public function test_last_active_at_is_hidden_and_not_mass_assignable(): void
    {
        $user = User::factory()->create();

        $user->fill(['last_active_at' => now()]);
        $this->assertNull($user->last_active_at);

        $user->forceFill(['last_active_at' => now()])->save();
        $this->assertArrayNotHasKey('last_active_at', $user->fresh()->toArray());
    }
}
