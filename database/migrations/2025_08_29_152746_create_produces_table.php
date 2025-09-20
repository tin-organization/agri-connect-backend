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
        Schema::create('produce', function (Blueprint $table) {
            $table->id();
            $table->string('title');
            $table->string('image_urls');
            $table->text('description');
            $table->string('category');
            $table->decimal('price', 10, 2);
            $table->string('unit');
            $table->integer('available_units_left')->default(0);
            $table->string('location');
            $table->date('harvest_date');
            $table->foreignId('user_id')->constrained()->onDelete('cascade');
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('produce');
    }
};