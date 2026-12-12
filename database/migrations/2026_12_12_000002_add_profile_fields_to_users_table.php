<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Profile system, step 1 (backend plan §1.2, BE-1.1).
 *
 * Live state before this migration (checked 2026-12-12):
 * - `phone` already exists (from the users migration) but has no unique index; it is empty for every user.
 * - `profile_picture_url` exists and is empty; it is renamed to `avatar_url` (decision 2026-12-12).
 *
 * The NID columns are added separately in BE-1.2.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('users', 'phone')) {
            Schema::table('users', function (Blueprint $table) {
                $table->string('phone')->nullable();
            });
        }

        if (Schema::hasColumn('users', 'profile_picture_url')) {
            Schema::table('users', function (Blueprint $table) {
                $table->renameColumn('profile_picture_url', 'avatar_url');
            });
        } elseif (! Schema::hasColumn('users', 'avatar_url')) {
            Schema::table('users', function (Blueprint $table) {
                $table->string('avatar_url')->nullable();
            });
        }

        Schema::table('users', function (Blueprint $table) {
            // Stored normalised to E.164 (+8801XXXXXXXXX). Postgres allows many NULLs in a unique index.
            $table->unique('phone');

            // OTP verification comes later (decision Q2); the column is not enforced yet.
            $table->timestamp('phone_verified_at')->nullable();

            $table->string('division')->nullable();
            $table->string('district')->nullable();
            $table->string('upazila')->nullable();
            $table->string('address_line')->nullable();

            $table->string('avatar_public_id')->nullable();

            $table->boolean('show_phone_on_listings')->default(false);

            // Kept up to date by the model when the required fields change (BE-1.3).
            $table->timestamp('profile_completed_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropUnique(['phone']);
            $table->dropColumn([
                'phone_verified_at',
                'division',
                'district',
                'upazila',
                'address_line',
                'avatar_public_id',
                'show_phone_on_listings',
                'profile_completed_at',
            ]);
        });

        if (Schema::hasColumn('users', 'avatar_url') && ! Schema::hasColumn('users', 'profile_picture_url')) {
            Schema::table('users', function (Blueprint $table) {
                $table->renameColumn('avatar_url', 'profile_picture_url');
            });
        }
    }
};
