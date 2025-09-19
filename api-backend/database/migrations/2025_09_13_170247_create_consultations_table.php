<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('consultations', function (Blueprint $table) {
            $table->id();
            $table->string('crop_type');
            $table->string('issue_type');
            $table->text('problem_description');
            $table->string('title'); // AI generated title

            $table->text('recommendation'); // AI generated recommendation
            $table->foreignId('user_id')->constrained()->onDelete('cascade');//user who created the consultation

            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('consultations');
    }
};
