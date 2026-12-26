<?php

namespace App\Http\Controllers;

use App\Http\Requests\Admin\ListAdminActionsRequest;
use App\Http\Resources\AdminActionResource;
use App\Models\AdminAction;
use Illuminate\Http\JsonResponse;

/**
 * Admin audit log (BE-9.6.1, backend plan §3.15, decision AD6): read-only list of direct
 * admin actions, newest first, optionally filtered by action and admin. Report decisions
 * stay audited on `reports`. Route in routes/admin.php behind `user.jwt` + `admin`.
 */
class AdminActionController extends Controller
{
    /** GET /api/admin/actions?action=&admin_id=&per_page=&page= */
    public function index(ListAdminActionsRequest $request): JsonResponse
    {
        $default = (int) config('admin.per_page');
        $max = (int) config('admin.max_per_page');
        $filters = $request->validated();
        $perPage = max(1, min((int) ($filters['per_page'] ?? $default), $max));
        $page = (int) ($filters['page'] ?? 1);

        $query = AdminAction::query()
            ->with('admin.avatar')
            ->orderByDesc('created_at')
            ->orderByDesc('id');

        if (! empty($filters['action'])) {
            $query->where('action', $filters['action']);
        }

        if (! empty($filters['admin_id'])) {
            $query->where('admin_id', (int) $filters['admin_id']);
        }

        $actions = $query->paginate($perPage, ['*'], 'page', $page);

        return response()->json([
            'success' => true,
            'data' => AdminActionResource::collection($actions->getCollection()),
            'pagination' => [
                'current_page' => $actions->currentPage(),
                'per_page' => $actions->perPage(),
                'total' => $actions->total(),
                'last_page' => $actions->lastPage(),
            ],
        ]);
    }
}
