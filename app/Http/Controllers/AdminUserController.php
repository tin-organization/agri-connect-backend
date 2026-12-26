<?php

namespace App\Http\Controllers;

use App\Http\Requests\Admin\ListAdminUsersRequest;
use App\Http\Requests\Admin\SuspendUserRequest;
use App\Http\Resources\AdminUserResource;
use App\Models\User;
use App\Services\Admin\AdminUserService;
use Illuminate\Http\JsonResponse;

/**
 * Admin users (BE-9.3, backend plan §3.15, decision AD3): list/search/filter, detail and
 * direct suspend/unsuspend with report cascade + audit log.
 * Routes in routes/admin.php behind `user.jwt` + `admin`.
 */
class AdminUserController extends Controller
{
    /** GET /api/admin/users?search=&role=&suspended=&per_page=&page= */
    public function index(ListAdminUsersRequest $request): JsonResponse
    {
        $default = (int) config('admin.per_page');
        $max = (int) config('admin.max_per_page');
        $filters = $request->validated();
        $perPage = max(1, min((int) ($filters['per_page'] ?? $default), $max));
        $page = (int) ($filters['page'] ?? 1);

        $query = User::query()
            ->with('avatar')
            ->withCount(AdminUserResource::COUNT_RELATIONS)
            ->orderByDesc('created_at')
            ->orderByDesc('id');

        if (! empty($filters['search'])) {
            $term = '%'.mb_strtolower($filters['search']).'%';
            $query->where(function ($query) use ($term) {
                $query->whereRaw('LOWER(name) LIKE ?', [$term])
                    ->orWhereRaw('LOWER(email) LIKE ?', [$term]);
            });
        }

        if (! empty($filters['role'])) {
            $query->where('role', $filters['role']);
        }

        // "0" is a real filter value, so check presence instead of empty().
        if (isset($filters['suspended'])) {
            if ($filters['suspended'] === '1') {
                $query->whereNotNull('suspended_at');
            } else {
                $query->whereNull('suspended_at');
            }
        }

        $users = $query->paginate($perPage, ['*'], 'page', $page);

        return response()->json([
            'success' => true,
            'data' => AdminUserResource::collection($users->getCollection()),
            'pagination' => [
                'current_page' => $users->currentPage(),
                'per_page' => $users->perPage(),
                'total' => $users->total(),
                'last_page' => $users->lastPage(),
            ],
        ]);
    }

    /** GET /api/admin/users/{id} */
    public function show(int $id, AdminUserService $users): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => new AdminUserResource($users->find($id)),
        ]);
    }

    /** POST /api/admin/users/{id}/suspend { reason? } */
    public function suspend(int $id, SuspendUserRequest $request, AdminUserService $users): JsonResponse
    {
        $result = $users->suspend($id, auth()->user(), $request->validated('reason'));

        return response()->json([
            'success' => true,
            'data' => new AdminUserResource($result['user']),
            'cascade' => $result['cascade'],
        ]);
    }

    /** POST /api/admin/users/{id}/unsuspend */
    public function unsuspend(int $id, AdminUserService $users): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => new AdminUserResource($users->unsuspend($id, auth()->user())),
        ]);
    }
}
