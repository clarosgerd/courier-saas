<?php

namespace App\Http\Controllers;

use App\Actions\AddGuiaToManifestAction;
use App\Actions\CreateManifestAction;
use App\Actions\DispatchManifestAction;
use App\Actions\ReceiveManifestAction;
use App\Models\Guia;
use App\Models\Manifest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ManifestController extends Controller
{
    public function index(): JsonResponse
    {
        return response()->json([
            'data' => Manifest::with('courier:id,name')->latest()->get(),
        ]);
    }

    public function show(Manifest $manifest): JsonResponse
    {
        return response()->json([
            'data' => $manifest->load(['guias:id,manifest_id,numero,destinatario,estado', 'courier:id,name']),
        ]);
    }

    public function store(Request $request, CreateManifestAction $action): JsonResponse
    {
        $data = $request->validate([
            'origin_city' => ['required', 'string'],
            'destination_city' => ['required', 'string'],
            'origin_department' => ['required', 'string'],
            'destination_department' => ['required', 'string'],
            'courier_id' => ['nullable', 'integer', 'exists:users,id'],
        ]);

        return response()->json(['data' => $action->handle($data)], 201);
    }

    public function addShipment(Request $request, Manifest $manifest, AddGuiaToManifestAction $action): JsonResponse
    {
        $data = $request->validate(['guia_id' => ['required', 'uuid', 'exists:guia,id']]);

        $guia = $action->handle($manifest, Guia::findOrFail($data['guia_id']));

        return response()->json(['data' => $guia]);
    }

    public function dispatch(Manifest $manifest, DispatchManifestAction $action): JsonResponse
    {
        return response()->json(['data' => $action->handle($manifest)]);
    }

    public function receive(Manifest $manifest, ReceiveManifestAction $action): JsonResponse
    {
        return response()->json(['data' => $action->handle($manifest)]);
    }
}
