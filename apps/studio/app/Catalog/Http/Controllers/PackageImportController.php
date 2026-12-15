<?php

namespace App\Catalog\Http\Controllers;

use App\Catalog\Http\ProposePackages;
use App\Catalog\Models\Package;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** Proposes only. A confirmed proposal is saved through PackageController::store. */
class PackageImportController extends Controller
{
    public function create(): Response
    {
        $this->authorize('create', Package::class);

        return Inertia::render('Packages/Import');
    }

    public function preview(Request $request, ProposePackages $propose): JsonResponse
    {
        $this->authorize('create', Package::class);

        return response()->json(['proposals' => $propose($request->validate(ProposePackages::rules())['url'])]);
    }
}
