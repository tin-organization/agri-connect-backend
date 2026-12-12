<?php

namespace App\Http\Controllers;

use App\Support\Locations;
use Illuminate\Http\JsonResponse;

/**
 * GET /api/locations (public): divisions → districts → upazilas, for the address dropdowns.
 *
 * { success: true, data: [ { name, bn_name, code, districts: [ { name, bn_name, code,
 *   upazilas: [ { name, bn_name, code } ] } ] } ] }
 *
 * Save the English `name`; `bn_name` is for display.
 */
class LocationController extends Controller
{
    public function index(): JsonResponse
    {
        return response()
            ->json(['success' => true, 'data' => Locations::tree()])
            ->setPublic()
            ->setMaxAge(86400);
    }
}
