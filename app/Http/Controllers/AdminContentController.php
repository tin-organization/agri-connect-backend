<?php

namespace App\Http\Controllers;

use App\Enums\AdminActionType;
use App\Exceptions\ModerationException;
use App\Http\Requests\Admin\DeleteAdminContentRequest;
use App\Http\Requests\Admin\ListAdminBlogRequest;
use App\Http\Requests\Admin\ListAdminEquipmentRequest;
use App\Http\Requests\Admin\ListAdminProducesRequest;
use App\Http\Resources\AdminBlogResource;
use App\Http\Resources\AdminEquipmentResource;
use App\Http\Resources\AdminProduceResource;
use App\Models\AdminAction;
use App\Models\Blog;
use App\Models\Equipment;
use App\Models\Produce;
use App\Models\User;
use App\Services\Admin\AuditLogger;
use App\Services\ContentRemovalService;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

/**
 * Admin content lists and direct delete (BE-9.4, backend plan §3.15, decision AD4).
 * Deletion shares ContentRemovalService with the report `remove_content` decision; blog
 * images are destroyed best-effort after commit, listing photos stay (K2), existing report
 * snapshots remain, and every delete writes an `admin_actions` audit row.
 * Routes in routes/admin.php behind `user.jwt` + `admin`.
 */
class AdminContentController extends Controller
{
    public function __construct(
        private readonly ContentRemovalService $content,
        private readonly AuditLogger $audit,
    ) {
    }

    /** GET /api/admin/produces?search=&category=&per_page=&page= */
    public function produces(ListAdminProducesRequest $request): JsonResponse
    {
        $filters = $request->validated();

        $query = Produce::query()
            ->with('user.avatar')
            ->orderByDesc('created_at')
            ->orderByDesc('id');

        if (! empty($filters['search'])) {
            $term = '%'.mb_strtolower($filters['search']).'%';
            $query->whereRaw('LOWER(title) LIKE ?', [$term]);
        }

        if (! empty($filters['category'])) {
            $query->where('category', $filters['category']);
        }

        $produces = $this->paginate($query, $filters);

        return $this->listResponse(AdminProduceResource::collection($produces->getCollection()), $produces);
    }

    /** GET /api/admin/equipment?search=&category=&per_page=&page= */
    public function equipment(ListAdminEquipmentRequest $request): JsonResponse
    {
        $filters = $request->validated();

        $query = Equipment::query()
            ->with('user.avatar')
            ->orderByDesc('created_at')
            ->orderByDesc('id');

        if (! empty($filters['search'])) {
            $term = '%'.mb_strtolower($filters['search']).'%';
            $query->whereRaw('LOWER(title) LIKE ?', [$term]);
        }

        if (! empty($filters['category'])) {
            $query->where('category', $filters['category']);
        }

        $equipment = $this->paginate($query, $filters);

        return $this->listResponse(AdminEquipmentResource::collection($equipment->getCollection()), $equipment);
    }

    /** GET /api/admin/blog?search=&category=&per_page=&page= */
    public function blogs(ListAdminBlogRequest $request): JsonResponse
    {
        $filters = $request->validated();

        $query = Blog::query()
            ->with('user.avatar')
            ->orderByDesc('created_at')
            ->orderByDesc('id');

        if (! empty($filters['search'])) {
            $term = '%'.mb_strtolower($filters['search']).'%';
            $query->where(function ($query) use ($term) {
                $query->whereRaw('LOWER(title) LIKE ?', [$term])
                    ->orWhereRaw('LOWER(description) LIKE ?', [$term]);
            });
        }

        if (! empty($filters['category'])) {
            $query->where('category', $filters['category']);
        }

        $blogs = $this->paginate($query, $filters);

        return $this->listResponse(AdminBlogResource::collection($blogs->getCollection()), $blogs);
    }

    /** DELETE /api/admin/produces/{id} { reason? } */
    public function destroyProduce(int $id, DeleteAdminContentRequest $request): JsonResponse
    {
        return $this->destroy(
            $request,
            'produce',
            $id,
            AdminActionType::PRODUCE_DELETED,
            AdminAction::TARGET_PRODUCE,
            'LISTING_NOT_FOUND',
            'Listing not found.',
        );
    }

    /** DELETE /api/admin/equipment/{id} { reason? } */
    public function destroyEquipment(int $id, DeleteAdminContentRequest $request): JsonResponse
    {
        return $this->destroy(
            $request,
            'equipment',
            $id,
            AdminActionType::EQUIPMENT_DELETED,
            AdminAction::TARGET_EQUIPMENT,
            'LISTING_NOT_FOUND',
            'Listing not found.',
        );
    }

    /** DELETE /api/admin/blog/{id} { reason? } */
    public function destroyBlog(int $id, DeleteAdminContentRequest $request): JsonResponse
    {
        return $this->destroy(
            $request,
            'blog',
            $id,
            AdminActionType::BLOG_DELETED,
            AdminAction::TARGET_BLOG,
            'BLOG_NOT_FOUND',
            'Blog post not found.',
        );
    }

    /**
     * Delete one listing/blog row + write the audit row in one transaction, then destroy the
     * blog image on Cloudinary (best-effort) after commit.
     */
    private function destroy(
        DeleteAdminContentRequest $request,
        string $type,
        int $id,
        AdminActionType $action,
        string $targetType,
        string $notFoundCode,
        string $notFoundMessage,
    ): JsonResponse {
        $reason = $this->normalizeReason($request->validated('reason'));
        /** @var User $admin */
        $admin = auth()->user();

        $publicId = DB::transaction(function () use ($type, $id, $action, $targetType, $reason, $admin, $notFoundCode, $notFoundMessage) {
            $model = match ($type) {
                'produce' => Produce::query()->lockForUpdate()->find($id),
                'equipment' => Equipment::query()->lockForUpdate()->find($id),
                'blog' => Blog::query()->lockForUpdate()->find($id),
            };

            if (! $model) {
                throw new ModerationException($notFoundMessage, 404, $notFoundCode);
            }

            $title = (string) $model->title;
            $publicId = $this->content->remove($type, $id);

            $this->audit->record($admin, $action, $targetType, $id, $title, $reason);

            return $publicId;
        });

        $this->content->destroyBlogImage($publicId, [
            'admin_id' => $admin->id,
            'target_type' => $targetType,
            'target_id' => $id,
        ]);

        return response()->json(['success' => true]);
    }

    /** @param array<string, mixed> $filters */
    private function paginate(Builder $query, array $filters): LengthAwarePaginator
    {
        $default = (int) config('admin.per_page');
        $max = (int) config('admin.max_per_page');
        $perPage = max(1, min((int) ($filters['per_page'] ?? $default), $max));
        $page = (int) ($filters['page'] ?? 1);

        return $query->paginate($perPage, ['*'], 'page', $page);
    }

    private function listResponse(mixed $data, LengthAwarePaginator $paginator): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => $data,
            'pagination' => [
                'current_page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'last_page' => $paginator->lastPage(),
            ],
        ]);
    }

    private function normalizeReason(?string $reason): ?string
    {
        if ($reason === null) {
            return null;
        }

        $reason = trim($reason);

        return $reason === '' ? null : $reason;
    }
}
