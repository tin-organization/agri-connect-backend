<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * JWTs are stateless and were never stored (the column was not fillable, so it
 * stayed empty). Dropping it removes any chance of tokens leaking from the DB.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('users', 'jwt_token')) {
            Schema::table('users', function (Blueprint $table) {
                $table->dropColumn('jwt_token');
            });
        }
    }

    public function down(): void
    {
        if (! Schema::hasColumn('users', 'jwt_token')) {
            Schema::table('users', function (Blueprint $table) {
                $table->text('jwt_token')->nullable();
            });
        }
    }
};
