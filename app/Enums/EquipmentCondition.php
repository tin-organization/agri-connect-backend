<?php

namespace App\Enums;

enum EquipmentCondition: string
{
    use HasValues;

    case NEW = 'new';
    case LIKE_NEW = 'like new';
    case USED = 'used';
    case FOR_PARTS = 'for parts';
}
