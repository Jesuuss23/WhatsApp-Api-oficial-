<?php

namespace App\Console\Commands;

use App\Support\Showcase\ShowcaseData;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * Llena el CRM con la operación de las últimas semanas para mostrarlo funcionando:
 * equipo con horarios, clientes, chats, pedidos, rutas, llamadas, campañas,
 * resúmenes, métricas por operador y auditorías. No toca productos ni Evolution.
 */
class PopulateShowcaseCommand extends Command
{
    protected $signature = 'crm:poblar
        {--dias=45 : Días hacia atrás que se llenan}
        {--dominio= : Dominio de los correos del equipo (por defecto, el de APP_URL)}
        {--clave=Equipo2026! : Contraseña de los usuarios nuevos}
        {--force : No preguntar}';

    protected $description = 'Llena el sistema con datos de operación (equipo, chats, pedidos, reparto, métricas) usando los productos actuales';

    public function handle(): int
    {
        if (! $this->option('force') && ! $this->confirm('Se agregarán clientes, chats, pedidos, rutas y métricas de las últimas semanas a esta base de datos. Los productos y los números de Evolution no se tocan. ¿Continuar?', false)) {
            return self::SUCCESS;
        }

        $domain = $this->option('dominio') ?: $this->domain();
        $data = new ShowcaseData((int) $this->option('dias'), $domain, (string) $this->option('clave'));
        $started = microtime(true);

        try {
            // Sin avisos al cliente, envíos ni sincronizaciones: solo se guardan los datos.
            $summary = Model::withoutEvents(fn () => DB::transaction(fn () => $data->run(fn ($step) => $this->components->info($step))));
        } catch (\RuntimeException $e) {
            $this->components->error($e->getMessage());

            return self::FAILURE;
        }

        $this->newLine();
        $this->table(['Dato', 'Cantidad'], collect($summary)->map(fn ($v, $k) => [$k, number_format($v)])->values()->all());
        $this->table(['Rol', 'Nombre', 'Correo'], $data->log);
        $this->components->info('Contraseña de los usuarios nuevos: '.$this->option('clave').' (los que ya existían conservan la suya).');
        $this->components->info('Listo en '.round(microtime(true) - $started).' s.');

        return self::SUCCESS;
    }

    private function domain(): string
    {
        $host = (string) parse_url((string) config('app.url'), PHP_URL_HOST);

        return $host && str_contains($host, '.') && ! filter_var($host, FILTER_VALIDATE_IP) ? preg_replace('/^(www|crm|app)\./', '', $host) : 'empresa.pe';
    }
}
