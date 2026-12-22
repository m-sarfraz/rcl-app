<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Edition;
use App\Services\MatchHealthService;
use Illuminate\Http\Request;
use Illuminate\View\View;

class MatchHealthController extends Controller
{
    public function index(Request $request, MatchHealthService $health): View
    {
        $editions = Edition::orderByDesc('edition_number')->get(['id', 'name', 'edition_number', 'is_current']);
        $editionId = $request->integer('edition') ?: $editions->firstWhere('is_current', true)?->id ?: $editions->first()?->id;

        return view('admin.health.index', [
            'rows'      => $health->report($editionId),
            'editions'  => $editions,
            'editionId' => $editionId,
        ]);
    }
}
