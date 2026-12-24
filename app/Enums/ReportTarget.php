<?php

namespace App\Enums;

/**
 * What can be reported (BE-5.4, backend plan §3.10, decision MOD1).
 * Values match the morph map names in AppServiceProvider.
 */
enum ReportTarget: string
{
    use HasValues;

    case MESSAGE = 'message';
    case PRODUCE = 'produce';
    case EQUIPMENT = 'equipment';
    case BLOG = 'blog';
}
