<?php

namespace Tests\Feature\Messaging;

use App\Enums\MessageType;
use App\Exceptions\MessagingException;
use App\Models\Conversation;
use App\Models\ConversationKey;
use App\Models\ConversationParticipant;
use App\Models\Equipment;
use App\Models\Media;
use App\Models\Message;
use App\Models\Produce;
use App\Models\User;
use App\Services\Messaging\MessageService;
use CloudinaryLabs\CloudinaryLaravel\Facades\Cloudinary;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use RuntimeException;
use Tests\TestCase;

/**
 * BE-3.4: the message service (plan §3.12). Endpoints come in BE-3.5.
 */
class MessageServiceTest extends TestCase
{
    use RefreshDatabase;

    private MessageService $service;

    private User $buyer;

    private User $seller;

    private Conversation $conversation;

    protected function setUp(): void
    {
        parent::setUp();

        $this->service = app(MessageService::class);
        [$this->buyer, $this->seller] = User::factory()->count(2)->create();
        $this->conversation = $this->conversationBetween($this->buyer, $this->seller);
    }

    private function conversationBetween(User $a, User $b): Conversation
    {
        $conversation = Conversation::create([
            'buyer_id' => $a->id, 'seller_id' => $b->id, 'pair_key' => Conversation::pairKey($a->id, $b->id),
        ]);

        foreach ([$a, $b] as $user) {
            ConversationParticipant::create(['conversation_id' => $conversation->id, 'user_id' => $user->id]);
            ConversationKey::create([
                'conversation_id' => $conversation->id, 'user_id' => $user->id, 'version' => 1,
                'wrapped_key' => 'd3JhcHBlZA==', 'user_key_version' => 1,
            ]);
        }

        return $conversation;
    }

    private function content(string $ciphertext = 'Y2lwaGVy', int $version = 1): array
    {
        return ['ciphertext' => $ciphertext, 'iv' => 'aXZpdml2aXZpdml2', 'key_version' => $version];
    }

    private function send(User $from, array $files = [], $listing = null, ?int $replyTo = null, ?Conversation $in = null): Message
    {
        return $this->service->send($in ?? $this->conversation, $from, $this->content(), $files, $listing, $replyTo);
    }

    private function participant(User $user): ConversationParticipant
    {
        return ConversationParticipant::where('conversation_id', $this->conversation->id)->where('user_id', $user->id)->sole();
    }

    private function produceBy(User $user): Produce
    {
        return Produce::create([
            'title' => 'Rice', 'image_urls' => ['https://example.com/a.jpg'], 'description' => 'Fresh',
            'category' => 'grains', 'price' => 50, 'unit' => 'kg', 'available_units_left' => 10,
            'location' => 'Gazipur', 'harvest_date' => now()->subDay(), 'user_id' => $user->id,
        ]);
    }

    private function encryptedFile(string $name = 'blob'): UploadedFile
    {
        return UploadedFile::fake()->create($name, 100, 'application/octet-stream');
    }

    /** Each upload returns the next public id; returns the list of upload options seen. */
    private function expectUploads(string ...$publicIds): \ArrayObject
    {
        $current = null;
        $seen = new \ArrayObject;

        Cloudinary::shouldReceive('upload')
            ->times(count($publicIds))
            ->andReturnUsing(function (string $path, array $options) use (&$current, &$publicIds, $seen) {
                $seen[] = $options;
                $current = array_shift($publicIds);

                return Cloudinary::getFacadeRoot();
            });
        Cloudinary::shouldReceive('getPublicId')->andReturnUsing(function () use (&$current) {
            return $current;
        });
        Cloudinary::shouldReceive('getResponse')->andReturnUsing(function () use (&$current) {
            return ['secure_url' => "https://res.cloudinary.com/test-cloud/raw/upload/{$current}", 'bytes' => 2048];
        });

        return $seen;
    }

