<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use App\Models\Consultation;

class ConsultationController extends Controller
{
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

        // Save in DB
        $consultation = Consultation::create([
            'crop_type' => $validated['cropType'],
            'issue_type' => $validated['issueType'],
            'problem_description' => $validated['problemDescription'],
            'title' => $title,
            'recommendation' => $recommendation,
        ]);

        return response()->json($consultation);
    }

    public function index()
    {
        return Consultation::latest()->get();
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(Request $request)
    {
        //
    }

    /**
     * Display the specified resource.
     */
    public function show(string $id)
    {
        //
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(Request $request, string $id)
    {
        //
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(string $id)
    {
        //
    }
}
