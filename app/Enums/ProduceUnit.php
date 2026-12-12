<?php

namespace App\Enums;

enum ProduceUnit: string
{
    use HasValues;

    case KG = 'kg';
    case GRAMS = 'grams';
    case PIECES = 'pieces';
    case BUNCHES = 'bunches';
    case LITERS = 'liters';
}
