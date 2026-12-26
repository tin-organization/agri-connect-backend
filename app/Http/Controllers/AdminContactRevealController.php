<?php

namespace App\Http\Controllers;

use App\Http\Requests\Admin\ContactRevealSummaryRequest;
use App\Http\Requests\Admin\ListAdminContactRevealsRequest;
use App\Http\Resources\AdminContactRevealResource;
use App\Http\Resources\UserPublicResource;
use App\Models\ContactReveal;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Admin contact-reveal log (BE-9.5.2, backend plan §3.15, decision AD5): the paginated list
 * with filters, and the period summary with top viewers / top sellers (anti-harvesting signal).
 * Routes in routes/admin.php behind `user.jwt` + `admin`.
 */
class AdminContactRevealController extends Controller
{
    /** GET /api/admin/contact-reveals?viewer_id=&seller_id=&type=&from=&to=&per_page=&page= */
    public function index(ListAdminContactRevealsRequest $request): JsonResponse
    {
        $default = (int) config('admin.per_page');
        $max = (int) config('admin.max_per_page');
        $filters = $request->validated();
        $perPage = max(1, min((int) ($filters['per_page'] ?? $default), $max));
        $page = (int) ($filters['page'] ?? 1);

        $query = ContactReveal::query()
            ->with(['viewer.avatar', 'seller.avatar'])
            ->orderByDesc('created_at')
            ->orderByDesc('id');

        if (! empty($filters['viewer_id'])) {
            $query->where('viewer_id', (int) $filters['viewer_id']);
        }

        if (! empty($filters['seller_id'])) {
            $query->where('seller_id', (int) $filters['seller_id']);
        }

        if (! empty($filters['type'])) {
            $query->where('listing_type', $filters['type']);
        }

        // from/to are inclusive calendar days in the app timezone.
        if (! empty($filters['from'])) {
            $query->where('created_at', '>=', Carbon::parse($filters['from'])->startOfDay());
        }

        if (! empty($filters['to'])) {
            $query->where('created_at', '<=', Carbon::parse($filters['to'])->endOfDay());
        }

        $reveals = $query->paginate($perPage, ['*'], 'page', $page);

        return response()->json([
            'success' => true,
            'data' => AdminContactRevealResource::collection($reveals->getCollection()),
            'pagination' => [
                'current_page' => $reveals->currentPage(),
                'per_page' => $reveals->perPage(),
                'total' => $reveals->total(),
                'last_page' => $reveals->lastPage(),
            ],
        ]);
    }

    /**
     * GET /api/admin/contact-reveals/summary?days=30
     * Window: the last `days` calendar days inclusive of today (app timezone), ending now —
     * the same window convention as GET /api/admin/stats (decision AD2).
     */
    public function summary(ContactRevealSummaryRequest $request): JsonResponse
    {
        $days = (int) ($request->validated('days') ?? config('admin.stats_days'));
        $limit = (int) config('admin.top_limit');
        $now = now();
        $start = $now->copy()->startOfDay()->subDays(max(1, $days) - 1);

        $total = ContactReveal::query()
            ->whereBetween('created_at', [$start, $now])
            ->count();

        return response()->json([
            'success' => true,
            'data' => [
                'days' => $days,
                'total' => $total,
                'top_viewers' => $this->topUsers('viewer_id', $start, $now, $limit, $request),
                'top_sellers' => $this->topUsers('seller_id', $start, $now, $limit, $request),
            ],
        ]);
    }

    /** @return list<array{user: array<string, mixed>, count: int}> */
    private function topUsers(string $column, Carbon $start, Carbon $now, int $limit, Request $request): array
    {
        $rows = DB::table('contact_reveals')
            ->selectRaw("{$column} as user_id, COUNT(*) as total")
            ->whereBetween('created_at', [$start, $now])
            ->groupBy($column)
            ->orderByDesc('total')
            ->orderBy('user_id')
            ->limit($limit)
            ->pluck('total', 'user_id');

        if ($rows->isEmpty()) {
            return [];
        }

        $users = User::query()
            ->with('avatar')
            ->whereIn('id', $rows->keys()->all())
            ->get()
            ->keyBy('id');

        $top = [];
        foreach ($rows as $userId => $count) {
            $user = $users->get($userId);

            if ($user === null) {
                continue;
            }

            $top[] = [
                'user' => (new UserPublicResource($user))->resolve($request),
                'count' => (int) $count,
            ];
        }

        return $top;
    }
}
