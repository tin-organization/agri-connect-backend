<?php

namespace App\Enums;

/**
 * The admin's decision on a report (BE-5.6, backend plan §3.10, decision MOD4).
 */
enum ReportDecision: string
{
    use HasValues;

    case NO_ACTION = 'no_action';
    case REMOVE_CONTENT = 'remove_content';
    case WARN_USER = 'warn_user';
    case SUSPEND_USER = 'suspend_user';
}
