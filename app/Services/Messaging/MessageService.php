<?php

namespace App\Services\Messaging;

use App\Enums\MessageType;
use App\Exceptions\MessagingException;
use App\Models\Conversation;
use App\Models\ConversationParticipant;
use App\Models\Media;
use App\Models\Message;
use App\Models\User;
use App\Models\ConversationKey;
use CloudinaryLabs\CloudinaryLaravel\Facades\Cloudinary;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Sending, editing and deleting messages, and deleting a chat (BE-3.4, backend plan §3.3, §3.6, §3.12).
 *
 * The server never reads message content: `$content` is the browser's encrypted payload
 * (`ciphertext`, `iv`, `key_version`), and attachments arrive already encrypted.
 * Who may call these (the two participants) is checked by ConversationPolicy in the controllers;
 * the rules about *what* they may do are checked here.
 */
class MessageService
{
    public function __construct(
        private readonly KeyService $keys,
        private readonly ChatBroadcaster $broadcasts,
    ) {
    }

    /**
     * Start a chat with its first message (BE-3.5.2, plan §3.4): a conversation is created only
     * together with its first message. $keys is the new conversation key (version 1) locked for
     * both users. If the message can't be stored, the new conversation is removed again.
     *
     * @return array{0: Conversation, 1: Message}
     */
    public function start(User $sender, User $seller, array $keys, array $content, array $files = [], ?Model $listing = null): array
    {
        if ($sender->id === $seller->id) {
            throw new MessagingException("You can't message yourself.", 422, 'CANNOT_MESSAGE_SELF');
        }

        $this->assertCanMessage($sender, $seller);

        if (! $sender->currentKey()->exists()) {
            throw new MessagingException('Turn on chat first.', 409, 'OWN_CHAT_NOT_ENABLED');
        }

        if (! $seller->currentKey()->exists()) {
            throw new MessagingException("This user hasn't turned on chat yet.", 422, 'CHAT_NOT_ENABLED');
        }

        $byUser = $this->keys->checkKeysFor([$sender->id, $seller->id], $keys);

        if ($listing && $listing->user_id !== $seller->id) {
            throw new MessagingException(
                'You can only attach a listing that belongs to the person you are writing to.',
                422,
                'LISTING_NOT_OTHERS',
            );
        }

        $this->assertNoConversation($sender, $seller);

        try {
            $conversation = DB::transaction(function () use ($sender, $seller, $byUser) {
                $conversation = Conversation::create([
                    'buyer_id' => $sender->id,
                    'seller_id' => $seller->id,
                    'pair_key' => Conversation::pairKey($sender->id, $seller->id),
                ]);

                foreach ($byUser as $userId => $key) {
                    ConversationParticipant::create(['conversation_id' => $conversation->id, 'user_id' => $userId]);
                    ConversationKey::create([
                        'conversation_id' => $conversation->id,
                        'user_id' => $userId,
                        'version' => 1,
                        'wrapped_key' => $key['wrapped_key'],
                        'user_key_version' => (int) $key['user_key_version'],
                    ]);
                }

                return $conversation;
            });
        } catch (UniqueConstraintViolationException) {
            // Both users started the chat at the same moment.
            $this->assertNoConversation($sender, $seller);

            throw new MessagingException('The chat could not be started. Try again.', 409, 'CONVERSATION_EXISTS');
        }

        try {
            $message = $this->send($conversation, $sender, $content, $files, $listing);
        } catch (Throwable $e) {
            $conversation->delete();

            throw $e;
        }

        return [$conversation->refresh(), $message];
    }

