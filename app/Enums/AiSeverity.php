<?php

namespace App\Enums;

/**
 * Severity the AI moderation check assigns to a report (BE-5.5, backend plan §3.10).
 */
enum AiSeverity: string
{
    use HasValues;

    case LOW = 'low';
    case MEDIUM = 'medium';
    case HIGH = 'high';
}
