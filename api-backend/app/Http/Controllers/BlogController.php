<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Models\Blog;
use CloudinaryLabs\CloudinaryLaravel\Facades\Cloudinary;

class BlogController extends Controller
{
    // List all blogs with pagination and filtering
    public function index(Request $request)
    {
        $query = Blog::query();

        if ($request->filled('category')) {
            $query->where('category', $request->category);
        }

        if ($request->filled('search')) {
            $query->where(function ($q) use ($request) {
                $q->where('title', 'like', "%{$request->search}%")
                  ->orWhere('description', 'like', "%{$request->search}%")
                  ->orWhere('blogger_name', 'like', "%{$request->search}%");
            });
        }

        $blogs = $query->latest()->paginate($request->get('per_page', 10));

        return response()->json($blogs);
    }

    // Show single blog
    public function show($id)
    {
        $blog = Blog::findOrFail($id);
        return response()->json($blog);
    }

    // Create new blog
    public function store(Request $request)
    {
        $validated = $request->validate([
            'title' => 'required|string|max:255',
            'description' => 'required|string|min:10',
            'category' => 'required|in:Market Update,Farming Tips,Policy Update,Weather Update,Disease Alert',
            'blogger_name' => 'required|string|max:255',
            'image' => 'required|image|mimes:jpeg,png,jpg,webp|max:2048',
        ]);

        $uploaded = Cloudinary::upload(
            $request->file('image')->getRealPath(),
            ['folder' => env('CLOUDINARY_UPLOAD_BLOG', 'blogs')]
        );

        $validated['image_url'] = $uploaded->getSecurePath();
        $validated['public_id'] = $uploaded->getPublicId();

        $blog = Blog::create($validated);

        return response()->json([
            'message' => 'Blog created successfully!',
            'data' => $blog
        ], 201);
    }

    // Update blog
    public function update(Request $request, $id)
    {
        $blog = Blog::findOrFail($id);

        $validated = $request->validate([
            'title' => 'sometimes|string|max:255',
            'description' => 'sometimes|string|min:10',
            'category' => 'sometimes|in:Market Update,Farming Tips,Policy Update,Weather Update,Disease Alert',
            'blogger_name' => 'sometimes|string|max:255',
            'image' => 'nullable|image|mimes:jpeg,png,jpg,webp|max:2048',
        ]);

        if ($request->hasFile('image')) {
            if ($blog->public_id) {
                Cloudinary::destroy($blog->public_id);
            }
            $uploaded = Cloudinary::upload(
                $request->file('image')->getRealPath(),
                ['folder' => env('CLOUDINARY_UPLOAD_BLOG', 'blogs')]
            );
            $validated['image_url'] = $uploaded->getSecurePath();
            $validated['public_id'] = $uploaded->getPublicId();
        }

        $blog->update($validated);

        return response()->json([
            'message' => 'Blog updated successfully!',
            'data' => $blog->fresh()
        ]);
    }

    // Delete blog
    public function destroy($id)
    {
        $blog = Blog::findOrFail($id);

        if ($blog->public_id) {
            Cloudinary::destroy($blog->public_id);
        }

        $blog->delete();

        return response()->json(['message' => 'Blog deleted successfully!']);
    }

    // Blogs by category
    public function getByCategory($category)
    {
        $blogs = Blog::where('category', $category)->latest()->paginate(10);
        return response()->json($blogs);
    }

    // Categories with counts
    public function getCategories()
    {
        $categories = Blog::selectRaw('category, COUNT(*) as count')
                          ->groupBy('category')
                          ->get();
        return response()->json($categories);
    }

    // Recent blogs
    public function getRecent($limit = 5)
    {
        $blogs = Blog::latest()->limit($limit)->get();
        return response()->json($blogs);
    }
}
