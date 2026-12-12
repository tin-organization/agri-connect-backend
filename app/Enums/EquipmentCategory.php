<?php

namespace App\Enums;

enum EquipmentCategory: string
{
    use HasValues;

    case TRACTOR = 'tractor';
    case HARVESTER = 'harvester';
    case TILLAGE = 'tillage';
    case SEEDING = 'seeding';
    case IRRIGATION = 'irrigation';
}
