<?php

namespace App\Http\Controllers;

use App\Services\Assistant\Assistant;
use App\Services\Assistant\AssistantException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class AssistantController extends Controller
{
    public function index(): Response
    {
        return Inertia::render('gros/Assistant');
    }

    /**
     * Otázka na asistenta. Rozhovor sa na serveri neukladá — posiela ho klient
     * a žije len dovtedy, kým je stránka otvorená.
     */
    public function ask(Request $request, Assistant $assistant): JsonResponse
    {
        $data = $request->validate([
            'question' => ['required', 'string', 'min:2', 'max:1000'],
            'history' => ['sometimes', 'array', 'max:40'],
            'history.*.role' => ['required', Rule::in(['user', 'assistant'])],
            'history.*.content' => ['required', 'string', 'max:8000'],
        ]);

        // viac kôl s modelom trvá dlhšie než bežná požiadavka
        set_time_limit(180);

        try {
            return response()->json($assistant->ask($request->user(), $data['question'], $data['history'] ?? []));
        } catch (AssistantException $e) {
            throw ValidationException::withMessages(['question' => $e->getMessage()]);
        }
    }
}
