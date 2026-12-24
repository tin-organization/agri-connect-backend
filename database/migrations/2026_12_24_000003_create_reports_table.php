<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * BE-5.4 (backend plan §3.10, decisions MOD1–MOD4): one polymorphic reports table for messages,
 * listings (produce/equipment) and blog posts, with the content snapshot taken at report time,
 * the AI review result and the admin's decision.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('reports', function (Blueprint $table) {
            $table->id();
            $table->foreignId('reporter_id')->constrained('users')->cascadeOnDelete();
            $table->string('reportable_type');
            $table->unsignedBigInteger('reportable_id');
            $table->foreignId('reported_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('reason');
            $table->text('details')->nullable();
            $table->json('snapshot');
            $table->string('snapshot_hash', 64);
            $table->string('status')->default('pending_ai');
            $table->json('ai_report')->nullable();
            $table->string('ai_model')->nullable();
            $table->timestamp('ai_checked_at')->nullable();
            $table->string('decision')->nullable();
            $table->text('decision_note')->nullable();
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->timestamps();

            $table->index(['reportable_type', 'reportable_id']);
            $table->index(['reportable_type', 'reportable_id', 'snapshot_hash']);
            $table->index(['reporter_id', 'reportable_type', 'reportable_id']);
            $table->index('status');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('reports');
    }
};
