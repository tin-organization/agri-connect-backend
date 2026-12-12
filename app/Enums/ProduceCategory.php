<?php

namespace App\Enums;

enum ProduceCategory: string
{
    use HasValues;

    case FRUITS = 'fruits';
    case VEGETABLES = 'vegetables';
    case GRAINS = 'grains';
    case HERBS = 'herbs';
    case DAIRY = 'dairy';
    case MEAT = 'meat';
}
