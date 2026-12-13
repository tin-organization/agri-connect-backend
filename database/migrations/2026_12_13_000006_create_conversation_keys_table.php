<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * BE-3.1.5 (decision E1): the conversation's secret key, locked separately for each
 * participant with their public key. A new version after a participant resets their keys.
 * user_key_version says which of the user's key pairs (user_keys.version) can unlock it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('conversation_keys', function (Blueprint $table) {
            $table->id();
            $table->foreignId('conversation_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('version');
            $table->text('wrapped_key');
            $table->unsignedInteger('user_key_version');
            $table->timestamps();

            $table->unique(['conversation_id', 'user_id', 'version']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('conversation_keys');
    }
};
