<?php

use App\Enums\ReportReason;

/*
 * Moderation settings (Phase 5, backend plan §3.10, decisions BL1 and MOD1–MOD4).
 * The frontend keeps the same values in src/constants (keep them in step).
 */
return [

    // `GET /api/blocks`: blocked users per page (query `per_page`, capped).
    'blocks' => [
        'per_page' => 20,
        'max_per_page' => 50,
    ],

    'reports' => [
        // Report reasons; the same list is mirrored in the frontend constants.
        'reasons' => ReportReason::values(),
        'details_max' => 1000,
        'message_text_max' => 5000,
        // POST /api/reports rate limit per user (BE-5.4.2).
        'per_hour' => 10,
        // Admin decision note (BE-5.6.2).
        'decision_note_max' => 1000,
    ],

    // GET /api/admin/reports: page size (query `per_page`, capped) (BE-5.6.1).
    'admin_reports' => [
        'per_page' => 20,
        'max_per_page' => 50,
    ],

    /*
     * AI moderation check (BE-5.5, decision MOD2): Gemini API through its OpenAI-compatible
     * chat-completions endpoint. Text only; advisory only (an admin always decides).
     * The key is config('services.gemini.key') (GEMINI_API_KEY).
     */
    'ai' => [
        'endpoint' => env('GEMINI_MODERATION_ENDPOINT', 'https://generativelanguage.googleapis.com/v1beta/openai/chat/completions'),
        'model' => env('GEMINI_MODERATION_MODEL', 'gemini-2.5-flash'),
        'timeout' => (int) env('GEMINI_MODERATION_TIMEOUT', 20),
    ],

];
