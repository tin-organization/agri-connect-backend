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
        Schema::create('equipment', function (Blueprint $table) {
            $table->id();
            $table->string('title');
            $table->string('image_urls'); 
            $table->string('category');              // Tractor, Harvester, etc.
            $table->string('type');                  // For rent, For sale
            $table->string('condition');             // New, Like New, Used, For Parts
            $table->text('description')->nullable();
            $table->decimal('price', 10, 2)->nullable();
            $table->string('location');
            $table->date('manufacturing_date')->nullable();
            $table->foreignId('user_id')->constrained()->onDelete('cascade');
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('equipment');
    }
};
