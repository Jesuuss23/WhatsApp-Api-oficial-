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
        $validated = $request->validate([
            'bot_name'            => ['sometimes', 'required', 'string', 'max:100'],
            'bot_role'            => ['sometimes', 'required', 'string', 'max:150'],
            'tone'                => ['sometimes', 'required', 'string', 'max:50'],
            'system_prompt'       => ['sometimes', 'nullable', 'string', 'max:20000'],
            'is_global_active'    => ['sometimes', 'boolean'],
            'read_audio_enabled'  => ['sometimes', 'boolean'],
            'read_images_enabled' => ['sometimes', 'boolean'],
            'handoff_keywords'    => ['sometimes', 'nullable', 'array', 'max:50'],
            'handoff_keywords.*'  => ['string', 'max:60'],
        ]);

        $settings = AiSetting::firstOrCreate(['id' => 1]);
        $settings->update($validated);

        \App\Support\Audit::log('ai_settings.updated', $settings, \App\Support\Audit::diff($settings));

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