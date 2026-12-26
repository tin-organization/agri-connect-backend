<?php

namespace App\Enums;

/**
 * Blog post categories (mirrors the fixed list in BlogController; admin category filter,
 * BE-9.4). Frontend keeps the same values in its blog constants.
 */
enum BlogCategory: string
{
    use HasValues;

    case MARKET_UPDATE = 'Market Update';
    case FARMING_TIPS = 'Farming Tips';
    case POLICY_UPDATE = 'Policy Update';
    case WEATHER_UPDATE = 'Weather Update';
    case DISEASE_ALERT = 'Disease Alert';
}
