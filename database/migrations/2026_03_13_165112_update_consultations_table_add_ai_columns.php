<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('consultations', function (Blueprint $table) {
            // Array of Cloudinary image URLs for the whole consultation
            $table->jsonb('image_urls')->nullable()->after('problem_description');

            // Full chat log — array of { role, text, image_urls?, timestamp }
            $table->jsonb('conversation_history')->nullable()->after('recommendation');

            // Track whether user has finished the consultation
            $table->enum('status', ['active', 'completed'])->default('active')->after('conversation_history');
        });
    }

    public function down(): void
    {
        Schema::table('consultations', function (Blueprint $table) {
            $table->dropColumn(['image_urls', 'conversation_history', 'status']);
        });
    }
};