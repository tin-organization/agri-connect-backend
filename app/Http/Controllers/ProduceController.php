<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\PaginatesListings;
use App\Http\Controllers\Concerns\FindsSimilarListings;
use App\Http\Requests\Produce\StoreProduceRequest;
use App\Http\Requests\Produce\UpdateProduceRequest;
use App\Http\Resources\ProduceResource;
use App\Models\Produce;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Validator;
use CloudinaryLabs\CloudinaryLaravel\Facades\Cloudinary;
use Illuminate\Support\Facades\DB;


class ProduceController extends Controller
{
    use PaginatesListings;
    use FindsSimilarListings;

    /**
     * Display a listing of the resource.
     */
    public function index(Request $request): JsonResponse
    {
        try {
            $query = Produce::with('user.avatar')->available();

            // Filter by category
            if ($request->filled('category')) {
                $query->byCategory($request->category);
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
            $produce = $query->paginate($this->perPage($request));

            return response()->json([
                'success' => true,
                'data' => ProduceResource::collection($produce->items()),
                'pagination' => [
                    'current_page' => $produce->currentPage(),
                    'per_page' => $produce->perPage(),
                    'total' => $produce->total(),
                    'last_page' => $produce->lastPage(),
                ]
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'error' => 'Failed to fetch produces',
                'message' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(StoreProduceRequest $request): JsonResponse
    {
        try {

            $uploadedUrls = [];
            if ($request->hasFile('images')) {
                foreach ($request->file('images') as $image) {
                    $uploadedFileUrl = cloudinary()->upload(
                        $image->getRealPath(),
                        ['folder' => 'produces']
                    )->getSecurePath();

                    $uploadedUrls[] = $uploadedFileUrl;
                }
            }

            $produce = Produce::create([
                'title' => $request->title,
                'image_urls' => $uploadedUrls,
                'description' => $request->description,
                'category' => $request->category,
                'price' => $request->price,
                'unit' => $request->unit,
                'available_units_left' => $request->available_units_left,
                'location' => $request->location,
                'harvest_date' => $request->harvest_date,
                'user_id' => auth()->id(),
            ]);

            return response()->json([
                'success' => true,
                'message' => 'Produce created successfully',
                'data' => new ProduceResource($produce->load('user.avatar'))
            ], 201);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'error' => 'Failed to create produce',
                'message' => $e->getMessage()
            ], 500);
        }
    }


    /**
     * Display the specified resource.
     */
    public function show(Produce $produce): JsonResponse
    {
        try {
            return response()->json([
                'success' => true,
                'data' => new ProduceResource($produce->load('user.avatar'))
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'error' => 'Failed to fetch produce',
                'message' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Similar produce for the details page (BE-2.2): same category, available only, same district first, newest.
     */
    public function similar(Produce $produce): JsonResponse
    {
        $produce->loadMissing('user');

        return response()->json([
            'success' => true,
            'data' => ProduceResource::collection($this->similarListings(Produce::available(), $produce)),
        ]);
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(UpdateProduceRequest $request, Produce $produce): JsonResponse
    {
        try {
            // Only the owner may update
            if ($produce->user_id !== (int) auth()->id()) {
                return response()->json([
                    'success' => false,
                    'error' => 'Unauthorized. You can only update your own produce.'
                ], 403);
            }

            $produce->update($request->validated());

            return response()->json([
                'success' => true,
                'message' => 'Produce updated successfully',
                'data' => new ProduceResource($produce->fresh()->load('user.avatar'))
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'error' => 'Failed to update produce',
                'message' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(Produce $produce): JsonResponse
    {
        try {
            // Check ownership
            if ($produce->user_id !== (int) auth()->id()) {
                return response()->json([
                    'success' => false,
                    'error' => 'Unauthorized. You can only delete your own produce.'
                ], 403);
            }

            $produce->delete();

            return response()->json([
                'success' => true,
                'message' => 'Produce deleted successfully'
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'error' => 'Failed to delete produce',
                'message' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Get produces by authenticated user.
     */
    public function myProduces(Request $request): JsonResponse
    {
        try {
            $query = Produce::where('user_id', auth()->id())->with('user.avatar');

            // Filter by category
            if ($request->filled('category')) {
                $query->byCategory($request->category);
            }

            // Search by title
            if ($request->filled('search')) {
                $query->where('title', 'like', '%' . $request->search . '%');
            }

            $this->applySorting($query, $request);
            $produce = $query->paginate($this->perPage($request));

            return response()->json([
                'success' => true,
                'data' => ProduceResource::collection($produce->items()),
                'pagination' => [
                    'current_page' => $produce->currentPage(),
                    'per_page' => $produce->perPage(),
                    'total' => $produce->total(),
                    'last_page' => $produce->lastPage(),
                ]
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'error' => 'Failed to fetch your produces',
                'message' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Add images to existing produce.
     */
    public function addImages(Request $request, Produce $produce): JsonResponse
    {
        try {
            // Ownership check
            if ($produce->user_id !== auth()->id()) {
                return response()->json([
                    'success' => false,
                    'error' => 'Unauthorized. You can only modify your own produce.'
                ], 403);
            }

            $validator = Validator::make($request->all(), [
                'images' => 'required|array|min:1|max:5',
                'images.*' => 'image|mimes:jpeg,png,jpg,gif,webp|max:5120',
            ]);

            if ($validator->fails()) {
                return response()->json([
                    'success' => false,
                    'error' => 'Validation failed',
                    'errors' => $validator->errors()
                ], 422);
            }

            $currentImages = $produce->image_urls ?? [];
            if (count($currentImages) + count($request->file('images')) > 5) {
                return response()->json([
                    'success' => false,
                    'error' => 'You can only have a maximum of 5 images per produce.'
                ], 422);
            }

            foreach ($request->file('images') as $image) {
                $uploadedFileUrl = cloudinary()->upload(
                    $image->getRealPath(),
                    ['folder' => 'produces']
                )->getSecurePath();

                $currentImages[] = $uploadedFileUrl;
            }

            $produce->update(['image_urls' => $currentImages]);

            return response()->json([
                'success' => true,
                'message' => 'Images added successfully',
                'data' => new ProduceResource($produce->fresh()->load('user.avatar'))
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'error' => 'Failed to add images',
                'message' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Remove images from existing produce.
     */
    public function removeImages(Request $request, Produce $produce): JsonResponse
    {
        try {
            // Ownership check
            if ($produce->user_id !== auth()->id()) {
                return response()->json([
                    'success' => false,
                    'error' => 'Unauthorized. You can only modify your own produce.'
                ], 403);
            }

            $validator = Validator::make($request->all(), [
                'image_urls' => 'required|array|min:1',
                'image_urls.*' => 'url'
            ]);

            if ($validator->fails()) {
                return response()->json([
                    'success' => false,
                    'error' => 'Validation failed',
                    'errors' => $validator->errors()
                ], 422);
            }

            $currentImages = $produce->image_urls ?? [];
            $toRemove = $request->image_urls;

            // Filter out removed images
            $newImages = array_values(array_diff($currentImages, $toRemove));

            $produce->update(['image_urls' => $newImages]);

            return response()->json([
                'success' => true,
                'message' => 'Images removed successfully',
                'data' => new ProduceResource($produce->fresh()->load('user.avatar'))
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'error' => 'Failed to remove images',
                'message' => $e->getMessage()
            ], 500);
        }
    }
}
