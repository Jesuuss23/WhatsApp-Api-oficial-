<?php

namespace App\Http\Controllers;

use App\Models\AiSetting;
use App\Models\PaymentMethod;
use App\Models\DeliveryZone;
use Illuminate\Http\Request;
use Inertia\Inertia;

class AiSettingController extends Controller
{
    public function index()
    {
        return Inertia::render('AiSettings/Index', [
            'settings'       => AiSetting::firstOrCreate(['id' => 1]),
            'paymentMethods' => PaymentMethod::all(),
            'deliveryZones'  => DeliveryZone::all(),
        ]);
    }

    public function updateSettings(Request $request)
    {
        $settings = AiSetting::firstOrCreate(['id' => 1]);
        $settings->update($request->all());

        return back()->with('success', 'Configuración de IA actualizada correctamente.');
    }

    public function storePaymentMethod(Request $request)
    {
        $validated = $request->validate([
            'type'           => 'required|string',
            'title'          => 'required|string',
            'account_number' => 'nullable|string',
            'account_holder' => 'nullable|string',
            'qr_image_path'  => 'nullable|string',
        ]);

        PaymentMethod::create($validated);

        return back()->with('success', 'Método de pago registrado.');
    }

    public function storeDeliveryZone(Request $request)
    {
        $validated = $request->validate([
            'zone_name'                 => 'required|string',
            'districts'                 => 'required|array',
            'cost'                      => 'required|numeric',
            'free_shipping_min_amount'  => 'nullable|numeric',
            'estimated_time'            => 'required|string',
        ]);

        DeliveryZone::create($validated);

        return back()->with('success', 'Zona de delivery registrada.');
    }
}