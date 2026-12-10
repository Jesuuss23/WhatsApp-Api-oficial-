<?php

namespace App\Http\Controllers;

use App\Models\Conversation;
use App\Models\WhatsAppAccount;
use App\Services\WhatsApp\WhatsAppApiException;
use App\Services\WhatsApp\WhatsAppConfig;
use App\Services\WhatsAppService;
use App\Support\Audit;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Números extra de WhatsApp (Plan 14, parte 2). La línea principal se edita en
 * la misma pantalla con sus credenciales completas; una línea extra solo
 * necesita su Phone Number ID si está en la misma app y cuenta de Meta.
 */
class WhatsAppLinesController extends Controller
{
    public function store(Request $request)
    {
        abort_unless(WhatsAppAccount::current(), 422, 'Primero guarda la conexión principal.');
        $line = WhatsAppAccount::create($this->validated($request) + ['is_default' => false, 'is_active' => true]);
        Audit::log('whatsapp.line_added', $line, ['name' => $line->name, 'phone_number_id' => $line->phone_number_id]);

        return back()->with('success', "Número «{$line->name}» agregado. Pruébalo para traer sus datos de Meta.");
    }

    public function update(Request $request, WhatsAppAccount $line)
    {
        abort_if($line->is_default, 422, 'La línea principal se edita en Credenciales.');
        $line->fill($this->validated($request, $line));
        if ($line->isDirty(['phone_number_id', 'access_token', 'business_account_id'])) {
            $line->last_verified_at = null;
        }
        $line->save();
        Audit::log('whatsapp.line_updated', $line, ['name' => $line->name, 'phone_number_id' => $line->phone_number_id]);

        return back()->with('success', "Número «{$line->name}» guardado.");
    }

    public function test(WhatsAppAccount $line)
    {
        try {
            $info = (new WhatsAppService(WhatsAppConfig::forAccount($line)))->phoneNumberInfo();
        } catch (WhatsAppApiException $e) {
            $line->update(['last_error' => mb_substr($e->getMessage(), 0, 500)]);

            return back()->with('error', "«{$line->name}» no conecta: ".$e->getMessage());
        }

        $notes = $this->receivingChecks($line, $info);

        $line->update([
            'display_phone_number' => $info['display_phone_number'] ?? null,
            'verified_name' => $info['verified_name'] ?? null,
            'quality_rating' => $info['quality_rating'] ?? null,
            'messaging_limit' => $info['messaging_limit_tier'] ?? null,
            'last_verified_at' => now(),
            'last_error' => null,
        ]);

        $head = "«{$line->name}» conectada: ".($info['display_phone_number'] ?? '').'.';
        $problems = collect($notes)->where('ok', false)->pluck('text');

        return $problems->isEmpty()
            ? back()->with('success', $head.' '.collect($notes)->pluck('text')->implode(' '))
            : back()->with('error', $head.' Pero no va a recibir mensajes: '.$problems->implode(' '));
    }

    /**
     * Lo que hace falta para que lleguen los mensajes (enviar puede funcionar sin esto):
     * el número registrado en la API de la nube y la app suscrita a los avisos de su cuenta.
     *
     * @return list<array{ok: bool, text: string}>
     */
    private function receivingChecks(WhatsAppAccount $line, array $info): array
    {
        $notes = [];
        $platform = $info['platform_type'] ?? null;
        if ($platform && $platform !== 'CLOUD_API') {
            $notes[] = ['ok' => false, 'text' => 'El número no está registrado en la API de la nube (Meta lo marca como '.$platform.'): regístralo en Meta → WhatsApp → Configuración de la API con su PIN de 6 dígitos.'];
        }
        $status = $info['status'] ?? null;
        if ($status && ! in_array($status, ['CONNECTED', 'MIGRATED'], true)) {
            $notes[] = ['ok' => false, 'text' => "Meta muestra el número como {$status}, no como conectado."];
        }

        $config = WhatsAppConfig::forAccount($line);
        if (blank($config->businessAccountId)) {
            $notes[] = ['ok' => false, 'text' => 'Falta el WhatsApp Business Account ID para revisar los avisos de esta cuenta.'];

            return $notes;
        }
        $service = new WhatsAppService($config);
        try {
            if ($service->subscribedApps() === []) {
                $notes[] = $service->subscribeApp()
                    ? ['ok' => true, 'text' => 'La app no estaba suscrita a los avisos de esta cuenta de WhatsApp Business; ya quedó suscrita. Envía un mensaje de prueba.']
                    : ['ok' => false, 'text' => 'La app no está suscrita a los avisos de esta cuenta de WhatsApp Business y Meta no permitió suscribirla.'];
            } else {
                $notes[] = ['ok' => true, 'text' => 'La app está suscrita a los avisos de su cuenta.'];
            }
        } catch (WhatsAppApiException $e) {
            $notes[] = ['ok' => false, 'text' => 'No se pudo revisar la suscripción a los avisos ('.$e->getMessage().'). El token necesita el permiso whatsapp_business_management.'];
        }
        if (! $line->is_default && filled($line->business_account_id) && blank($line->app_secret)
            && WhatsAppAccount::current()?->business_account_id !== $line->business_account_id) {
            $notes[] = ['ok' => true, 'text' => 'Si este número está en otra app de Meta, guarda también su App Secret o sus mensajes se rechazarán por firma.'];
        }

        return $notes;
    }

    /** Activa o pausa una línea extra. Sus chats abiertos vuelven a la principal. */
    public function toggle(WhatsAppAccount $line)
    {
        abort_if($line->is_default, 422, 'La línea principal no se puede pausar.');
        $line->update(['is_active' => ! $line->is_active]);
        $moved = 0;
        if (! $line->is_active) {
            $moved = Conversation::where('whatsapp_account_id', $line->id)->where('estado', '!=', 'cerrada')->update(['whatsapp_account_id' => null]);
        }
        Audit::log($line->is_active ? 'whatsapp.line_enabled' : 'whatsapp.line_paused', $line, ['moved_chats' => $moved]);

        return back()->with('success', $line->is_active
            ? "«{$line->name}» vuelve a recibir y enviar."
            : "«{$line->name}» pausada.".($moved ? " Sus {$moved} chats abiertos siguen por la principal." : ''));
    }

    private function validated(Request $request, ?WhatsAppAccount $line = null): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:60'],
            'phone_number_id' => ['required', 'string', 'regex:/^\d{5,30}$/', Rule::unique('whatsapp_accounts', 'phone_number_id')->ignore($line?->id)],
            'business_account_id' => ['nullable', 'string', 'regex:/^\d{5,30}$/'],
            'access_token' => ['nullable', 'string', 'min:20', 'max:1000'],
            'app_secret' => ['nullable', 'string', 'regex:/^[A-Za-z0-9]{16,64}$/'],
        ], [
            'app_secret.regex' => 'El App Secret son 32 letras y números (Meta → Configuración de la app → Básica).',
            'phone_number_id.regex' => 'El Phone Number ID son solo números (Meta → WhatsApp → Configuración de la API).',
            'phone_number_id.unique' => 'Ese número ya está conectado.',
            'business_account_id.regex' => 'El WhatsApp Business Account ID son solo números.',
        ]);

        // Token vacío al editar: se conserva el guardado. Al crear: usa el de la principal.
        if (blank($data['access_token'] ?? null)) {
            unset($data['access_token']);
        }
        // Lo mismo con el App Secret: solo hace falta si el número está en otra app de Meta.
        if (blank($data['app_secret'] ?? null)) {
            unset($data['app_secret']);
        }

        return $data;
    }
}
