<?php

namespace App\Services\Telephony;

use App\Models\TelephonySetting;

/** Crea el cliente del proveedor con las credenciales guardadas. */
class TelephonyProviders
{
    public const NAMES = ['twilio' => 'Twilio', 'telnyx' => 'Telnyx'];

    /** @throws TelephonyException */
    public static function make(?TelephonySetting $settings = null, ?string $provider = null): TelephonyProviderInterface
    {
        $settings ??= TelephonySetting::current();
        $provider ??= $settings->provider;

        if (! $settings->hasCredentials($provider)) {
            throw new TelephonyException('Faltan las credenciales de '.(self::NAMES[$provider] ?? $provider).'.');
        }

        return match ($provider) {
            'telnyx' => new TelnyxClient($settings->telnyx_api_key, $settings->telnyx_public_key, $settings),
            default => new TwilioClient($settings->account_sid, $settings->auth_token, $settings),
        };
    }
}