    /**
     * Store a message from $sender (decisions R1, E1, E3, E10).
     *
     * @param  array{ciphertext: string, iv: string, key_version: int}  $content
     * @param  list<UploadedFile>  $files  encrypted files, in the order of the attachments in the content
     * @param  Model|null  $listing  the attached card's listing (Produce or Equipment); must be the other user's
     */
    public function send(
        Conversation $conversation,
        User $sender,
        array $content,
        array $files = [],
        ?Model $listing = null,
        ?int $replyToId = null,
    ): Message {
        $this->assertParticipant($conversation, $sender);
        $this->assertCanMessage($sender, User::query()->find($conversation->otherParticipantId($sender)));
        $this->assertCurrentKeyVersion($conversation, (int) $content['key_version']);

        if ($listing && $listing->user_id !== $conversation->otherParticipantId($sender)) {
            throw new MessagingException(
                'You can only attach a listing that belongs to the person you are writing to.',
                422,
                'LISTING_NOT_OTHERS',
            );
        }

        if ($replyToId !== null) {
            $this->assertCanReplyTo($conversation, $sender, $replyToId);
        }

        // Upload first (slow, outside the transaction); undo the uploads if saving fails (BE-3.4.3).
        $uploads = $this->upload($conversation, $files);

        try {
            $message = DB::transaction(function () use ($conversation, $sender, $content, $listing, $replyToId, $uploads) {
                $message = Message::create([
                    'conversation_id' => $conversation->id,
                    'sender_id' => $sender->id,
                    'type' => $uploads === [] ? MessageType::TEXT : MessageType::ATTACHMENT,
                    'ciphertext' => $content['ciphertext'],
                    'iv' => $content['iv'],
                    'key_version' => (int) $content['key_version'],
                    'listing_type' => $listing?->getMorphClass(),
                    'listing_id' => $listing?->getKey(),
                    'metadata' => $listing ? $this->card($listing) : null,
                    'reply_to_message_id' => $replyToId,
                ]);

                foreach ($uploads as $upload) {
                    $message->attachments()->create($upload);
                }

                $conversation->forceFill([
                    'last_message_id' => $message->id,
                    'last_message_at' => $message->created_at,
                ])->save();

                // The sender has read everything up to their own message.
                $this->participant($conversation, $sender)
                    ->forceFill(['last_read_message_id' => $message->id])->save();

                // A deleted chat comes back for both users, with only the new messages (E4).
                $conversation->participants()->whereNotNull('deleted_at')->update(['deleted_at' => null]);

                return $message->load('attachments');
            });
        } catch (Throwable $e) {
            $this->deleteFromCloudinary(array_column($uploads, 'public_id'));

            throw $e;
        }

        // Real-time (BE-4.5), after the commit: the sent message and both users' inboxes.
        $message->setRelation('listing', $listing);
        $this->broadcasts->messageSent($conversation, $message);

        return $message;
    }

    /**
     * Replace the text of a message (decisions E7, MQ3): the sender, `text` messages only,
     * within `messaging.edit_window_minutes`. The listing card can't be changed.
     *
     * @param  array{ciphertext: string, iv: string, key_version: int}  $content
     */
    public function edit(Message $message, User $user, array $content): Message
    {
        $this->assertSender($message, $user);

        if ($message->type !== MessageType::TEXT || $message->isDeletedForEveryone()) {
            throw new MessagingException('This message can\'t be edited.', 422, 'NOT_EDITABLE');
        }

        $minutes = config('messaging.edit_window_minutes');

        if ($message->created_at->lt(now()->subMinutes($minutes))) {
            throw new MessagingException("Messages can only be edited for {$minutes} minutes.", 422, 'EDIT_WINDOW_PASSED');
        }

        $this->assertCurrentKeyVersion($message->conversation, (int) $content['key_version']);

        $message->forceFill([
            'ciphertext' => $content['ciphertext'],
            'iv' => $content['iv'],
            'key_version' => (int) $content['key_version'],
            'edited_at' => now(),
        ])->save();

        // Inbox previews update at once; the open thread picks the edit up via polling `changes`.
        $this->broadcasts->messageEdited($message->conversation);

        return $message;
    }

    /** "Delete for me" (E6): any message in the chat, any time; hidden for this user only. */
    public function deleteForMe(Message $message, User $user): void
    {
        $this->assertParticipant($message->conversation, $user);

        $message->hiddenFor()->syncWithoutDetaching([$user->id => ['created_at' => now()]]);

        $this->broadcasts->messageHidden($message->conversation, $user);
    }

