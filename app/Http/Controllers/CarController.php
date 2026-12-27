<?php

namespace App\Http\Controllers;

use App\Services\CarCostService;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class CarController extends Controller
{
    public function __invoke(Request $request, CarCostService $car): Response
    {
        return Inertia::render('gros/Car', ['car' => $car->forUser($request->user())]);
    }
}
