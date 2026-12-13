<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * BE-3.1.3 (decisions R1, E1, E3, E6, E7).
 *
 * ciphertext / iv:  the end-to-end encrypted content (text and attachment keys).
 *                   Null for system messages and for messages deleted for everyone.
 * body:             plain text, system messages only (written by the server).
 * metadata:         the attached listing card snapshot; not encrypted (E3).
 * listing_type/id:  the card's listing ('produce' | 'equipment'), for "chats about this listing".
 * Attachments are rows in `media` (medially_type = 'message', decision E10).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('conversation_id')->constrained()->cascadeOnDelete();
            $table->foreignId('sender_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('type', 20);
            $table->text('ciphertext')->nullable();
            $table->string('iv', 64)->nullable();
            $table->unsignedInteger('key_version')->nullable();
            $table->text('body')->nullable();
            $table->json('metadata')->nullable();
            $table->string('listing_type', 20)->nullable();
            $table->unsignedBigInteger('listing_id')->nullable();
            $table->foreignId('reply_to_message_id')->nullable()->constrained('messages')->nullOnDelete();
            $table->timestamp('edited_at')->nullable();
            $table->timestamp('deleted_for_everyone_at')->nullable();
            $table->timestamps();

            $table->index(['conversation_id', 'id']);
            $table->index(['listing_type', 'listing_id']);
        });

        Schema::table('conversations', function (Blueprint $table) {
            $table->foreign('last_message_id')->references('id')->on('messages')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('conversations', function (Blueprint $table) {
            $table->dropForeign(['last_message_id']);
        });

        Schema::dropIfExists('messages');
    }
};
