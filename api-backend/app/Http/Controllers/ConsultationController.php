<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Models\Consultation;

use Illuminate\Support\Facades\Auth;

use Illuminate\Support\Facades\Http;

class ConsultationController extends Controller
{
    /**

     * Display a listing of the user's consultations.
     */
    public function index(Request $request)
    {
    $user = $request->user(); // Must get authenticated user
    if (!$user) {
        return response()->json(['message' => 'Unauthenticated'], 401);
    }

    $consultations = Consultation::where('user_id', $user->id)
        ->latest()
        ->get();

    return response()->json($consultations);
    }

    /**
     * Store a newly created consultation in storage.
     */
    public function store(Request $request)
    {
        $user = $request->user();
        if (!$user) {
            return response()->json(['message' => 'Unauthenticated'], 401);
        }


        $validated = $request->validate([
            'crop_type' => 'required|string',
            'issue_type' => 'required|string',
            'problem_description' => 'required|string',
            'title' => 'required|string',
            'recommendation' => 'required|string',
        ]);


        $consultation = $user->consultations()->create($validated);


        return response()->json($consultation, 201);
    }

    /**

     * Display the specified consultation.
     */
    public function show(Request $request, Consultation $consultation)
    {
        if ($consultation->user_id !== $request->user()->id) {
            return response()->json(['message' => 'Unauthorized'], 403);

        }

        return response()->json($consultation);
    }

    /**

     * Update the specified consultation.
     */
    public function update(Request $request, Consultation $consultation)
    {
        if ($consultation->user_id !== $request->user()->id) {
            return response()->json(['message' => 'Unauthorized'], 403);

        }

        $validated = $request->validate([
            'crop_type' => 'sometimes|string',
            'issue_type' => 'sometimes|string',
            'problem_description' => 'sometimes|string',
            'title' => 'sometimes|string',
            'recommendation' => 'sometimes|string',
        ]);

        $consultation->update($validated);

        return response()->json($consultation);
    }

    /**

     * Remove the specified consultation.
     */
    public function destroy(Request $request, Consultation $consultation)
    {
        if ($consultation->user_id !== $request->user()->id) {
            return response()->json(['message' => 'Unauthorized'], 403);

        }

        $consultation->delete();

        return response()->json(['message' => 'Consultation deleted successfully']);
    }


    /**
     * Generate a consultation using Gemini AI.
     */
    public function generate(Request $request)
    {
        $user = $request->user();
        if (!$user) {
            return response()->json(['message' => 'Unauthenticated'], 401);
        }


        $validated = $request->validate([
            'cropType' => 'required|string',
            'issueType' => 'required|string',
            'problemDescription' => 'required|string',
        ]);

        $prompt = "You are an agricultural expert AI. 
        Crop: {$validated['cropType']}
        Issue: {$validated['issueType']}
        Problem: {$validated['problemDescription']}
        

        Return ONLY a valid JSON object, no markdown, no extra text:

        {
          \"title\": \"short problem title\",
          \"recommendation\": \"detailed recommendation\"
        }";

        $response = Http::withHeaders([
            'Content-Type' => 'application/json',
            'x-goog-api-key' => env('GEMINI_API_KEY'),
        ])->post("https://generativelanguage.googleapis.com/v1beta/models/gemini-2.0-flash:generateContent", [
            'contents' => [
                [
                    'parts' => [
                        ['text' => $prompt]
                    ]
                ]
            ]
        ]);

        $result = $response->json();
        $text = $result['candidates'][0]['content']['parts'][0]['text'] ?? '';


        $cleanedText = preg_replace('/```(json)?/i', '', $text);
        $cleanedText = trim($cleanedText);

        $parsed = json_decode($cleanedText, true);

        $title = $parsed['title'] ?? 'Untitled';
        $recommendation = $parsed['recommendation'] ?? $cleanedText;

        $consultation = $user->consultations()->create([

            'crop_type' => $validated['cropType'],
            'issue_type' => $validated['issueType'],
            'problem_description' => $validated['problemDescription'],
            'title' => $title,
            'recommendation' => $recommendation,
        ]);

        return response()->json($consultation);
    }

}

