<?php

namespace App\Services\WhatsApp;

use App\Models\WhatsAppAccount;
use Illuminate\Support\Facades\Schema;

/**
 * Credenciales de WhatsApp vigentes: primero la cuenta configurada en el
 * panel y, si no hay ninguna, las variables WHATSAPP_* del .env.
 */
class WhatsAppConfig
{
    public function __construct(
        public readonly ?string $accessToken,
        public readonly ?string $phoneNumberId,
        public readonly ?string $businessAccountId,
        public readonly ?string $appSecret,
        public readonly ?string $verifyToken,
        public readonly string $graphVersion,
        public readonly ?WhatsAppAccount $account = null,
    ) {}

    public static function resolve(): self
    {
        $account = self::account();

        if ($account) {
            return self::forAccount($account);
        }

        return new self(
            config('services.whatsapp.token'),
            config('services.whatsapp.phone_number_id'),
            config('services.whatsapp.business_account_id'),
            config('services.whatsapp.app_secret'),
            config('services.whatsapp.verify_token'),
            config('services.whatsapp.graph_version', 'v21.0'),
        );
    }

    /**
     * Credenciales de una línea. Lo que la línea deja vacío (token, cuenta de
     * negocio, secretos) se toma de la principal o del .env: lo normal es que
     * todos los números estén en la misma app y la misma cuenta de Meta.
     */
    public static function forAccount(?WhatsAppAccount $account): self
    {
        if (! $account) {
            return self::resolve();
        }
        $base = $account->is_default ? null : self::fallbackFor($account);

        return new self(
            $account->access_token ?: $base?->accessToken,
            $account->phone_number_id,
            $account->business_account_id ?: $base?->businessAccountId,
            $account->app_secret ?: $base?->appSecret,
            $account->verify_token ?: $base?->verifyToken,
            $account->graph_version ?: ($base?->graphVersion ?? 'v21.0'),
            $account,
        );
    }

    /** Línea por la que va un chat (la principal si no tiene una). */
    public static function forConversation(?\App\Models\Conversation $conversation): self
    {
        $account = $conversation?->whatsapp_account_id ? WhatsAppAccount::find($conversation->whatsapp_account_id) : null;

        return $account && $account->is_active ? self::forAccount($account) : self::resolve();
    }

    /**
     * Secretos de todas las líneas activas (y del .env), sin repetir: cada número
     * puede estar en una app de Meta distinta y firmar con su propio secreto.
     *
     * @return list<string>
     */
    public static function appSecrets(): array
    {
        return self::allLines()->map(fn ($c) => (string) $c->appSecret)->push((string) config('services.whatsapp.app_secret'))
            ->filter()->unique()->values()->all();
    }

    /** @return list<string> */
    public static function verifyTokens(): array
    {
        return self::allLines()->map(fn ($c) => (string) $c->verifyToken)->push((string) config('services.whatsapp.verify_token'))
            ->filter()->unique()->values()->all();
    }

    private static function allLines(): \Illuminate\Support\Collection
    {
        try {
            return WhatsAppAccount::lines()->toBase()->map(fn ($a) => self::forAccount($a));
        } catch (\Throwable) {
            return collect();
        }
    }

    private static function fallbackFor(WhatsAppAccount $account): self
    {
        $default = self::account();

        return $default && $default->id !== $account->id ? self::forAccount($default) : new self(
            config('services.whatsapp.token'),
            config('services.whatsapp.phone_number_id'),
            config('services.whatsapp.business_account_id'),
            config('services.whatsapp.app_secret'),
            config('services.whatsapp.verify_token'),
            config('services.whatsapp.graph_version', 'v21.0'),
        );
    }

    public function baseUrl(): string
    {
        return 'https://graph.facebook.com/'.trim($this->graphVersion, '/').'/';
    }

    public function isConfigured(): bool
    {
        return filled($this->accessToken) && filled($this->phoneNumberId);
    }

    protected static function account(): ?WhatsAppAccount
    {
        try {
            return WhatsAppAccount::current();
        } catch (\Throwable) {
            // Tabla aún no migrada (instalación nueva): se usa el .env.
            return null;
        }
    }
}
