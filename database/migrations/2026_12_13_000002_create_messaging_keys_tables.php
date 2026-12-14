<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * BE-3.1.5 (decisions E1, E2, MQ1): end-to-end encryption keys.
 *
 * user_keys:   the public half of each user's key pair. A new version when the user
 *              resets their keys after losing the PIN.
 * key_backups: the private key, encrypted in the browser with a key made from the
 *              recovery PIN, then encrypted again by the server (MESSAGING_BACKUP_KEY).
 *              The server never sees the private key or the PIN.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('user_keys', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('version');
            $table->text('public_key');
            $table->timestamps();

            $table->unique(['user_id', 'version']);
        });

        Schema::create('key_backups', function (Blueprint $table) {
            $table->foreignId('user_id')->primary()->constrained()->cascadeOnDelete();
            $table->text('encrypted_private_key');
            $table->string('kdf_salt');
            $table->json('kdf_params');
            // Hash of a value the browser derives from the PIN, to check unlock attempts.
            $table->string('pin_check');
            $table->unsignedSmallInteger('failed_attempts')->default(0);
            // How many times the backup has been locked: each lock lasts twice as long (MQ1).
            $table->unsignedSmallInteger('lock_count')->default(0);
            $table->timestamp('locked_until')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('key_backups');
        Schema::dropIfExists('user_keys');
    }
};
