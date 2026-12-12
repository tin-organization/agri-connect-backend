<?php

namespace App\Enums;

enum EquipmentListingType: string
{
    use HasValues;

    case FOR_RENT = 'for rent';
    case FOR_SALE = 'for sale';
}
