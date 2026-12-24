<?php

namespace App\Enums;

/**
 * Policy categories the AI moderation check may assign to a report (BE-5.5, backend plan §3.10).
 * Internal/admin-facing; the reporter never sees them.
 */
enum AiCategory: string
{
    use HasValues;

    case SPAM = 'spam';
    case SCAM_FRAUD = 'scam_fraud';
    case HARASSMENT_HATE = 'harassment_hate';
    case THREAT_VIOLENCE = 'threat_violence';
    case SEXUAL_CONTENT = 'sexual_content';
    case PROHIBITED_ITEM = 'prohibited_item';
    case FAKE_MISLEADING = 'fake_misleading';
    case PRIVACY_VIOLATION = 'privacy_violation';
    case OTHER = 'other';
}
