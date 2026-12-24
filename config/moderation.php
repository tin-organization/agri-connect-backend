<?php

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

];
