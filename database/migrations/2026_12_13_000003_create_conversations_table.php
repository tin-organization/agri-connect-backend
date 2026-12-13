<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * BE-3.1.1 (decision Q4): one conversation per pair of users.
 *
 * buyer_id is the user who sent the first message, seller_id the other one.
 * pair_key ("<smaller id>:<larger id>") is unique, so the same pair can't get a
 * second conversation in the other order, even when two requests race.
 * last_message_id gets its foreign key in the messages migration (000004).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('conversations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('buyer_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('seller_id')->constrained('users')->cascadeOnDelete();
            $table->string('pair_key', 50)->unique();
            $table->unsignedBigInteger('last_message_id')->nullable();
            $table->timestamp('last_message_at')->nullable()->index();
            $table->timestamps();

            $table->index('seller_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('conversations');
    }
};
