<?php

namespace App\Http\Controllers;

use App\Enums\EquipmentCategory;
use App\Enums\EquipmentCondition;
use App\Enums\EquipmentListingType;
use App\Enums\ProduceCategory;
use App\Enums\ProduceUnit;
use Illuminate\Http\JsonResponse;

/**
 * Read-only reference data, so the frontend doesn't have to hardcode it.
 */
class MetaController extends Controller
{
    public function marketplace(): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => [
                'produce' => [
                    'categories' => ProduceCategory::options(),
                    'units' => ProduceUnit::options(),
                    'max_days_since_harvest' => config('marketplace.produce.max_days_since_harvest'),
                ],
                'equipment' => [
                    'categories' => EquipmentCategory::options(),
                    'types' => EquipmentListingType::options(),
                    'conditions' => EquipmentCondition::options(),
                    'max_age_years' => config('marketplace.equipment.max_age_years'),
                ],
                'images' => config('marketplace.images'),
                'price' => config('marketplace.price'),
            ],
        ]);
    }
}
