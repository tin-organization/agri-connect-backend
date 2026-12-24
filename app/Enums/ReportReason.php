<?php

namespace App\Enums;

/**
 * Why a user reported content (BE-5.4, backend plan §3.10, decision MOD1).
 * Mirrored in the frontend constants (keep in step).
 */
enum ReportReason: string
{
    use HasValues;

    case SPAM = 'spam';
    case SCAM_FRAUD = 'scam_fraud';
    case HARASSMENT_ABUSE = 'harassment_abuse';
    case FAKE_MISLEADING = 'fake_misleading';
    case PROHIBITED_ITEM = 'prohibited_item';
    case INAPPROPRIATE_CONTENT = 'inappropriate_content';
    case OTHER = 'other';
}
