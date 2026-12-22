<?php

namespace App\Http\Controllers;

use App\Services\DashboardMapService;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;

class DashboardMapController extends Controller
{
    public function show(Request $request, DashboardMapService $map): View
    {
        return view('dashboard.map', $map->forUser($request->user()));
    }
}