    /**
     * "Delete for everyone" (E6): the sender, within `messaging.delete_for_everyone_minutes`.
     * The content, the card, the reply link and the attachments go; the row stays so both
     * users see "… deleted this message".
     */
    public function deleteForEveryone(Message $message, User $user): Message
    {
        $this->assertSender($message, $user);

        if ($message->isDeletedForEveryone()) {
            return $message;
        }

        $minutes = config('messaging.delete_for_everyone_minutes');

        if ($message->created_at->lt(now()->subMinutes($minutes))) {
            throw new MessagingException(
                "Messages can only be deleted for everyone within {$minutes} minutes. You can still delete it for yourself.",
                422,
                'DELETE_WINDOW_PASSED',
            );
        }

        return $this->wipeContent($message);
    }

    /**
     * Admin moderation wipe (BE-5.6, decision MOD4 `remove_content`): clears content, card, reply
     * link and attachments and notifies both participants, with no sender or time-window check.
     */
    public function removeContent(Message $message): Message
    {
        if ($message->isDeletedForEveryone()) {
            return $message;
        }

        return $this->wipeContent($message);
    }

    /** The shared "deleted for everyone" write: clear content/attachments, then broadcast. */
    private function wipeContent(Message $message): Message
    {
        $publicIds = DB::transaction(function () use ($message) {
            $attachments = $message->attachments()->get();

            $message->forceFill([
                'ciphertext' => null,
                'iv' => null,
                'key_version' => null,
                'metadata' => null,
                'listing_type' => null,
                'listing_id' => null,
                'reply_to_message_id' => null,
                'deleted_for_everyone_at' => now(),
            ])->save();

            Media::query()->whereKey($attachments->modelKeys())->delete();

            return $attachments->pluck('public_id')->all();
        });

        $this->deleteFromCloudinary($publicIds);

        $message->setRelation('attachments', collect());
        $this->broadcasts->messageDeleted($message->conversation, $message);

        return $message;
    }

    /**
     * "Delete chat" for one user (E4): the chat leaves their list and its messages so far are
     * gone for them. Messages both users have cleared are wiped from the database (with their
     * attachments); when nothing is left for either user, the conversation itself is deleted.
     *
     * @return bool true when the whole conversation was wiped
     */
    public function clearConversation(Conversation $conversation, User $user): bool
    {
        $this->assertParticipant($conversation, $user);

        [$wiped, $publicIds] = DB::transaction(function () use ($conversation, $user) {
            $upTo = (int) $conversation->messages()->max('id');

            $this->participant($conversation, $user)->forceFill([
                'cleared_up_to_message_id' => $upTo ?: null,
                'last_read_message_id' => $upTo ?: null,
                'deleted_at' => now(),
                // Frees one of the pinned places; a chat that comes back isn't pinned.
                'pinned_at' => null,
            ])->save();

            $participants = $conversation->participants()->lockForUpdate()->get();
            $bothCleared = (int) $participants->min(fn (ConversationParticipant $p) => (int) $p->cleared_up_to_message_id);

            $publicIds = [];

            if ($bothCleared > 0) {
                $doomed = $conversation->messages()->where('id', '<=', $bothCleared);
                $mediaQuery = Media::query()
                    ->where('medially_type', (new Message)->getMorphClass())
                    ->whereIn('medially_id', (clone $doomed)->select('id'));

                $publicIds = (clone $mediaQuery)->pluck('public_id')->all();
                $mediaQuery->delete();
                $doomed->delete();
            }

            $everyoneLeft = $participants->every(fn (ConversationParticipant $p) => $p->deleted_at !== null);

            if ($everyoneLeft && ! $conversation->messages()->exists()) {
                $conversation->delete();

                return [true, $publicIds];
            }

            return [false, $publicIds];
        });

        $this->deleteFromCloudinary($publicIds);
        $this->broadcasts->conversationDeleted($conversation, $user->id, $wiped);

        return $wiped;
    }

    /** The listing card stored with the message: not encrypted (E3), so the chat still makes sense if the listing changes. */
    private function card(Model $listing): array
    {
        $kind = $listing->getMorphClass();

        return [
            'listing_type' => $kind,
            'listing_id' => $listing->getKey(),
            'snapshot' => [
                'title' => $listing->title,
                'price' => $listing->price,
                'unit' => $listing->unit ?? null,
                'image_url' => $listing->first_image_url,
                'listing_kind' => $kind,
            ],
        ];
    }

