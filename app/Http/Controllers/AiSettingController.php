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
        $settings = AiSetting::current();

        return Inertia::render('AiSettings/Index', [
            'settings'       => $settings->only([
                'business_name', 'bot_name', 'bot_role', 'tone', 'is_global_active', 'read_audio_enabled',
                'read_images_enabled', 'handoff_keywords', 'provider', 'model', 'temperature', 'max_output_tokens',
                'history_messages', 'debounce_seconds', 'max_ai_replies', 'price_input_per_million',
                'price_output_per_million', 'system_messages', 'ai_effort', 'price_cache_read_per_million',
                'price_cache_write_per_million', 'monthly_budget', 'budget_alert_percent', 'budget_action',
            ]) + [
                'effective_prices'          => $settings->prices(),
                'has_api_key'               => filled($settings->api_key),
                'has_transcription_api_key' => filled($settings->transcription_api_key),
                'env_key_available'         => filled($settings->provider === 'anthropic' ? config('services.anthropic.api_key') : config('services.openai.api_key')),
            ],
            'providers'             => AiSetting::DEFAULT_MODELS,
            'modelOptions'          => AiSetting::MODEL_OPTIONS,
            'modelPrices'           => AiSetting::MODEL_PRICES,
            'efforts'               => AiSetting::EFFORTS,
            'budgetActions'         => AiSetting::BUDGET_ACTIONS,
            'spend'                 => \App\Services\Ai\AiBudget::summary(),
            'defaultSystemMessages' => AiSetting::DEFAULT_SYSTEM_MESSAGES,
            'defaultKeywords'       => (new AiSetting)->handoffKeywords(),
            'stats'                 => [
                'turns_today' => \App\Models\AiTurn::where('is_simulation', false)->whereDate('created_at', today())->count(),
                'errors_today' => \App\Models\AiTurn::where('is_simulation', false)->where('status', 'error')->whereDate('created_at', today())->count(),
                'cost_month'  => round(\App\Services\Ai\AiBudget::monthSpend(), 4),
            ],
            'paymentMethods' => PaymentMethod::orderBy('sort_order')->orderBy('id')->get(),
            'deliveryZones'  => DeliveryZone::all(),
        ]);
    }

    public function updateSettings(Request $request)
    {
        $validated = $request->validate([
            'business_name'       => ['sometimes', 'nullable', 'string', 'max:120'],
            'bot_name'            => ['sometimes', 'required', 'string', 'max:100'],
            'bot_role'            => ['sometimes', 'required', 'string', 'max:150'],
            'tone'                => ['sometimes', 'required', 'string', 'max:50'],
            'is_global_active'    => ['sometimes', 'boolean'],
            'read_audio_enabled'  => ['sometimes', 'boolean'],
            'read_images_enabled' => ['sometimes', 'boolean'],
            'handoff_keywords'    => ['sometimes', 'nullable', 'array', 'max:50'],
            'handoff_keywords.*'  => ['string', 'max:60'],
        ]);

        $settings = AiSetting::current();
        $settings->update($validated);

        \App\Support\Audit::log('ai_settings.updated', $settings, \App\Support\Audit::diff($settings));

        return back()->with('success', 'Configuración de IA actualizada correctamente.');
    }

    public function updateEngine(Request $request)
    {
        $validated = $request->validate([
            'provider'                 => ['required', 'in:'.implode(',', AiSetting::PROVIDERS)],
            'model'                    => ['nullable', 'string', 'max:100', 'regex:/^[A-Za-z0-9._:\-\/]+$/'],
            'api_key'                  => ['nullable', 'string', 'max:500'],
            'transcription_api_key'    => ['nullable', 'string', 'max:500'],
            'clear_api_key'            => ['sometimes', 'boolean'],
            'temperature'              => ['required', 'numeric', 'min:0', 'max:1.5'],
            'max_output_tokens'        => ['required', 'integer', 'min:100', 'max:4000'],
            'history_messages'         => ['required', 'integer', 'min:4', 'max:60'],
            'debounce_seconds'         => ['required', 'integer', 'min:0', 'max:60'],
            'max_ai_replies'           => ['nullable', 'integer', 'min:1', 'max:200'],
            'price_input_per_million'  => ['required', 'numeric', 'min:0', 'max:1000'],
            'price_output_per_million' => ['required', 'numeric', 'min:0', 'max:1000'],
            'price_cache_read_per_million'  => ['nullable', 'numeric', 'min:0', 'max:1000'],
            'price_cache_write_per_million' => ['nullable', 'numeric', 'min:0', 'max:1000'],
            'ai_effort'                => ['sometimes', 'in:'.implode(',', array_keys(AiSetting::EFFORTS))],
            'monthly_budget'           => ['nullable', 'numeric', 'min:0', 'max:100000'],
            'budget_alert_percent'     => ['sometimes', 'integer', 'min:10', 'max:99'],
            'budget_action'            => ['sometimes', 'in:'.implode(',', array_keys(AiSetting::BUDGET_ACTIONS))],
            'system_messages'          => ['nullable', 'array'],
            'system_messages.*'        => ['nullable', 'string', 'max:1000'],
        ]);

        $settings = AiSetting::current();

        // Una llave en blanco conserva la guardada.
        foreach (['api_key', 'transcription_api_key'] as $secret) {
            if (blank($validated[$secret] ?? null)) {
                unset($validated[$secret]);
            }
        }
        if ($request->boolean('clear_api_key')) {
            $validated['api_key'] = null;
        }
        unset($validated['clear_api_key']);

        $validated['system_messages'] = array_intersect_key(
            $validated['system_messages'] ?? [],
            AiSetting::DEFAULT_SYSTEM_MESSAGES
        );

        // Si cambia el tope o el porcentaje de aviso, las alertas del mes vuelven a avisar.
        if (array_key_exists('monthly_budget', $validated) && (float) $validated['monthly_budget'] !== (float) $settings->monthly_budget
            || (isset($validated['budget_alert_percent']) && (int) $validated['budget_alert_percent'] !== (int) $settings->budget_alert_percent)) {
            $validated['budget_alerts'] = null;
        }
        if (array_key_exists('monthly_budget', $validated) && ! ($validated['monthly_budget'] > 0)) {
            $validated['monthly_budget'] = null;
        }

        $settings->update($validated);

        $changes = \App\Support\Audit::diff($settings);
        unset($changes['api_key'], $changes['transcription_api_key']);
        \App\Support\Audit::log('ai_settings.engine_updated', $settings, $changes);

        return back()->with('success', 'Motor de IA actualizado.');
    }

    public function testEngine(\App\Services\Ai\AiEngine $engine)
    {
        $settings = AiSetting::current();

        try {
            $reply = $engine->complete($settings, 'Eres una prueba de conexión.', 'Responde solo con la palabra OK.');
        } catch (\Throwable $e) {
            return back()->with('error', 'La IA no respondió: '.mb_substr($e->getMessage(), 0, 300));
        }

        return back()->with('success', "Conexión correcta con {$settings->provider} ({$settings->resolvedModel()}). Respuesta: ".mb_substr($reply, 0, 60));
    }

    public function storePaymentMethod(Request $request)
    {
        $validated = $request->validate([
            'type'           => 'required|string|max:30',
            'title'          => 'required|string|max:100',
            'account_number' => 'nullable|string|max:100',
            'account_holder' => 'nullable|string|max:150',
            'instructions'   => 'nullable|string|max:1000',
            'sort_order'     => 'sometimes|integer|min:0|max:1000',
            'qr_image'       => 'nullable|image|max:2048',
            'is_active'      => 'sometimes|boolean',
        ]);

        if ($request->hasFile('qr_image')) {
            $validated['qr_image'] = \App\Support\MediaStore::putUpload($request->file('qr_image'), \App\Support\MediaStore::APP, 'payment-qr');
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
            'type'           => 'sometimes|string|max:30',
            'title'          => 'sometimes|string|max:100',
            'account_number' => 'nullable|string|max:100',
            'account_holder' => 'nullable|string|max:150',
            'instructions'   => 'nullable|string|max:1000',
            'sort_order'     => 'sometimes|integer|min:0|max:1000',
            'qr_image'       => 'nullable|image|max:2048',
            'is_active'      => 'sometimes|boolean',
        ]);

        $previous = $method->qr_image;
        if ($request->hasFile('qr_image')) {
            $validated['qr_image'] = \App\Support\MediaStore::putUpload($request->file('qr_image'), \App\Support\MediaStore::APP, 'payment-qr');
        }

        $method->update($validated);
        if ($previous && $previous !== $method->qr_image) {
            \App\Support\MediaStore::release($previous);
        }

        return back()->with('success', 'Método de pago actualizado.');
    }

    // Eliminar método de pago
    public function destroyPaymentMethod($id)
    {
        $method = PaymentMethod::findOrFail($id);
        $method->delete();
        \App\Support\MediaStore::release($method->qr_image);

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