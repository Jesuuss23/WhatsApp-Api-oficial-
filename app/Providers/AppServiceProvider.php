<?php

namespace App\Providers;

use App\Models\AiAlert;
use App\Models\Order;
use App\Models\User;
use App\Observers\AiAlertObserver;
use App\Observers\OrderObserver;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Facades\Vite;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Una instancia por petición o trabajo de la cola: los discos se arman una vez y se renuevan entre trabajos.
        $this->app->scoped(\App\Services\Storage\MediaDisks::class);

        // Al entrar con llave de acceso se registra el dispositivo y se audita.
        $this->app->singleton(\Laravel\Passkeys\Contracts\PasskeyLoginResponse::class, \App\Http\Responses\PasskeyLoginResponse::class);
    }

    public function boot(): void
    {
        Vite::prefetch(concurrency: 3);

        if ($this->app->isProduction()) {
            URL::forceScheme('https');
        }

        Password::defaults(fn () => $this->app->isProduction()
            ? Password::min(10)->letters()->mixedCase()->numbers()->uncompromised()
            : Password::min(8));

        AiAlert::observe(AiAlertObserver::class);
        Order::observe(OrderObserver::class);

        $this->registerPermissions();
        $this->registerRateLimiters();
        $this->registerWebhookEvents();

        \Illuminate\Support\Facades\Event::listen(\Laravel\Passkeys\Events\PasskeyRegistered::class, fn ($e) => \App\Support\Audit::log('passkey.registered', $e->user, ['name' => $e->passkey->name]));

        // Una llave de acceso válida no salta las reglas: usuario activo y redes del Superadministrador.
        \Laravel\Passkeys\Passkeys::authorizeLoginUsing(function (Request $request, $user) {
            app(\App\Services\Auth\LoginFlow::class)->ensureAllowed($request, $user, 'credential');

            return true;
        });
    }

    /**
     * Registra un Gate por cada permiso definido en config/permissions.php.
     */
    protected function registerPermissions(): void
    {
        Gate::before(function (User $user) {
            return $user->isSuperAdmin() ? true : null;
        });

        foreach (config('permissions.abilities', []) as $ability => $roles) {
            Gate::define($ability, fn (User $user) => $user->hasAnyRole($roles));
        }
    }

    /** Webhooks salientes (Configuración → API e integraciones). Sin destinos no cuestan nada. */
    protected function registerWebhookEvents(): void
    {
        $webhooks = fn () => app(\App\Services\Integrations\Webhooks::class);

        \App\Models\Contact::created(fn ($contact) => $webhooks()->contactCreated($contact));
        \App\Models\Message::created(function ($message) use ($webhooks) {
            if ($message->direccion === 'incoming') {
                $webhooks()->messageReceived($message);
                \App\Support\PushEvents::customerMessage($message);
            }
        });
        \App\Models\Conversation::updated(function ($conversation) use ($webhooks) {
            if ($conversation->wasChanged('estado') && $conversation->estado === 'cerrada') {
                $webhooks()->conversationClosed($conversation);
            }
        });
    }

    protected function registerRateLimiters(): void
    {
        // API pública: por token (integración), no por IP.
        RateLimiter::for('api', function (Request $request) {
            return Limit::perMinute((int) config('api.rate_limit', 120))->by('api:'.(($user = $request->user()) && method_exists($user, 'currentAccessToken') ? $user->currentAccessToken()?->id : $request->ip()));
        });

        RateLimiter::for('webhooks', function (Request $request) {
            return Limit::perMinute(600)->by($request->ip());
        });
    }
}
