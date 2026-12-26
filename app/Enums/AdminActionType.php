<?php

namespace App\Enums;

/**
 * Direct admin actions recorded in `admin_actions` (BE-9.1, backend plan §3.15, decision AD6).
 * Report decisions are not here: they stay on `reports`. Phase 10 adds its own values.
 */
enum AdminActionType: string
{
    use HasValues;

    case USER_SUSPENDED = 'user_suspended';
    case USER_UNSUSPENDED = 'user_unsuspended';
    case PRODUCE_DELETED = 'produce_deleted';
    case EQUIPMENT_DELETED = 'equipment_deleted';
    case BLOG_DELETED = 'blog_deleted';
}
