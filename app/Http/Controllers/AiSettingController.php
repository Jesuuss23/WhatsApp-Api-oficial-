<?php

namespace App\Http\Controllers;

use App\Models\AiSetting;
use App\Models\PaymentMethod;
use App\Models\DeliveryZone;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Illuminate\Support\Facades\Storage;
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
            'qr_image'       => 'nullable|image|max:2048',
            'is_active'      => 'sometimes|boolean',          
        ]);

        if ($request->hasFile('qr_image')) {
            $path = $request->file('qr_image')->store('payment_qr', 'public');
            $validated['qr_image'] = $path;
        }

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

    // Actualizar método de pago
    public function updatePaymentMethod(Request $request, $id)
    {
        $method = PaymentMethod::findOrFail($id);

        $validated = $request->validate([
            'type'           => 'sometimes|string',
            'title'          => 'sometimes|string',
            'account_number' => 'nullable|string',
            'account_holder' => 'nullable|string',
            'qr_image'       => 'nullable|image|max:2048',
            'is_active'      => 'sometimes|boolean',
        ]);

        if ($request->hasFile('qr_image')) {
            if ($method->qr_image) {
                Storage::disk('public')->delete($method->qr_image);
            }
            $path = $request->file('qr_image')->store('payment_qr', 'public');
            $validated['qr_image'] = $path;
        }

        $method->update($validated);

        return back()->with('success', 'Método de pago actualizado.');
    }

    // Eliminar método de pago
    public function destroyPaymentMethod($id)
    {
        $method = PaymentMethod::findOrFail($id);
        if ($method->qr_image) {
            Storage::disk('public')->delete($method->qr_image);
        }
        $method->delete();

        return back()->with('success', 'Método de pago eliminado.');
    }

    // Actualizar zona de delivery
    public function updateDeliveryZone(Request $request, $id)
    {
        $zone = DeliveryZone::findOrFail($id);

        $validated = $request->validate([
            'zone_name'                => 'required|string',
            'districts'                => 'required|array',
            'cost'                     => 'required|numeric',
            'free_shipping_min_amount' => 'nullable|numeric',
            'estimated_time'           => 'required|string',
        ]);

        $zone->update($validated);

        return back()->with('success', 'Zona de delivery actualizada.');
    }

    // Eliminar zona de delivery
    public function destroyDeliveryZone($id)
    {
        DeliveryZone::findOrFail($id)->delete();
        return back()->with('success', 'Zona de delivery eliminada.');
    }
}