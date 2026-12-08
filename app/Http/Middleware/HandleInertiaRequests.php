<?php

namespace App\Http\Middleware;

use App\Models\AlertSetting;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    /**
     * The root template that is loaded on the first page visit.
     *
     * @var string
     */
    protected $rootView = 'app';

    /**
     * Determine the current asset version.
     */
    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Define the props that are shared by default.
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        $user = $request->user();

        return [
            ...parent::share($request),
            'appName' => config('app.name'),
            'auth' => [
                'user' => $user ? [
                    'id'       => $user->id,
                    'name'     => $user->name,
                    'nombre'   => $user->nombre,
                    'apellido' => $user->apellido,
                    'email'    => $user->email,
                    'two_factor' => $user->hasTwoFactor(),
                    'two_factor_required' => $user->requiresTwoFactor(),
                ] : null,
                'rol'       => $user?->roleName(),
                // «Llamadas» solo aparece con el módulo de telefonía activo.
                'abilities' => $user ? array_values(array_diff($user->abilities(), \App\Models\TelephonySetting::enabled() ? [] : ['calls'])) : [],
            ],
            'alerts' => $user ? [
                'unread' => fn () => $user->unreadNotifications()->count(),
                'sound' => (bool) ($user->alert_sound ?? true),
                'vapid' => fn () => Cache::rememberForever('alerts:vapid-public', fn () => AlertSetting::current()->vapid_public_key),
            ] : null,
            'inbox' => $user && $user->can('chat') ? [
                // Conversaciones abiertas con mensajes sin leer (contador del menú).
                'unread' => fn () => \App\Models\Conversation::visibleTo($user)->where('estado', '!=', 'cerrada')
                    ->where('unread_count', '>', 0)
                    ->count(),
                // Líneas de WhatsApp activas: con más de una, la bandeja muestra por cuál va cada chat.
                // Solo las que funcionan: una línea con error de configuración no aparece en la bandeja.
                'lines' => fn () => rescue(fn () => \App\Models\WhatsAppAccount::inboxLines()
                    ->map(fn ($a) => ['id' => $a->id, 'name' => $a->name, 'label' => $a->label(), 'is_default' => $a->is_default])->values(), [], false),
                // Números personales (Evolution) que el usuario atiende: cada uno es una línea más de la bandeja.
                // Solo los conectados (los desvinculados no reciben ni envían).
                'personal' => fn () => rescue(fn () => \App\Models\PersonalAccount::visibleTo($user)->where('status', 'connected')->orderBy('name')->get()
                    ->map(fn ($a) => ['id' => $a->id, 'name' => $a->name, 'phone' => $a->phone, 'connected' => $a->isConnected()])->values(), [], false),
                // Canales con algo conectado además de WhatsApp (para el filtro de la bandeja).
                'channels' => fn () => rescue(fn () => array_merge(
                    \App\Models\MetaPage::where('is_active', true)->exists() ? ['whatsapp', 'messenger', 'instagram'] : ['whatsapp'],
                    \App\Models\WhatsAppGroup::whereNotNull('contact_id')->exists() ? ['group'] : [],
                ), ['whatsapp'], false),
            ] : null,
            // Teléfono web: solo con el modo «Contestar en el navegador» y permiso de llamadas.
            'telephony' => $user && $user->can('calls') ? fn () => rescue(function () {
                $s = \App\Models\TelephonySetting::current();

                return $s->answersInBrowser() ? ['browser' => true, 'provider' => $s->provider] : null;
            }, null, false) : null,
            'flash' => [
                'success' => fn () => $request->session()->get('success'),
                'error'   => fn () => $request->session()->get('error'),
                'conversation_id' => fn () => $request->session()->get('conversation_id'),
                'recoveryCodes' => fn () => $request->session()->get('recoveryCodes'),
                'secret' => fn () => $request->session()->get('secret'),
            ],
        ];
    }
}