    /**
     * Upload encrypted files to Cloudinary (`raw`, folder messages/{conversation}).
     *
     * @param  list<UploadedFile>  $files
     * @return list<array<string, mixed>> the `media` columns for each file, in order
     */
    private function upload(Conversation $conversation, array $files): array
    {
        $uploads = [];

        try {
            foreach (array_values($files) as $index => $file) {
                // The engine keeps only the latest response: read it before the next upload.
                $uploaded = Cloudinary::upload($file->getRealPath(), [
                    'folder' => config('messaging.attachments.folder').'/'.$conversation->id,
                    'resource_type' => 'raw',
                ]);
                $response = $uploaded->getResponse();

                $uploads[] = [
                    'file_url' => $response['secure_url'],
                    // The real name is inside the encrypted content (plan §3.3).
                    'file_name' => 'attachment-'.($index + 1),
                    'file_type' => 'application/octet-stream',
                    'size' => $response['bytes'] ?? $file->getSize(),
                    'public_id' => $uploaded->getPublicId(),
                ];
            }
        } catch (Throwable $e) {
            $this->deleteFromCloudinary(array_column($uploads, 'public_id'));

            throw $e;
        }

        return $uploads;
    }

    /** @param  list<string|null>  $publicIds  A Cloudinary failure is logged, not fatal. */
    private function deleteFromCloudinary(array $publicIds): void
    {
        foreach (array_filter($publicIds) as $publicId) {
            try {
                Cloudinary::destroy($publicId, ['resource_type' => 'raw']);
            } catch (Throwable $e) {
                Log::warning('Could not delete a message attachment from Cloudinary', [
                    'public_id' => $publicId,
                    'error' => $e->getMessage(),
                ]);
            }
        }
    }

    /** 409 CONVERSATION_EXISTS (with its id) when the pair already has a chat: the browser must use its keys. */
    private function assertNoConversation(User $a, User $b): void
    {
        $existing = Conversation::between($a, $b)->value('id');

        if ($existing) {
            throw new MessagingException(
                'You already have a chat with this person.',
                409,
                'CONVERSATION_EXISTS',
                ['conversation_id' => $existing],
            );
        }
    }

    /**
     * One generic refusal for blocked (either direction) or suspended users (BE-5.3, BL1/MOD4):
     * never says which, or who blocked whom. Existing chats stay readable; only sending stops.
     */
    private function assertCanMessage(User $sender, ?User $recipient): void
    {
        if (! $recipient || ! $recipient->isContactableBy($sender)) {
            throw new MessagingException("You can't message this user right now.", 403, 'USER_UNAVAILABLE');
        }
    }

    private function assertParticipant(Conversation $conversation, User $user): void
    {
        if (! $conversation->hasParticipant($user)) {
            throw new MessagingException('You are not part of this conversation.', 403, 'FORBIDDEN');
        }
    }

    private function assertSender(Message $message, User $user): void
    {
        if ($message->sender_id !== $user->id) {
            throw new MessagingException('Only the sender can do this.', 403, 'NOT_SENDER');
        }
    }

    private function assertCurrentKeyVersion(Conversation $conversation, int $version): void
    {
        if ($version !== (int) $conversation->keys()->max('version')) {
            throw new MessagingException(
                'The chat keys have changed. Reload the chat and send again.',
                409,
                'KEY_VERSION_OUTDATED',
            );
        }
    }

    /** A reply must point at a message in the same chat that the sender can still see and that isn't deleted. */
    private function assertCanReplyTo(Conversation $conversation, User $sender, int $replyToId): void
    {
        $cleared = (int) $this->participant($conversation, $sender)->cleared_up_to_message_id;

        $ok = $conversation->messages()
            ->whereKey($replyToId)
            ->where('id', '>', $cleared)
            ->whereNull('deleted_for_everyone_at')
            ->whereDoesntHave('hiddenFor', fn ($q) => $q->whereKey($sender->id))
            ->exists();

        if (! $ok) {
            throw new MessagingException('The message you are replying to is no longer available.', 422, 'INVALID_REPLY');
        }
    }

    private function participant(Conversation $conversation, User $user): ConversationParticipant
    {
        return $conversation->participants()->where('user_id', $user->id)->firstOrFail();
    }
}
