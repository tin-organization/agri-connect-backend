<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\PaginatesListings;
use App\Http\Controllers\Concerns\FindsSimilarListings;
use App\Http\Controllers\Concerns\UpdatesListingImages;
use App\Http\Requests\Equipment\StoreEquipmentRequest;
use App\Http\Requests\Equipment\UpdateEquipmentImagesRequest;
use App\Http\Requests\Equipment\UpdateEquipmentRequest;
use App\Http\Resources\EquipmentResource;
use App\Http\Resources\ListingResource;
use App\Http\Controllers\Controller;
use App\Models\Equipment;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Validator;
use CloudinaryLabs\CloudinaryLaravel\Facades\Cloudinary;

class EquipmentController extends Controller
{
    use PaginatesListings;
    use FindsSimilarListings;
    use UpdatesListingImages;

    /**
     * Display a listing of the resource.
     */
    public function index(Request $request): JsonResponse
    {
        try {
            $query = Equipment::with(ListingResource::WITH);

            // Filter by category
            if ($request->filled('category')) {
                $query->byCategory($request->category);
            }

            // Filter by type (for rent/sale)
            if ($request->filled('type')) {
                $query->byType($request->type);
            }

            // Filter by condition
            if ($request->filled('condition')) {
                $query->byCondition($request->condition);
            }

            // Filter by location
            if ($request->filled('location')) {
                $query->byLocation($request->location);
            }

            // Search by title
            if ($request->filled('search')) {
                $query->where('title', 'like', '%' . $request->search . '%');
            }

            $this->applySorting($query, $request);
            $equipment = $query->paginate($this->perPage($request));

            return response()->json([
                'success' => true,
                'data' => EquipmentResource::collection($equipment->items()),
                'pagination' => [
                    'current_page' => $equipment->currentPage(),
                    'per_page' => $equipment->perPage(),
                    'total' => $equipment->total(),
                    'last_page' => $equipment->lastPage(),
                ]
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'error' => 'Failed to fetch equipment',
                'message' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(StoreEquipmentRequest $request): JsonResponse
    {
        try {

            $uploadedUrls = [];
            if ($request->hasFile('images')) {
                foreach ($request->file('images') as $image) {
                    $uploadedFileUrl = cloudinary()->upload(
                        $image->getRealPath(),
                        ['folder' => 'equipment']
                    )->getSecurePath();

                    $uploadedUrls[] = $uploadedFileUrl;
                }
            }

            $equipment = Equipment::create([
                'title' => $request->title,
                'category' => $request->category,
                'type' => $request->type,
                'condition' => $request->condition,
                'description' => $request->description,
                'price' => $request->price,
                'location' => $request->location,
                'manufacturing_date' => $request->manufacturing_date,
                'user_id' => auth()->id(),
                'image_urls' => $uploadedUrls,
            ]);

            return response()->json([
                'success' => true,
                'message' => 'Equipment created successfully',
                'data' => new EquipmentResource($equipment->load(ListingResource::WITH))
            ], 201);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'error' => 'Failed to create equipment',
                'message' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Display the specified resource.
     */
    public function show(Equipment $equipment): JsonResponse
    {
        try {
            return response()->json([
                'success' => true,
                'data' => new EquipmentResource($equipment->load(ListingResource::WITH))
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'error' => 'Failed to fetch equipment',
                'message' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Similar equipment for the details page (BE-2.2): same category, same district first, newest.
     */
    public function similar(Equipment $equipment): JsonResponse
    {
        $equipment->loadMissing('user');

        return response()->json([
            'success' => true,
            'data' => EquipmentResource::collection($this->similarListings(Equipment::query(), $equipment)),
        ]);
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(UpdateEquipmentRequest $request, Equipment $equipment): JsonResponse
    {
        try {
            if ($equipment->user_id !== auth()->id()) {
                return response()->json([
                    'success' => false,
                    'error' => 'Unauthorized. You can only update your own equipment.'
                ], 403);
            }

            // Details only; photos change through updateImages (BE-2.4.4)
            $equipment->update($request->validated());

            return response()->json([
                'success' => true,
                'message' => 'Equipment updated successfully',
                'data' => new EquipmentResource($equipment->fresh()->load(ListingResource::WITH))
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'error' => 'Failed to update equipment',
                'message' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Set the photos of the user's own equipment (BE-2.4.4): keep some, add new ones.
     * Validation: UpdateEquipmentImagesRequest; the work: Concerns\UpdatesListingImages.
     */
    public function updateImages(UpdateEquipmentImagesRequest $request, Equipment $equipment): JsonResponse
    {
        if ($equipment->user_id !== auth()->id()) {
            return response()->json([
                'success' => false,
                'error' => 'Unauthorized. You can only modify your own equipment.',
            ], 403);
        }

        $this->replaceListingImages($request, 'equipment');

        return response()->json([
            'success' => true,
            'message' => 'Photos updated',
            'data' => new EquipmentResource($equipment->fresh()->load(ListingResource::WITH)),
        ]);
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(Equipment $equipment): JsonResponse
    {
        try {
            if ($equipment->user_id !== auth()->id()) {
                return response()->json([
                    'success' => false,
                    'error' => 'Unauthorized. You can only delete your own equipment.'
                ], 403);
            }

            $equipment->delete();

            return response()->json([
                'success' => true,
                'message' => 'Equipment deleted successfully'
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'error' => 'Failed to delete equipment',
                'message' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Get equipment by authenticated user.
     */
    public function myEquipment(Request $request): JsonResponse
    {
        try {
            $query = Equipment::where('user_id', auth()->id())->with(ListingResource::WITH);

            // Filter by category
            if ($request->filled('category')) {
                $query->byCategory($request->category);
            }

            // Filter by type
            if ($request->filled('type')) {
                $query->byType($request->type);
            }

            // Filter by condition
            if ($request->filled('condition')) {
                $query->byCondition($request->condition);
            }

            // Search by title
            if ($request->filled('search')) {
                $query->where('title', 'like', '%' . $request->search . '%');
            }

            $this->applySorting($query, $request);
            $equipment = $query->paginate($this->perPage($request));

            return response()->json([
                'success' => true,
                'data' => EquipmentResource::collection($equipment->items()),
                'pagination' => [
                    'current_page' => $equipment->currentPage(),
                    'per_page' => $equipment->perPage(),
                    'total' => $equipment->total(),
                    'last_page' => $equipment->lastPage(),
                ]
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'error' => 'Failed to fetch your equipment',
                'message' => $e->getMessage()
            ], 500);
        }
    }
}
