<?php

namespace App\Services\Telephony;

use App\Models\Call;
use App\Models\TelephonyAgent;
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

    /**
     * Token para que el teléfono web del agente se registre y reciba llamadas.
     * Crea en la cuenta del cliente lo que haga falta (API Key o credencial SIP).
     *
     * @return array{token: string, identity: string, expires_in: int}
     *
     * @throws TelephonyException
     */
    public function webToken(TelephonyAgent $agent): array;

    /**
     * Destino del agente dentro de un <Dial>: ['client', 'agent_5'] o ['sip', 'sip:…'].
     *
     * @return array{0: string, 1: string}|null null si el agente aún no tiene identidad
     */
    public function agentTarget(TelephonyAgent $agent): ?array;

    /**
     * Llamada saliente: primero timbra el navegador del agente y, al contestar,
     * el proveedor pide $urls['answer'] (que marca al cliente). Devuelve el CallSid.
     *
     * @param  array{answer: string, status: string}  $urls
     *
     * @throws TelephonyException
     */
    public function startOutbound(TelephonyAgent $agent, string $from, array $urls): string;

    /**
     * Descarga una grabación (mensaje de voz o llamada) del proveedor.
     *
     * @return array{contents: string, extension: string}
     *
     * @throws TelephonyException
     */
    public function downloadRecording(string $url): array;

    /**
     * Borra la grabación en el proveedor (ya quedó en nuestro almacenamiento).
     *
     * @throws TelephonyException
     */
    public function deleteRecording(Call $call): void;
}
