<?php

namespace App\Services\Payments;

use App\Models\CulqiSetting;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * Cliente mínimo de la API v2 de Culqi (lado servidor, con la llave secreta).
 */
class CulqiClient
{
    public const BASE_URL = 'https://api.culqi.com/v2';

    public function __construct(private CulqiSetting $settings) {}

    public static function make(): self
    {
        return new self(CulqiSetting::current());
    }

    /**
     * Cobro con el token que generó el Checkout (tarjeta o Yape).
     */
    public function createCharge(int $amountCents, string $currency, string $email, string $sourceId, array $metadata = [], ?string $description = null): array
    {
        return $this->post('/charges', array_filter([
            'amount' => $amountCents,
            'currency_code' => $currency,
            'email' => $email,
            'source_id' => $sourceId,
            'description' => $description ? mb_substr($description, 0, 80) : null,
            'metadata' => $metadata ?: null,
        ], fn ($v) => $v !== null));
    }

    public function getCharge(string $id): array
    {
        return $this->get('/charges/'.rawurlencode($id));
    }

    /**
     * Orden de pago para Yape, billeteras, PagoEfectivo y Cuotéalo.
     */
    public function createOrder(int $amountCents, string $currency, string $description, string $orderNumber, array $client, int $expiresAt, array $metadata = []): array
    {
        return $this->post('/orders', [
            'amount' => $amountCents,
            'currency_code' => $currency,
            'description' => mb_substr($description, 0, 80),
            'order_number' => $orderNumber,
            'client_details' => $client,
            'expiration_date' => $expiresAt,
            'confirm' => false,
            'metadata' => $metadata ?: new \stdClass,
        ]);
    }

    public function getOrder(string $id): array
    {
        return $this->get('/orders/'.rawurlencode($id));
    }

    public function refund(string $chargeId, int $amountCents, string $reason = 'solicitud_comprador'): array
    {
        return $this->post('/refunds', [
            'amount' => $amountCents,
            'charge_id' => $chargeId,
            'reason' => $reason,
        ]);
    }

    /** Valida la llave secreta con una consulta de solo lectura. */
    public function ping(): void
    {
        $this->get('/charges', ['limit' => 1]);
    }

    // ------------------------------------------------------------------

    private function post(string $path, array $body): array
    {
        return $this->handle(fn () => $this->http()->post(self::BASE_URL.$path, $body));
    }

    private function get(string $path, array $query = []): array
    {
        return $this->handle(fn () => $this->http()->get(self::BASE_URL.$path, $query));
    }

    private function http()
    {
        $secret = $this->settings->secretKey();
        if (blank($secret)) {
            throw new CulqiException('Falta la llave secreta de Culqi para el modo '.$this->settings->mode.'.');
        }

        return Http::withToken($secret)->acceptJson()->asJson()->timeout(30);
    }

    private function handle(callable $request): array
    {
        try {
            /** @var Response $response */
            $response = $request();
        } catch (ConnectionException $e) {
            throw new CulqiException('No se pudo conectar con Culqi: '.$e->getMessage());
        }

        $json = $response->json() ?? [];

        if ($response->failed()) {
            $message = $json['merchant_message'] ?? $json['user_message'] ?? $json['message'] ?? ('Culqi respondió '.$response->status());

            throw new CulqiException($message, $response->status(), is_array($json) ? $json : []);
        }

        return is_array($json) ? $json : [];
    }

    /** ¿El cargo devuelto por Culqi es una venta exitosa? */
    public static function chargeSucceeded(array $charge): bool
    {
        if (($charge['object'] ?? null) !== 'charge') {
            return false;
        }

        $type = $charge['outcome']['type'] ?? $charge['response_code'] ?? null;

        return $type === 'venta_exitosa';
    }

    /** ¿La orden de Culqi está pagada? */
    public static function orderPaid(array $order): bool
    {
        return ($order['object'] ?? null) === 'order' && ($order['state'] ?? null) === 'paid';
    }
}
