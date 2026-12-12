<?php

use App\Support\Nid;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * NID encryption, step 2 of 2 (backend plan §1.2, BE-1.2.6): drop the plain `nid` column.
 *
 * Written after the owner ran `profile:encrypt-nids` (2026-12-12: 1 plain NID, 1 encrypted, verified).
 *
 * Safety: code that still writes plain NIDs (the deployed `dev` branch) may have added one since the
 * backfill. Before dropping, any plain NID without a hash is encrypted here, the same way
 * `User::setNid()` does it. If that hits a duplicate hash, the migration stops and nothing is dropped.
 *
 * down() re-creates the column and fills it by decrypting `nid_encrypted` (needs the same APP_KEY).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('users', 'nid')) {
            return;
        }

        DB::transaction(function () {
            $rows = DB::table('users')
                ->whereNotNull('nid')
                ->where('nid', '!=', '')
                ->whereNull('nid_hash')
                ->select('id', 'nid')
                ->get();

            foreach ($rows as $row) {
                $digits = Nid::normalize($row->nid);

                if ($digits === '') {
                    throw new RuntimeException("User {$row->id} has a plain NID with no digits. Fix it before dropping the column.");
                }

                // Same storage as User::setNid(): the `encrypted` cast uses Crypt::encryptString().
                DB::table('users')->where('id', $row->id)->update([
                    'nid_encrypted' => Crypt::encryptString($digits),
                    'nid_hash' => Nid::hash($digits),   // unique index: a duplicate throws and rolls back
                    'nid_last4' => Nid::last4($digits),
                ]);
            }
        });

        Schema::table('users', function (Blueprint $table) {
            $table->dropUnique(['nid']);
            $table->dropColumn('nid');
        });
    }

    public function down(): void
    {
        if (Schema::hasColumn('users', 'nid')) {
            return;
        }

        Schema::table('users', function (Blueprint $table) {
            $table->string('nid')->nullable();
        });

        DB::table('users')->whereNotNull('nid_encrypted')->select('id', 'nid_encrypted')->orderBy('id')
            ->each(function ($row) {
                DB::table('users')->where('id', $row->id)->update([
                    'nid' => Crypt::decryptString($row->nid_encrypted),
                ]);
            });

        Schema::table('users', function (Blueprint $table) {
            $table->unique('nid');
        });
    }
};
