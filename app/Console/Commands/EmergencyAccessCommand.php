<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\Auth\EmergencyAccess;
use App\Support\Audit;
use Illuminate\Console\Command;

class EmergencyAccessCommand extends Command
{
    protected $signature = 'security:emergency-access {email : Correo del Superadministrador}';

    protected $description = 'Genera un enlace de un solo uso (15 min) para que un Superadministrador entre sin código ni restricción de red';

    public function handle(EmergencyAccess $access): int
    {
        $user = User::where('email', $this->argument('email'))->first();
        if (! $user || ! $user->isSuperAdmin() || ! $user->activo) {
            $this->error('Solo para un Superadministrador activo.');

            return self::FAILURE;
        }

        $url = $access->issue($user);
        Audit::log('security.emergency_issued', $user);
        $this->info('Enlace de emergencia (un solo uso, vence en '.EmergencyAccess::MINUTES.' minutos):');
        $this->line($url);
        $this->line('Al entrar, configura de nuevo el segundo factor y revisa las redes permitidas.');

        return self::SUCCESS;
    }
}