    public function test_send_stores_encrypted_content_and_updates_the_chat(): void
    {
        $this->participant($this->buyer)->forceFill(['deleted_at' => now()])->save();
        $this->participant($this->seller)->forceFill(['deleted_at' => now()])->save();

        $message = $this->send($this->buyer);

        $this->assertSame(MessageType::TEXT, $message->type);
        $this->assertSame(['Y2lwaGVy', 'aXZpdml2aXZpdml2', 1], [$message->ciphertext, $message->iv, $message->key_version]);
        $this->assertSame($message->id, $this->conversation->fresh()->last_message_id);
        $this->assertNotNull($this->conversation->fresh()->last_message_at);
        $this->assertSame($message->id, $this->participant($this->buyer)->last_read_message_id);
        $this->assertNull($this->participant($this->seller)->last_read_message_id);
        // A deleted chat comes back for both users (E4).
        $this->assertNull($this->participant($this->buyer)->deleted_at);
        $this->assertNull($this->participant($this->seller)->deleted_at);
    }

    public function test_a_stranger_cant_send(): void
    {
        $this->expectExceptionObject(new MessagingException('You are not part of this conversation.', 403, 'FORBIDDEN'));

        $this->send(User::factory()->create());
    }

    public function test_content_must_use_the_current_conversation_key(): void
    {
        ConversationKey::create([
            'conversation_id' => $this->conversation->id, 'user_id' => $this->buyer->id, 'version' => 2,
            'wrapped_key' => 'd3JhcHBlZA==', 'user_key_version' => 2,
        ]);

        try {
            $this->send($this->buyer);
            $this->fail('Expected KEY_VERSION_OUTDATED');
        } catch (MessagingException $e) {
            $this->assertSame([409, 'KEY_VERSION_OUTDATED'], [$e->status, $e->errorCode]);
        }

        $this->service->send($this->conversation, $this->buyer, $this->content(version: 2));
        $this->assertSame(1, Message::count());
    }

    public function test_listing_card_snapshot_for_the_other_users_listing_only(): void
    {
        $produce = $this->produceBy($this->seller);

        $message = $this->send($this->buyer, listing: $produce);

        $this->assertSame(['produce', $produce->id], [$message->listing_type, $message->listing_id]);
        $this->assertSame([
            'listing_type' => 'produce',
            'listing_id' => $produce->id,
            'snapshot' => [
                'title' => 'Rice', 'price' => $produce->price, 'unit' => 'kg',
                'image_url' => 'https://example.com/a.jpg', 'listing_kind' => 'produce',
            ],
        ], $message->fresh()->metadata);

        $equipment = Equipment::create([
            'title' => 'Tractor', 'image_urls' => ['https://example.com/t.jpg'], 'category' => 'tractor',
            'type' => 'for rent', 'condition' => 'used', 'price' => 2000,
            'location' => 'Gazipur', 'manufacturing_date' => now()->subYears(3), 'user_id' => $this->seller->id,
        ]);
        $this->assertNull($this->send($this->buyer, listing: $equipment)->metadata['snapshot']['unit']);

        try {
            $this->send($this->buyer, listing: $this->produceBy($this->buyer));
            $this->fail('Expected LISTING_NOT_OTHERS');
        } catch (MessagingException $e) {
            $this->assertSame([422, 'LISTING_NOT_OTHERS'], [$e->status, $e->errorCode]);
        }
    }

    public function test_replies_must_point_at_a_visible_message_in_the_same_chat(): void
    {
        $first = $this->send($this->seller);
        $reply = $this->send($this->buyer, replyTo: $first->id);
        $this->assertTrue($reply->replyTo->is($first));

        $hidden = $this->send($this->seller);
        $this->service->deleteForMe($hidden, $this->buyer);
        $deleted = $this->send($this->seller);
        $this->service->deleteForEveryone($deleted, $this->seller);
        $foreign = $this->send($this->buyer, in: $this->conversationBetween($this->buyer, User::factory()->create()));

        foreach ([$hidden->id, $deleted->id, $foreign->id, 999999] as $id) {
            try {
                $this->send($this->buyer, replyTo: $id);
                $this->fail("Expected INVALID_REPLY for {$id}");
            } catch (MessagingException $e) {
                $this->assertSame('INVALID_REPLY', $e->errorCode);
            }
        }
    }

