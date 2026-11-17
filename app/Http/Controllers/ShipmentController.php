<?php

namespace App\Http\Controllers;

use App\Models\Shipment;
use Illuminate\View\View;

class ShipmentController extends Controller
{
    public function index(): View
    {
        $shipments = Shipment::with('courier')->latest()->get();

        return view('shipments.index', ['shipments' => $shipments]);
    }
}
