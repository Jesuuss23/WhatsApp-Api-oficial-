<?php

namespace App\Support;

/**
 * Revisa una URL antes de que el servidor la llame, para que nadie la use
 * contra la red interna (SSRF). Devuelve el motivo del rechazo o null.
 */
class OutboundUrl
{
    /** IPs ya revisadas por dominio, para conectarse justo a esas (ver pin()). */
    private static array $checked = [];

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
        self::$checked[$host] = $ips[0];

        return null;
    }

    /**
     * Opciones de conexión que obligan a usar la IP que problem() revisó. Sin
     * esto, el dominio podría resolver a otra IP (interna) entre la revisión y la
     * llamada, o por IPv6, que gethostbynamel no revisa.
     */
    public static function pin(string $url): array
    {
        $parts = parse_url($url) ?: [];
        $host = strtolower(trim($parts['host'] ?? '', '[]'));
        $ip = self::$checked[$host] ?? null;
        if (! $ip || filter_var($host, FILTER_VALIDATE_IP) || ! defined('CURLOPT_RESOLVE')) {
            return [];
        }
        $port = $parts['port'] ?? (strtolower($parts['scheme'] ?? '') === 'https' ? 443 : 80);

        return ['curl' => [CURLOPT_RESOLVE => ["{$host}:{$port}:{$ip}"]], 'force_ip_resolve' => 'v4'];
    }
}
