<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * BE-9.1 (backend plan §3.15, decision AD5): the contact-reveal log. One row per successful
 * phone reveal through GET /listings/{type}/{id}/contact (no phone number is stored).
 * The seller dashboard (later) will read this table for seller-facing counts.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('contact_reveals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('viewer_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('seller_id')->constrained('users')->cascadeOnDelete();
            $table->string('listing_type');
            $table->unsignedBigInteger('listing_id');
            $table->timestamp('created_at')->nullable();

            $table->index('viewer_id');
            $table->index('seller_id');
            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('contact_reveals');
    }
};