    public function test_attachments_are_uploaded_raw_and_stored_as_media(): void
    {
        $seen = $this->expectUploads('messages/1/a', 'messages/1/b');

        $message = $this->send($this->buyer, [$this->encryptedFile(), $this->encryptedFile()]);

        $this->assertSame(MessageType::ATTACHMENT, $message->type);
        foreach ($seen as $options) {
            $this->assertSame(['folder' => 'messages/'.$this->conversation->id, 'resource_type' => 'raw'], $options);
        }
        $this->assertSame(['messages/1/a', 'messages/1/b'], $message->attachments->pluck('public_id')->all());
        $this->assertSame(['attachment-1', 'attachment-2'], $message->attachments->pluck('file_name')->all());
        $this->assertSame('application/octet-stream', $message->attachments->first()->file_type);
        $this->assertSame('message', $message->attachments->first()->medially_type);
        $this->assertSame(2048, $message->attachments->first()->size);
    }

    public function test_uploads_are_deleted_when_saving_fails(): void
    {
        $this->expectUploads('messages/1/a', 'messages/1/b');
        Cloudinary::shouldReceive('destroy')->once()->with('messages/1/a', ['resource_type' => 'raw']);
        Cloudinary::shouldReceive('destroy')->once()->with('messages/1/b', ['resource_type' => 'raw']);
        Message::creating(fn () => throw new RuntimeException('database down'));

        try {
            $this->send($this->buyer, [$this->encryptedFile(), $this->encryptedFile()]);
            $this->fail('Expected the save to fail');
        } catch (RuntimeException $e) {
            $this->assertSame('database down', $e->getMessage());
        }

        $this->assertSame(0, Media::count());
    }

    public function test_a_failed_upload_removes_the_files_already_uploaded(): void
    {
        $calls = 0;
        Cloudinary::shouldReceive('upload')->twice()->andReturnUsing(function () use (&$calls) {
            if (++$calls === 2) {
                throw new RuntimeException('Cloudinary down');
            }

            return Cloudinary::getFacadeRoot();
        });
        Cloudinary::shouldReceive('getResponse')->andReturn(['secure_url' => 'https://x/a', 'bytes' => 1]);
        Cloudinary::shouldReceive('getPublicId')->andReturn('messages/1/a');
        Cloudinary::shouldReceive('destroy')->once()->with('messages/1/a', ['resource_type' => 'raw']);

        $this->expectExceptionMessage('Cloudinary down');
        $this->send($this->buyer, [$this->encryptedFile(), $this->encryptedFile()]);
    }

    public function test_edit_by_the_sender_within_15_minutes(): void
    {
        $message = $this->send($this->buyer);

        $edited = $this->service->edit($message, $this->buyer, $this->content('bmV3LXRleHQ='));
        $this->assertSame('bmV3LXRleHQ=', $edited->fresh()->ciphertext);
        $this->assertNotNull($edited->fresh()->edited_at);

        try {
            $this->service->edit($message, $this->seller, $this->content());
            $this->fail('Expected NOT_SENDER');
        } catch (MessagingException $e) {
            $this->assertSame('NOT_SENDER', $e->errorCode);
        }

        $this->travel(16)->minutes();
        try {
            $this->service->edit($message->fresh(), $this->buyer, $this->content());
            $this->fail('Expected EDIT_WINDOW_PASSED');
        } catch (MessagingException $e) {
            $this->assertSame('EDIT_WINDOW_PASSED', $e->errorCode);
        }
    }

    public function test_attachment_messages_cant_be_edited(): void
    {
        $this->expectUploads('messages/1/a');
        $message = $this->send($this->buyer, [$this->encryptedFile()]);

        $this->expectExceptionObject(new MessagingException("This message can't be edited.", 422, 'NOT_EDITABLE'));
        $this->service->edit($message, $this->buyer, $this->content());
    }

