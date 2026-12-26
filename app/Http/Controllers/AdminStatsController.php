<?php

namespace App\Http\Controllers;

use App\Services\Admin\StatsService;
use Illuminate\Http\JsonResponse;

/**
 * Admin dashboard stats (BE-9.2, backend plan §3.15, decision AD2).
 * Route in routes/admin.php behind `user.jwt` + `admin`.
 */
class AdminStatsController extends Controller
{
    /** GET /api/admin/stats */
    public function show(StatsService $stats): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => $stats->dashboard(),
        ]);
    }
}
