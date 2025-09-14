<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Models\Consultation;
use Illuminate\Support\Facades\Http;

class ConsultationController extends Controller
{
    /**
     * Display a listing of the consultations (READ ALL).
     */
    public function index()
    {
        return response()->json(
            Consultation::latest()->get()
        );
    }

    /**
     * Store a newly created consultation in storage (CREATE).
     */
    public function store(Request $request)
    {
        $validated = $request->validate([
            'crop_type' => 'required|string',
            'issue_type' => 'required|string',
            'problem_description' => 'required|string',
            'title' => 'required|string',
            'recommendation' => 'required|string',
        ]);

        $consultation = Consultation::create($validated);

        return response()->json($consultation, 201);
    }

    /**
     * Display the specified consultation (READ ONE).
     */
    public function show(string $id)
    {
        $consultation = Consultation::find($id);

        if (!$consultation) {
            return response()->json(['message' => 'Consultation not found'], 404);
        }

        return response()->json($consultation);
    }

    /**
     * Update the specified consultation in storage (UPDATE).
     */
    public function update(Request $request, string $id)
    {
        $consultation = Consultation::find($id);

        if (!$consultation) {
            return response()->json(['message' => 'Consultation not found'], 404);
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
     * Remove the specified consultation from storage (DELETE).
     */
    public function destroy(string $id)
    {
        $consultation = Consultation::find($id);

        if (!$consultation) {
            return response()->json(['message' => 'Consultation not found'], 404);
        }

        $consultation->delete();

        return response()->json(['message' => 'Consultation deleted successfully']);
    }


    /**
     * Generate a consultation using Gemini AI (SPECIAL CREATE).
     */
    public function generate(Request $request)
    {
        $validated = $request->validate([
            'cropType' => 'required|string',
            'issueType' => 'required|string',
            'problemDescription' => 'required|string',
        ]);

        $prompt = "You are an agricultural expert AI. 
        Crop: {$validated['cropType']}
        Issue: {$validated['issueType']}
        Problem: {$validated['problemDescription']}
        
        Generate a JSON response with:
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

        $parsed = json_decode($text, true);

        $title = $parsed['title'] ?? 'Untitled';
        $recommendation = $parsed['recommendation'] ?? $text;

        $consultation = Consultation::create([
            'crop_type' => $validated['cropType'],
            'issue_type' => $validated['issueType'],
            'problem_description' => $validated['problemDescription'],
            'title' => $title,
            'recommendation' => $recommendation,
        ]);

        return response()->json($consultation);
    }

    public function myConsultations(Request $request)
    {
        $userId = $request->user()->id;

        $consultations = Consultation::where('user_id', $userId)
            ->latest()
            ->get();

        return response()->json($consultations);
    }

}