    public function test_delete_for_me_hides_for_that_user_only(): void
    {
        $message = $this->send($this->seller);

        $this->service->deleteForMe($message, $this->buyer);
        $this->service->deleteForMe($message, $this->buyer); // twice is fine

        $this->assertSame([$this->buyer->id], $message->hiddenFor()->pluck('users.id')->all());

        $this->expectException(MessagingException::class);
        $this->service->deleteForMe($message, User::factory()->create());
    }

    public function test_delete_for_everyone_removes_content_card_and_files_within_60_minutes(): void
    {
        $this->expectUploads('messages/1/a');
        Cloudinary::shouldReceive('destroy')->once()->with('messages/1/a', ['resource_type' => 'raw']);
        $message = $this->send($this->buyer, [$this->encryptedFile()], $this->produceBy($this->seller));

        try {
            $this->service->deleteForEveryone($message, $this->seller);
            $this->fail('Expected NOT_SENDER');
        } catch (MessagingException $e) {
            $this->assertSame('NOT_SENDER', $e->errorCode);
        }

        $this->travel(59)->minutes();
        $this->service->deleteForEveryone($message, $this->buyer);

        $fresh = $message->fresh();
        $this->assertTrue($fresh->isDeletedForEveryone());
        $this->assertSame([null, null, null, null, null], [$fresh->ciphertext, $fresh->iv, $fresh->metadata, $fresh->listing_type, $fresh->listing_id]);
        $this->assertSame(0, Media::count());

        $late = $this->send($this->buyer);
        $this->travel(61)->minutes();
        try {
            $this->service->deleteForEveryone($late, $this->buyer);
            $this->fail('Expected DELETE_WINDOW_PASSED');
        } catch (MessagingException $e) {
            $this->assertSame([422, 'DELETE_WINDOW_PASSED'], [$e->status, $e->errorCode]);
        }
    }

    public function test_delete_chat_hides_it_for_one_user_and_it_comes_back_with_new_messages(): void
    {
        $old = $this->send($this->seller);
        $this->participant($this->buyer)->forceFill(['pinned_at' => now()])->save();

        $this->assertFalse($this->service->clearConversation($this->conversation, $this->buyer));

        $buyer = $this->participant($this->buyer);
        $this->assertSame($old->id, $buyer->cleared_up_to_message_id);
        $this->assertSame($old->id, $buyer->last_read_message_id);
        $this->assertNotNull($buyer->deleted_at);
        $this->assertNull($buyer->pinned_at);
        $this->assertNull($this->participant($this->seller)->deleted_at);
        $this->assertSame(1, Message::count()); // the seller still has it

        $this->send($this->seller);
        $this->assertNull($this->participant($this->buyer)->deleted_at);
        $this->assertSame($old->id, $this->participant($this->buyer)->cleared_up_to_message_id);
    }

    public function test_messages_both_users_deleted_are_wiped_and_the_chat_goes_when_nothing_is_left(): void
    {
        $this->expectUploads('messages/1/a');
        Cloudinary::shouldReceive('destroy')->once()->with('messages/1/a', ['resource_type' => 'raw']);

        $first = $this->send($this->buyer, [$this->encryptedFile()]);
        $this->service->clearConversation($this->conversation, $this->buyer);  // buyer cleared up to $first
        $second = $this->send($this->seller, replyTo: $first->id);              // chat comes back for the buyer

        // The seller deletes: only what both cleared ($first) is wiped; $second stays for the buyer.
        $this->assertFalse($this->service->clearConversation($this->conversation, $this->seller));
        $this->assertSame([$second->id], Message::pluck('id')->all());
        $this->assertNull($second->fresh()->reply_to_message_id);
        $this->assertSame(0, Media::count());
        $this->assertNotNull(Conversation::find($this->conversation->id));

        // The buyer deletes too: nothing is left for either user, so the chat is gone.
        $this->assertTrue($this->service->clearConversation($this->conversation, $this->buyer));
        $this->assertNull(Conversation::find($this->conversation->id));
        $this->assertSame(0, Message::count());
        $this->assertSame(0, ConversationParticipant::count());
        $this->assertSame(0, ConversationKey::where('conversation_id', $this->conversation->id)->count());
    }
}
