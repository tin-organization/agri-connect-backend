<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * BE-3.1.2: each user's own state in a conversation (decisions E4, E7).
 *
 * last_read_message_id and cleared_up_to_message_id are positions in the message list,
 * compared by id. They have no foreign key, because the messages they point at can be
 * wiped once both users have deleted the chat (E4).
 * deleted_at = "delete chat" for this user (hidden until a new message arrives).
 * It is not Laravel's soft delete; the model doesn't use SoftDeletes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('conversation_participants', function (Blueprint $table) {
            $table->id();
            $table->foreignId('conversation_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('last_read_message_id')->nullable();
            $table->timestamp('pinned_at')->nullable();
            $table->timestamp('muted_at')->nullable();
            $table->timestamp('archived_at')->nullable();
            $table->unsignedBigInteger('cleared_up_to_message_id')->nullable();
            $table->timestamp('deleted_at')->nullable();
            $table->timestamps();

            $table->unique(['conversation_id', 'user_id']);
            $table->index('user_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('conversation_participants');
    }
};
