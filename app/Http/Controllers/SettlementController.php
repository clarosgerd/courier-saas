<?php

namespace App\Http\Controllers;

use App\Actions\ApproveSettlementAction;
use App\Actions\CreateSettlementAction;
use App\Models\Settlement;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SettlementController extends Controller
{
    public function index(): JsonResponse
    {
        return response()->json([
            'data' => Settlement::with('courier:id,name')->latest()->get(),
        ]);
    }

    public function show(Settlement $settlement): JsonResponse
    {
        return response()->json([
            'data' => $settlement->load([
                'courier:id,name',
                'reconciledBy:id,name',
                'shipments:id,settlement_id,tracking_number,recipient_name,cod_amount,delivered_at',
            ]),
        ]);
    }

    public function store(Request $request, CreateSettlementAction $action): JsonResponse
    {
        $data = $request->validate([
            'courier_id' => ['required', 'integer', 'exists:users,id'],
            'period_start' => ['required', 'date'],
            'period_end' => ['required', 'date', 'after_or_equal:period_start'],
        ]);

        return response()->json(['data' => $action->handle($data)], 201);
    }

    public function approve(Settlement $settlement, ApproveSettlementAction $action): JsonResponse
    {
        return response()->json(['data' => $action->handle($settlement)]);
    }
}
