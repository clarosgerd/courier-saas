<?php

namespace App\Http\Controllers;

use App\Models\Shipment;
use Illuminate\Http\JsonResponse;
use Illuminate\View\View;

class ShipmentController extends Controller
{
    public function index(): View
    {
        $shipments = Shipment::with('courier')->latest()->get();

        return view('shipments.index', ['shipments' => $shipments]);
    }

    public function apiIndex(): JsonResponse
    {
        $shipments = Shipment::with('courier')->latest()->get([
            'id', 'tracking_number', 'recipient_name', 'origin_city', 'destination_city',
            'status', 'payment_type', 'cod_amount', 'courier_id',
        ]);

        return response()->json(['data' => $shipments]);
    }
}
