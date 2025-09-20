<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Equipment;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Validator;
use CloudinaryLabs\CloudinaryLaravel\Facades\Cloudinary;

class EquipmentController extends Controller
{
    /**
     * Display a listing of the resource.
     */
    public function index(Request $request): JsonResponse
    {
        try {
            $query = Equipment::with('user');

            // Filter by category
            if ($request->has('category')) {
                $query->byCategory($request->category);
            }

            // Filter by type (for rent/sale)
            if ($request->has('type')) {
                $query->byType($request->type);
            }

            // Filter by condition
            if ($request->has('condition')) {
                $query->byCondition($request->condition);
            }

            // Filter by location
            if ($request->has('location')) {
                $query->byLocation($request->location);
            }

            // Search by title
            if ($request->has('search')) {
                $query->where('title', 'like', '%' . $request->search . '%');
            }

            // Sort results
            $sortBy = $request->get('sort_by', 'created_at');
            $sortOrder = $request->get('sort_order', 'desc');
            $query->orderBy($sortBy, $sortOrder);

            // Paginate results
            $perPage = $request->get('per_page', 15);
            $equipment = $query->paginate($perPage);

            return response()->json([
                'success' => true,
                'data' => $equipment->items(),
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
    public function store(Request $request): JsonResponse
    {
        try {
            $validator = Validator::make($request->all(), [
                'title' => 'required|string|max:255',
                'category' => 'required|string|in:tractor,harvester,tillage,seeding,irrigation',
                'type' => 'required|string|in:for rent,for sale',
                'condition' => 'required|string|in:new,like new,used,for parts',
                'description' => 'required|string|min:10',
                'price' => 'required|numeric|min:0.01|max:999999.99',
                'location' => 'required|string|max:255',
                'manufacturing_date' => 'required|date|before_or_equal:today',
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
                'data' => $equipment->load('user')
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
                'data' => $equipment->load('user')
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
     * Update the specified resource in storage.
     */
    public function update(Request $request, Equipment $equipment): JsonResponse
    {
        try {
            if ($equipment->user_id !== auth()->id()) {
                return response()->json([
                    'success' => false,
                    'error' => 'Unauthorized. You can only update your own equipment.'
                ], 403);
            }

            $validator = Validator::make($request->all(), [
                'title' => 'sometimes|required|string|max:255',
                'category' => 'sometimes|required|string|in:Tractor,Harvester,Tillage Equipment,Seeding Equipment,Irrigation',
                'type' => 'sometimes|required|string|in:for rent,for sale',
                'condition' => 'sometimes|required|string|in:New,Like New,Used,For Parts',
                'description' => 'sometimes|required|string|min:10',
                'price' => 'sometimes|required|numeric|min:0.01|max:999999.99',
                'location' => 'sometimes|required|string|max:255',
                'manufacturing_date' => 'sometimes|required|date|before_or_equal:today',
                'images' => 'sometimes|array|min:1|max:5',
                'images.*' => 'image|mimes:jpeg,png,jpg,gif,webp|max:5120',
            ]);

            if ($validator->fails()) {
                return response()->json([
                    'success' => false,
                    'error' => 'Validation failed',
                    'errors' => $validator->errors()
                ], 422);
            }

            $updateData = $request->except('images');

            if ($request->hasFile('images')) {
                $uploadedUrls = $equipment->image_urls ?? [];
                foreach ($request->file('images') as $image) {
                    $uploadedFileUrl = cloudinary()->upload(
                        $image->getRealPath(),
                        ['folder' => 'equipment']
                    )->getSecurePath();

                    $uploadedUrls[] = $uploadedFileUrl;
                }
                $updateData['image_urls'] = $uploadedUrls;
            }

            $equipment->update($updateData);

            return response()->json([
                'success' => true,
                'message' => 'Equipment updated successfully',
                'data' => $equipment->fresh()->load('user')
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
            $query = Equipment::where('user_id', auth()->id())->with('user');

            // Filter by category
            if ($request->has('category')) {
                $query->byCategory($request->category);
            }

            // Filter by type
            if ($request->has('type')) {
                $query->byType($request->type);
            }

            // Filter by condition
            if ($request->has('condition')) {
                $query->byCondition($request->condition);
            }

            // Search by title
            if ($request->has('search')) {
                $query->where('title', 'like', '%' . $request->search . '%');
            }

            // Sort results
            $sortBy = $request->get('sort_by', 'created_at');
            $sortOrder = $request->get('sort_order', 'desc');
            $query->orderBy($sortBy, $sortOrder);

            // Paginate results
            $perPage = $request->get('per_page', 15);
            $equipment = $query->paginate($perPage);

            return response()->json([
                'success' => true,
                'data' => $equipment->items(),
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
