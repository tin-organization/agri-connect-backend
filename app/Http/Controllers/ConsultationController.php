<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use App\Models\Consultation;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class ConsultationController extends Controller
{
    // ─────────────────────────────────────────────────────────────────────────
    // AI CONFIG — OpenRouter
    // ─────────────────────────────────────────────────────────────────────────

    private string $aiModel = 'openrouter/auto';
    private string $aiApiUrl = 'https://openrouter.ai/api/v1/chat/completions';

    private string $systemInstruction = 'You are AgriConnect AI, an expert agricultural consultant with deep knowledge in crop diseases and 
    pest identification, weather and climate damage assessment, soil health, water management, and irrigation issues, nutrient deficiencies and 
    fertilization strategies, plant growth abnormalities and developmental issues, and organic and conventional farming practices. 
    When analyzing problems: identify the specific issue clearly, explain the likely cause(s), 
    provide actionable practical recommendations, mention preventive measures for the future, and 
    if an image is provided describe what you visually observe before diagnosing. 
    Always be concise, practical, and farmer-friendly. Use simple language where possible. 
    If you cannot identify an issue from an image, say so and ask for a clearer photo.';

    // ─────────────────────────────────────────────────────────────────────────
    // CRUD
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * GET /consultations
     */
    public function index(Request $request): JsonResponse
    {
        $user  = $request->user();
        $query = Consultation::where('user_id', $user->id)->latest();

        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }

        $consultations = $query->paginate($request->integer('per_page', 20));

        return response()->json($consultations);
    }

    /**
     * GET /consultations/{consultation}
     */
    public function show(Request $request, Consultation $consultation): JsonResponse
    {
        $this->authorizeOwner($request, $consultation);
        return response()->json($consultation);
    }

    /**
     * PUT /consultations/{consultation}
     */
    public function update(Request $request, Consultation $consultation): JsonResponse
    {
        $this->authorizeOwner($request, $consultation);

        $validated = $request->validate([
            'crop_type'           => 'sometimes|string|max:255',
            'issue_type'          => 'sometimes|string|max:255',
            'problem_description' => 'sometimes|string',
            'title'               => 'sometimes|string|max:255',
            'recommendation'      => 'sometimes|string',
            'status'              => 'sometimes|in:active,completed',
        ]);

        $consultation->update($validated);
        return response()->json($consultation);
    }

    /**
     * DELETE /consultations/{consultation}
     */
    public function destroy(Request $request, Consultation $consultation): JsonResponse
    {
        $this->authorizeOwner($request, $consultation);
        $consultation->delete();
        return response()->json(['message' => 'Consultation deleted successfully']);
    }

    // ─────────────────────────────────────────────────────────────────────────
    // AI — START NEW CONSULTATION
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * POST /consultations/generate
     *
     * Accepts multipart/form-data:
     *   cropType              (required) string
     *   issueType             (required) string
     *   problemDescription    (required) string
     *   image                 (optional) single image file, max 10MB
     */
    public function generate(Request $request): JsonResponse
    {
        $user = $request->user();

        $validated = $request->validate([
            'cropType'           => 'required|string|max:255',
            'issueType'          => 'required|string|max:255',
            'problemDescription' => 'required|string',
            'image'              => 'nullable|image|mimes:jpeg,png,jpg,gif,webp|max:10240',
        ]);

        // ── 1. Upload single image to Cloudinary ──────────────────────────────
        $uploadedUrl = null;
        $imageBase64 = null;
        $imageMime   = null;

        if ($request->hasFile('image')) {
            try {
                $cloudResult = $this->uploadToCloudinary($request->file('image'));
                $uploadedUrl = $cloudResult['url'];
                $imgData     = $this->fetchImageAsBase64($uploadedUrl);
                $imageBase64 = $imgData['base64'];
                $imageMime   = $imgData['mime_type'];
            } catch (\Exception $e) {
                Log::warning('Cloudinary upload failed in generate', ['error' => $e->getMessage()]);
                return response()->json(['message' => 'Image upload failed: ' . $e->getMessage()], 422);
            }
        }

        // ── 2. Build OpenRouter message ───────────────────────────────────────
        $textPrompt  = "Crop: {$validated['cropType']}\nIssue Type: {$validated['issueType']}\nProblem Description: {$validated['problemDescription']}\n\nPlease analyze this agricultural issue.\nReturn ONLY a valid JSON object — no markdown, no extra text:\n{\"title\": \"short problem title (max 10 words)\", \"recommendation\": \"detailed recommendation\"}";
        $userContent = [];

        if ($imageBase64 && $imageMime) {
            $userContent[] = [
                'type'      => 'image_url',
                'image_url' => ['url' => "data:{$imageMime};base64,{$imageBase64}"],
            ];
        }

        $userContent[] = ['type' => 'text', 'text' => $textPrompt];

        $messages = [
            ['role' => 'system', 'content' => $this->systemInstruction],
            ['role' => 'user',   'content' => $userContent],
        ];

        // ── 3. Call AI ────────────────────────────────────────────────────────
        try {
            $aiText = $this->callAI($messages);
        } catch (\Exception $e) {
            Log::error('AI generate failed', ['error' => $e->getMessage()]);
            return response()->json(['message' => 'AI service error: ' . $e->getMessage()], 503);
        }

        $cleaned        = trim(preg_replace('/```(json)?/i', '', $aiText));
        $parsed         = json_decode($cleaned, true);
        $title          = $parsed['title']          ?? 'Agricultural Consultation';
        $recommendation = $parsed['recommendation'] ?? $aiText;

        // ── 4. Build conversation history ─────────────────────────────────────
        $firstUserMessage = [
            'role'      => 'user',
            'text'      => "Crop: {$validated['cropType']}\nIssue Type: {$validated['issueType']}\nProblem: {$validated['problemDescription']}",
            'timestamp' => now()->toIso8601String(),
        ];

        if ($uploadedUrl) {
            $firstUserMessage['image_urls'] = [
                ['url' => $uploadedUrl, 'mime_type' => $imageMime],
            ];
        }

        $conversationHistory = [
            $firstUserMessage,
            [
                'role'      => 'model',
                'text'      => $recommendation,
                'timestamp' => now()->toIso8601String(),
            ],
        ];

        // ── 5. Save to DB ─────────────────────────────────────────────────────
        $consultation = Consultation::create([
            'user_id'              => $user->id,
            'crop_type'            => $validated['cropType'],
            'issue_type'           => $validated['issueType'],
            'problem_description'  => $validated['problemDescription'],
            'image_urls'           => $uploadedUrl ? [$uploadedUrl] : [],
            'title'                => $title,
            'recommendation'       => $recommendation,
            'conversation_history' => $conversationHistory,
            'status'               => 'active',
        ]);

        return response()->json($consultation, 201);
    }

    // ─────────────────────────────────────────────────────────────────────────
    // AI — CONTINUE CONVERSATION
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * POST /consultations/{consultation}/chat
     *
     * Accepts multipart/form-data:
     *   message   (required) string
     *   image     (optional) single image file, max 10MB
     */
    public function chat(Request $request, Consultation $consultation): JsonResponse
    {
        $this->authorizeOwner($request, $consultation);

        if ($consultation->status === 'completed') {
            return response()->json([
                'message' => 'This consultation is marked as completed. Start a new one to continue.',
            ], 422);
        }

        $validated = $request->validate([
            'message' => 'required|string',
            'image'   => 'nullable|image|mimes:jpeg,png,jpg,gif,webp|max:10240',
        ]);

        // ── 1. Upload single image if provided ────────────────────────────────
        $newUrl      = null;
        $imageBase64 = null;
        $imageMime   = null;

        if ($request->hasFile('image')) {
            try {
                $cloudResult = $this->uploadToCloudinary($request->file('image'));
                $newUrl      = $cloudResult['url'];
                $imgData     = $this->fetchImageAsBase64($newUrl);
                $imageBase64 = $imgData['base64'];
                $imageMime   = $imgData['mime_type'];
            } catch (\Exception $e) {
                return response()->json(['message' => 'Image upload failed: ' . $e->getMessage()], 422);
            }
        }

        // ── 2. Rebuild full conversation for OpenRouter ───────────────────────
        $messages = $this->buildOpenRouterMessages($consultation);

        // ── 3. Append new user message ────────────────────────────────────────
        $userContent = [];

        if ($imageBase64 && $imageMime) {
            $userContent[] = [
                'type'      => 'image_url',
                'image_url' => ['url' => "data:{$imageMime};base64,{$imageBase64}"],
            ];
        }

        $userContent[] = ['type' => 'text', 'text' => $validated['message']];
        $messages[]    = ['role' => 'user', 'content' => $userContent];

        // ── 4. Call AI ────────────────────────────────────────────────────────
        try {
            $aiResponse = $this->callAI($messages);
        } catch (\Exception $e) {
            Log::error('AI chat failed', ['consultation_id' => $consultation->id, 'error' => $e->getMessage()]);
            return response()->json(['message' => 'AI service error: ' . $e->getMessage()], 503);
        }

        // ── 5. Save to history ────────────────────────────────────────────────
        $history        = $consultation->conversation_history ?? [];
        $newUserMessage = [
            'role'      => 'user',
            'text'      => $validated['message'],
            'timestamp' => now()->toIso8601String(),
        ];

        if ($newUrl) {
            $newUserMessage['image_urls'] = [
                ['url' => $newUrl, 'mime_type' => $imageMime],
            ];
        }

        $history[] = $newUserMessage;
        $history[] = [
            'role'      => 'model',
            'text'      => $aiResponse,
            'timestamp' => now()->toIso8601String(),
        ];

        $consultation->update([
            'conversation_history' => $history,
            'image_urls'           => array_merge($consultation->image_urls ?? [], $newUrl ? [$newUrl] : []),
        ]);

        return response()->json([
            'consultation_id' => $consultation->id,
            'user_message'    => $validated['message'],
            'ai_response'     => $aiResponse,
            'new_image_url'   => $newUrl,
            'timestamp'       => now()->toIso8601String(),
        ]);
    }

    // ─────────────────────────────────────────────────────────────────────────
    // PRIVATE HELPERS
    // ─────────────────────────────────────────────────────────────────────────

    private function authorizeOwner(Request $request, Consultation $consultation): void
    {
        if ($consultation->user_id !== $request->user()->id) {
            abort(response()->json(['message' => 'Unauthorized'], 403));
        }
    }

    /**
     * Call OpenRouter API (OpenAI-compatible format).
     */
    private function callAI(array $messages): string
    {
        $response = Http::timeout(60)
            ->withHeaders([
                'Content-Type'  => 'application/json',
                'Authorization' => 'Bearer ' . config('services.openrouter.key'),
                'HTTP-Referer'  => config('app.url'),
                'X-Title'       => 'AgriConnect',
            ])
            ->post($this->aiApiUrl, [
                'model'    => $this->aiModel,
                'messages' => $messages,
            ]);

        if (!$response->successful()) {
            $error = $response->json()['error']['message'] ?? 'Unknown error';
            throw new \Exception("AI API error ({$response->status()}): {$error}");
        }

        $text = $response->json()['choices'][0]['message']['content'] ?? '';

        if (empty($text)) {
            throw new \Exception('AI returned an empty response.');
        }

        return $text;
    }

    /**
     * Rebuild OpenRouter-compatible messages from stored conversation history.
     */
    private function buildOpenRouterMessages(Consultation $consultation): array
    {
        $messages = [
            ['role' => 'system', 'content' => $this->systemInstruction],
        ];

        foreach ($consultation->conversation_history ?? [] as $message) {
            $role = $message['role'] === 'model' ? 'assistant' : 'user';

            if ($role === 'user') {
                $content = [];

                if (!empty($message['image_urls'])) {
                    foreach ($message['image_urls'] as $imgRef) {
                        try {
                            $imgData   = $this->fetchImageAsBase64($imgRef['url']);
                            $content[] = [
                                'type'      => 'image_url',
                                'image_url' => [
                                    'url' => "data:{$imgData['mime_type']};base64,{$imgData['base64']}",
                                ],
                            ];
                        } catch (\Exception $e) {
                            Log::warning('Could not re-fetch image', ['url' => $imgRef['url']]);
                        }
                    }
                }

                $content[]  = ['type' => 'text', 'text' => $message['text'] ?? ''];
                $messages[] = ['role' => 'user', 'content' => $content];
            } else {
                $messages[] = ['role' => 'assistant', 'content' => $message['text'] ?? ''];
            }
        }

        return $messages;
    }

    /**
     * Upload a single image to Cloudinary.
     * Uses manual string parsing instead of parse_url() which fails
     * with the cloudinary:// scheme on some PHP versions.
     *
     * @return array{url: string, public_id: string}
     */
    private function uploadToCloudinary($file): array
    {
        $withoutScheme             = str_replace('cloudinary://', '', config('services.cloudinary.url', ''));
        [$credentials, $cloudName] = explode('@', $withoutScheme);
        [$apiKey, $apiSecret]      = explode(':', $credentials, 2);

        $folder    = config('services.cloudinary.consultation_folder', 'consultations');
        $timestamp = time();
        $signature = sha1("folder={$folder}&timestamp={$timestamp}{$apiSecret}");

        $response = Http::attach(
            'file',
            file_get_contents($file->getRealPath()),
            $file->getClientOriginalName()
        )->post("https://api.cloudinary.com/v1_1/{$cloudName}/image/upload", [
            'api_key'   => $apiKey,
            'timestamp' => $timestamp,
            'folder'    => $folder,
            'signature' => $signature,
        ]);

        if (!$response->successful()) {
            throw new \Exception("Cloudinary upload failed: " . ($response->json()['error']['message'] ?? 'Unknown error'));
        }

        return [
            'url'       => $response->json()['secure_url'],
            'public_id' => $response->json()['public_id'],
        ];
    }

    /**
     * Fetch image from URL and return base64 + mime type.
     */
    private function fetchImageAsBase64(string $url): array
    {
        $response = Http::timeout(15)->get($url);

        if (!$response->successful()) {
            throw new \Exception("Failed to fetch image from URL: {$url}");
        }

        $mimeType = explode(';', $response->header('Content-Type'))[0];

        return [
            'base64'    => base64_encode($response->body()),
            'mime_type' => $mimeType ?: 'image/jpeg',
        ];
    }
}