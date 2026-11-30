<?php

namespace App\Http\Controllers\Alerts;

use App\Http\Controllers\Controller;
use App\Jobs\SendWebPushJob;
use App\Models\AlertRule;
use App\Models\AlertSetting;
use App\Models\Role;
use App\Models\User;
use App\Notifications\SystemAlert;
use App\Services\Alerts\HealthMonitor;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

/**
 * Reglas de alertas (quién recibe qué y por dónde) y monitor de salud.
 */
class AlertSettingsController extends Controller
{
    public function edit()
    {
        $settings = AlertSetting::current();

        return Inertia::render('Settings/Alerts', [
            'rules' => collect(config('alerts.types'))->map(function ($t, $key) {
                $rule = AlertRule::for($key);

                return [
                    'type' => $key,
                    'label' => $t['label'],
                    'is_active' => $rule->is_active,
                    'roles' => $rule->roles ?? [],
                    'user_ids' => $rule->user_ids ?? [],
                    'channels' => $rule->channels ?? [],
                    'severity' => $rule->severity ?? $t['severity'],
                ];
            })->values(),
            'roles' => Role::where('nombre', '!=', config('permissions.super_role'))->orderBy('nombre')->pluck('nombre'),
            'users' => User::where('activo', true)->orderBy('name')->get(['id', 'name']),
            'channels' => config('alerts.channels'),
            'severities' => config('alerts.severities'),
            'settings' => [
                'whatsapp_number' => $settings->whatsapp_number,
                'email' => $settings->email,
                'webhook_silence_hours' => $settings->webhook_silence_hours ?? 12,
            ],
            'health' => $settings->health ?? [],
            'lastHealthAt' => $settings->last_health_at?->diffForHumans(),
            'mailConfigured' => ! in_array(config('mail.default'), ['log', 'array', null], true),
        ]);
    }

    public function update(Request $request)
    {
        $types = array_keys(config('alerts.types'));

        $data = $request->validate([
            'rules' => ['required', 'array'],
            'rules.*.type' => ['required', Rule::in($types)],
            'rules.*.is_active' => ['required', 'boolean'],
            'rules.*.roles' => ['present', 'array'],
            'rules.*.roles.*' => ['string', Rule::exists('roles', 'nombre')],
            'rules.*.user_ids' => ['present', 'array'],
            'rules.*.user_ids.*' => ['integer', Rule::exists('users', 'id')],
            'rules.*.channels' => ['present', 'array'],
            'rules.*.channels.*' => [Rule::in(array_keys(config('alerts.channels')))],
            'rules.*.severity' => ['required', Rule::in(config('alerts.severities'))],
            'settings.whatsapp_number' => ['nullable', 'regex:/^\+?\d{8,15}$/'],
            'settings.email' => ['nullable', 'email', 'max:150'],
            'settings.webhook_silence_hours' => ['required', 'integer', 'min:1', 'max:168'],
        ], [
            'settings.whatsapp_number.regex' => 'El número de WhatsApp debe tener solo dígitos, con código de país (ej. 51987654321).',
        ]);

        foreach ($data['rules'] as $rule) {
            AlertRule::updateOrCreate(['type' => $rule['type']], [
                'is_active' => $rule['is_active'],
                'roles' => array_values($rule['roles']),
                'user_ids' => array_values(array_map('intval', $rule['user_ids'])),
                'channels' => array_values($rule['channels']),
                'severity' => $rule['severity'],
            ]);
        }

        $settings = $data['settings'];
        $settings['whatsapp_number'] = $settings['whatsapp_number'] ? ltrim($settings['whatsapp_number'], '+') : null;
        AlertSetting::current()->update($settings);

        return back()->with('success', 'Reglas de alertas guardadas.');
    }

    /** Envía una alerta de prueba solo a quien la pide, por panel y push. */
    public function test(Request $request)
    {
        $user = $request->user();
        $payload = [
            'id' => (string) Str::uuid(),
            'alert_type' => 'test',
            'label' => 'Prueba',
            'title' => 'Alerta de prueba 🔔',
            'body' => 'Si ves esto, las alertas llegan a este equipo.',
            'severity' => 'media',
            'url' => route('notifications.index', [], false),
            'data' => [],
            'created_at' => now()->toIso8601String(),
        ];

        $user->notify(new SystemAlert($payload));
        dispatch_sync(new SendWebPushJob([$user->id], $payload));

        return back()->with('success', 'Alerta de prueba enviada a tu usuario.');
    }

    public function runHealth(HealthMonitor $monitor)
    {
        $results = $monitor->run();
        $failed = collect($results)->where('status', 'fail')->count();

        return back()->with($failed ? 'error' : 'success', $failed
            ? "Revisión completa: {$failed} chequeo(s) con fallas."
            : 'Revisión completa: todo funciona.');
    }
}
