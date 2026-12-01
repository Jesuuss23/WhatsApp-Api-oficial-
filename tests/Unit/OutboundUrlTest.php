<?php

namespace Tests\Unit;

use App\Support\OutboundUrl;
use PHPUnit\Framework\TestCase;

class OutboundUrlTest extends TestCase
{
    public function test_internal_addresses_are_rejected(): void
    {
        foreach (['http://127.0.0.1/x', 'http://10.0.0.5', 'http://169.254.169.254/latest', 'http://localhost:8080', 'ftp://ejemplo.pe', 'http://[::1]/'] as $url) {
            $this->assertNotNull(OutboundUrl::problem($url), $url);
        }
        $this->assertNull(OutboundUrl::problem('https://8.8.8.8/hook'));
    }

    public function test_connection_is_pinned_to_the_checked_ip(): void
    {
        $checked = (new \ReflectionClass(OutboundUrl::class))->getProperty('checked');
        $checked->setValue(null, ['erp.ejemplo.pe' => '203.0.113.7']);

        $this->assertSame(
            ['curl' => [CURLOPT_RESOLVE => ['erp.ejemplo.pe:443:203.0.113.7']], 'force_ip_resolve' => 'v4'],
            OutboundUrl::pin('https://erp.ejemplo.pe/api/pedidos'),
        );
        $this->assertSame(['erp.ejemplo.pe:8080:203.0.113.7'], OutboundUrl::pin('http://erp.ejemplo.pe:8080/x')['curl'][CURLOPT_RESOLVE]);
        $this->assertSame([], OutboundUrl::pin('https://otro.pe/x'), 'sin revisar, no se fija nada');
        $this->assertSame([], OutboundUrl::pin('https://8.8.8.8/x'));
    }
}
