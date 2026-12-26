<?php

/*
 * Admin panel settings (Phase 9, backend plan §3.15, decision AD1).
 * The frontend mirrors the same values in src/constants/admin.js (keep them in step).
 */
return [

    // Admin lists (users, content, contact reveals, actions): page size (query `per_page`, capped).
    'per_page' => 20,
    'max_per_page' => 50,

    // Optional reason on direct admin actions (suspend/unsuspend, content delete).
    'reason_max' => 500,

    // Dashboard stats: days in the zero-filled series and 30-day counts.
    'stats_days' => 30,

    // Contact reveals summary: how many top viewers / top sellers.
    'top_limit' => 5,

];
