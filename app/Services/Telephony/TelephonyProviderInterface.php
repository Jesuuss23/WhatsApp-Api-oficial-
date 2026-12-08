<?php

namespace App\Services\Telephony;

use App\Models\Call;
use App\Models\TelephonyNumber;
use Illuminate\Http\Request;

/**
 * Lo que el módulo de telefonía necesita de un proveedor (Twilio, Telnyx).
 * Todo se hace con las credenciales del cliente, en su propia cuenta.
 *
 * $webhooks siempre trae ['voice' => URL de llamada entrante, 'status' => URL de estados].
 */
interface TelephonyProviderInterface
{
    /** 'twilio' | 'telnyx' */
    public function name(): string;

    /**
     * Comprueba las credenciales.
     *
     * @return array{name: ?string, detail: ?string}
     *
     * @throws TelephonyException
     */
    public function verify(): array;

    /**
     * Números activos de la cuenta, en un formato común.
     *
     * @return array<int, array{sid: string, phone_number: string, friendly_name: ?string, voice: bool, current: ?string}>
     *
     * @throws TelephonyException
     */
    public function listNumbers(): array;

    /**
     * Apunta el número a nuestros webhooks. Devuelve sus datos y cómo estaba
     * antes, para poder dejarlo igual al desconectarlo.
     *
     * @return array{phone_number: string, friendly_name: ?string, previous: array<string, ?string>}
     *
     * @throws TelephonyException
     */
    public function connectNumber(string $sid, array $webhooks): array;

    /** @throws TelephonyException */
    public function disconnectNumber(TelephonyNumber $number): void;

    /**
     * Vuelve a escribir las URLs (por ejemplo, tras generar un token nuevo).
     *
     * @param  iterable<TelephonyNumber>  $numbers
     * @return array<int, string> números que fallaron
     */
    public function refreshWebhooks(iterable $numbers, array $webhooks): array;

    /** El aviso viene de verdad del proveedor (firma válida). */
    public function validateWebhook(Request $request): bool;

    /**
     * Precio de una llamada terminada, o null si el proveedor aún no lo tiene.
     *
     * @return array{price: float, unit: string, duration: ?int}|null
     *
     * @throws TelephonyException
     */
    public function callPrice(Call $call): ?array;
}
