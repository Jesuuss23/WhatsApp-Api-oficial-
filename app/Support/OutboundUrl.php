<?php

namespace App\Support;

/**
 * Revisa una URL antes de que el servidor la llame, para que nadie la use
 * contra la red interna (SSRF). Devuelve el motivo del rechazo o null.
 */
class OutboundUrl
{
    public static function problem(string $url, bool $allowPrivate = false): ?string
    {
        $parts = parse_url($url);
        if (! $parts || ! in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true) || empty($parts['host'])) {
            return 'La URL no es válida.';
        }
        if ($allowPrivate) {
            return null;
        }

        $host = strtolower(trim($parts['host'], '[]'));
        if ($host === 'localhost' || str_ends_with($host, '.local') || str_ends_with($host, '.internal')) {
            return 'No se permiten direcciones internas.';
        }

        $ips = filter_var($host, FILTER_VALIDATE_IP) ? [$host] : (gethostbynamel($host) ?: []);
        if (! $ips) {
            return 'No se pudo resolver el dominio.';
        }
        foreach ($ips as $ip) {
            if (! filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
                return 'No se permiten direcciones internas.';
            }
        }

        return null;
    }
}
