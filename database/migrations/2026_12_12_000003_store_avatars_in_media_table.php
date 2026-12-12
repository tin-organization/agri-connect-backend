<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Avatars are stored as rows in `media` (decision 2026-12-12, backend plan §1.2a).
 *
 * - `media.public_id`: Cloudinary's id, needed to delete a file (the old avatar when it is replaced).
 *   The table from cloudinary-laravel only stored the URL.
 * - `users.avatar_media_id` points at the user's current avatar row.
 * - `users.avatar_url` / `users.avatar_public_id` (added in 000002) are dropped; the URL lives only in `media`.
 *
 * Checked before writing: both user columns empty for every user, `media` empty.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('media', function (Blueprint $table) {
            $table->string('public_id')->nullable();
        });

        Schema::table('users', function (Blueprint $table) {
            // Cleared automatically if the media row is deleted.
            $table->foreignId('avatar_media_id')->nullable()->constrained('media')->nullOnDelete();
        });

        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['avatar_url', 'avatar_public_id']);
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('avatar_url')->nullable();
            $table->string('avatar_public_id')->nullable();
        });

        Schema::table('users', function (Blueprint $table) {
            $table->dropConstrainedForeignId('avatar_media_id');
        });

        Schema::table('media', function (Blueprint $table) {
            $table->dropColumn('public_id');
        });
    }
};
