<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * NID encryption, step 1 of 2 (backend plan §1.2, BE-1.2.2).
 *
 * - `nid_encrypted`: the NID encrypted with APP_KEY (Laravel `encrypted` cast). Randomised, so it can't be searched.
 * - `nid_hash`: HMAC-SHA256 of the normalised NID with NID_HASH_KEY. Used for uniqueness checks and lookups.
 * - `nid_last4`: for the masked display.
 *
 * After this runs, `php artisan profile:encrypt-nids` copies the existing plain NIDs into these columns.
 * Step 2 (dropping the plain `nid` column) is a separate migration, written only after the backfill has run.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->text('nid_encrypted')->nullable();
            $table->string('nid_hash', 64)->nullable()->unique();
            $table->string('nid_last4', 4)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropUnique(['nid_hash']);
            $table->dropColumn(['nid_encrypted', 'nid_hash', 'nid_last4']);
        });
    }
};
