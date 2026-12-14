<?php

namespace App\Http\Controllers;

use App\Http\Resources\BlogResource;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use App\Models\Blog;
use App\Models\User;
use CloudinaryLabs\CloudinaryLaravel\Facades\Cloudinary;
use Illuminate\Support\Facades\Auth;


class BlogController extends Controller
{
    // List all blogs with pagination and filtering
    public function index(Request $request)
    {

        $query = Blog::with('user.avatar'); // eager load user


        if ($request->filled('category')) {
            $query->where('category', $request->category);
        }

        if ($request->filled('search')) {
            $query->where(function ($q) use ($request) {
                $q->where('title', 'like', "%{$request->search}%")
                  ->orWhere('description', 'like', "%{$request->search}%")
                  ->orWhereHas('user', function ($uq) use ($request) {
                      $uq->where('name', 'like', "%{$request->search}%");
                  });
            });
        }

        if ($request->filled('user_id')) {
            $query->where('user_id', $request->user_id);
        }


        $blogs = $query->latest()->paginate($request->get('per_page', 10))
            ->through(fn ($blog) => new BlogResource($blog));

        return response()->json($blogs);
    }

    // Show single blog
    public function show($id)
    {

        $blog = Blog::with('user.avatar')->findOrFail($id);

        return response()->json(new BlogResource($blog));
    }

    // Create new blog
    public function store(Request $request)
    {
        $validated = $request->validate([
            'title' => 'required|string|max:255',
            'description' => 'required|string|min:10',
            'category' => 'required|in:Market Update,Farming Tips,Policy Update,Weather Update,Disease Alert',


            'image' => 'required|image|mimes:jpeg,png,jpg,webp|max:2048',
        ]);

        $uploaded = Cloudinary::upload(
            $request->file('image')->getRealPath(),
            ['folder' => env('CLOUDINARY_UPLOAD_BLOG', 'blogs')]
        );

        $validated['image_url'] = $uploaded->getSecurePath();
        $validated['public_id'] = $uploaded->getPublicId();

        $validated['user_id'] = Auth::id(); // set logged in user as author
        $validated['blogger_name'] = Auth::user()->name; // set blogger name


        $blog = Blog::create($validated);

        return response()->json([
            'message' => 'Blog created successfully!',
            'data' => new BlogResource($blog->load('user.avatar'))

        ], 201);
    }

    // Update blog
    public function update(Request $request, $id)
    {
        $blog = Blog::findOrFail($id);

        // Only the author may edit (checked before validation and any upload)
        if ($refusal = $this->refuseUnlessAuthor($blog, 'update')) {
            return $refusal;
        }

        $validated = $request->validate([
            'title' => 'sometimes|string|max:255',
            'description' => 'sometimes|string|min:10',
            'category' => 'sometimes|in:Market Update,Farming Tips,Policy Update,Weather Update,Disease Alert',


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

            'data' => new BlogResource($blog->fresh()->load('user.avatar'))

        ]);
    }

    // Delete blog
    public function destroy($id)
    {
        $blog = Blog::findOrFail($id);

        // Only the author may delete (checked before the image is removed)
        if ($refusal = $this->refuseUnlessAuthor($blog, 'delete')) {
            return $refusal;
        }

        if ($blog->public_id) {
            Cloudinary::destroy($blog->public_id);
        }

        $blog->delete();

        return response()->json(['message' => 'Blog deleted successfully!']);
    }

    /** 403 unless the logged-in user wrote the blog; null when they did. */
    private function refuseUnlessAuthor(Blog $blog, string $action): ?JsonResponse
    {
        if ((int) $blog->user_id === (int) Auth::id()) {
            return null;
        }

        $error = "Unauthorized. You can only {$action} your own blogs.";

        return response()->json(['success' => false, 'error' => $error, 'message' => $error], 403);
    }

    // Blogs by category
    public function getByCategory($category)
    {

        $blogs = Blog::with('user.avatar')->where('category', $category)->latest()->paginate(10)
            ->through(fn ($blog) => new BlogResource($blog));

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

        $blogs = Blog::with('user.avatar')->latest()->limit($limit)->get();

        return response()->json(BlogResource::collection($blogs));
    }
}
