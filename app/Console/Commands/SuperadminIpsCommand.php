<?php

namespace App\Console\Commands;

use App\Services\Auth\IpGuard;
use Illuminate\Console\Command;

/**
 * Plan de rescate si el Superadministrador queda fuera por la lista de redes
 * (cambió la IP de la oficina, se cayó la VPN…). Se corre en el servidor.
 */
class SuperadminIpsCommand extends Command
{
    protected $signature = 'security:superadmin-ips {--add=* : IP o rango a permitir} {--clear : Quitar la restricción}';

    protected $description = 'Muestra, amplía o quita las redes desde las que puede entrar el Superadministrador';

    public function handle(IpGuard $ips): int
    {
        if ($this->option('clear')) {
            $ips->save([]);
            $this->info('Restricción quitada: el Superadministrador puede entrar desde cualquier red.');

            return self::SUCCESS;
        }

        if ($add = $this->option('add')) {
            foreach ($add as $entry) {
                if (! IpGuard::isValid($entry)) {
                    $this->error("«{$entry}» no es una IP ni un rango válido.");

                    return self::FAILURE;
                }
            }
            $ips->save([...$ips->allowed(), ...$add]);
        }

        $list = $ips->allowed();
        $this->line($list === [] ? 'Sin restricción: el Superadministrador puede entrar desde cualquier red.' : 'Redes permitidas: '.implode(', ', $list));

        return self::SUCCESS;
    }
}
