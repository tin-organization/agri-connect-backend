<?php

namespace App\Enums;

/**
 * Report lifecycle (BE-5.4/BE-5.6, backend plan §3.10, decisions MOD2/MOD3).
 * `pending_ai → ai_reviewed | ai_failed`; `ai_failed → pending_ai` (recheck) or `resolved`;
 * `ai_reviewed → resolved`; `pending_ai → resolved` (admin override; a stale job result is discarded).
 */
enum ReportStatus: string
{
    use HasValues;

    case PENDING_AI = 'pending_ai';
    case AI_REVIEWED = 'ai_reviewed';
    case AI_FAILED = 'ai_failed';
    case RESOLVED = 'resolved';
}
