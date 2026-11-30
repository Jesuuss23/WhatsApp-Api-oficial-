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
            return new self(
                $account->access_token,
                $account->phone_number_id,
                $account->business_account_id,
                $account->app_secret,
                $account->verify_token,
                $account->graph_version ?: 'v21.0',
                $account,
            );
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
