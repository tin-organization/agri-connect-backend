<?php

namespace App\Enums;

/**
 * What the AI moderation check concluded (BE-5.5, backend plan §3.10, decisions MOD2).
 * Advisory only: a manual admin decision is always required.
 */
enum AiVerdict: string
{
    use HasValues;

    case VIOLATION = 'violation';
    case UNCLEAR = 'unclear';
    case NO_VIOLATION = 'no_violation';
}
