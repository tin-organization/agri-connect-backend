<?php

/*
| Business rules for the produce and equipment marketplaces.
| The allowed category / unit / type / condition values live in app/Enums.
*/

return [

    'images' => [
        'max_count' => 5,
        'max_kb' => 5120, // 5 MB per image
        'mimes' => ['jpeg', 'png', 'jpg', 'gif', 'webp'],
    ],

    'produce' => [
        // Produce harvested longer ago than this can't be listed
        'max_days_since_harvest' => 30,
    ],

    'equipment' => [
        // Equipment manufactured longer ago than this can't be listed
        'max_age_years' => 20,
    ],

    'price' => [
        'min' => 0.01,
        'max' => 999999.99,
    ],

    // Phone reveal: GET /listings/{type}/{id}/contact, per user (BE-2.3)
    'contact_reveal' => [
        'per_hour' => 20,
    ],

    // "Similar listings" on the details pages (BE-2.2)
    'similar' => [
        'limit' => 6,
    ],

    'pagination' => [
        'default_per_page' => 15,
        'max_per_page' => 50,
        'sortable' => ['created_at', 'price', 'title'],
    ],

];
