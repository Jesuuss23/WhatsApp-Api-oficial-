<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Models\MediaFile;
use App\Jobs\MigrateStorageFilesJob;
use App\Models\StorageConfig;
use App\Models\StorageMigration;
use App\Services\Storage\MediaDisks;
use App\Support\Audit;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

/**
 * Panel de almacenamiento: conexiones S3 / Cloudflare R2, prueba real y cuál
 * está activa. Sin ninguna activa, los archivos van al disco del servidor.
 */
class StorageController extends Controller
{
    public function index()
    {
        $counts = MediaFile::query()->selectRaw('storage_config_id, COUNT(*) as files, COALESCE(SUM(size), 0) as bytes')
            ->groupBy('storage_config_id')->get()->keyBy(fn ($r) => $r->storage_config_id ?? 'local');

        $migration = StorageMigration::open()->latest('id')->first()
            ?? StorageMigration::where('finished_at', '>=', now()->subDay())->latest('id')->first();

        return Inertia::render('Settings/Storage', [
            'providers' => StorageConfig::PROVIDERS,
            'migration' => $migration?->toPanel(),
            'local' => ['files' => (int) ($counts['local']->files ?? 0), 'bytes' => (int) ($counts['local']->bytes ?? 0)],
            'configs' => StorageConfig::orderByDesc('is_active')->orderBy('name')->get()->map(fn (StorageConfig $c) => [
                'id' => $c->id,
                'name' => $c->name,
                'provider' => $c->provider,
                'endpoint' => $c->endpoint,
                'region' => $c->region,
                'bucket' => $c->bucket,
                'public_url' => $c->public_url,
                'use_path_style' => $c->use_path_style,
                'is_active' => $c->is_active,
                'read_only' => $c->read_only,
                'access_key_masked' => $c->maskedKey(),
                'last_checked_at' => $c->last_checked_at?->toIso8601String(),
                'last_error' => $c->last_error,
                'files' => (int) ($counts[$c->id]->files ?? 0),
                'bytes' => (int) ($counts[$c->id]->bytes ?? 0),
            ]),
        ]);
    }

    public function store(Request $request, MediaDisks $disks)
    {
        $config = new StorageConfig;
        $this->fill($config, $request, true);
        $config->save();
        Audit::log('storage.created', $config, ['name' => $config->name, 'provider' => $config->provider, 'bucket' => $config->bucket]);

        return $this->check($config, $disks, 'Conexión guardada');
    }

    public function update(Request $request, StorageConfig $config, MediaDisks $disks)
    {
        $this->fill($config, $request, false);
        $config->save();
        Audit::log('storage.updated', $config, ['name' => $config->name, 'bucket' => $config->bucket]);

        return $this->check($config, $disks, 'Conexión actualizada');
    }

    public function test(StorageConfig $config, MediaDisks $disks)
    {
        return $this->check($config, $disks, 'Conexión probada');
    }

    public function activate(Request $request, StorageConfig $config, MediaDisks $disks)
    {
        $choice = $this->switchChoice($request);
        if ($blocked = $this->blockedByOpenMigration()) {
            return $blocked;
        }
        if ($error = $disks->test($config)) {
            $config->update(['last_error' => $error]);

            return back()->with('error', "No se activó: {$error}");
        }
        $config->update(['last_checked_at' => now(), 'last_error' => null]);

        return $this->switchTo($config, $choice, $request);
    }

    /** Volver al disco del servidor (ninguna conexión activa). */
    public function useLocal(Request $request)
    {
        $choice = $this->switchChoice($request);
        if ($blocked = $this->blockedByOpenMigration()) {
            return $blocked;
        }

        return $this->switchTo(null, $choice, $request);
    }

    public function pauseMigration(StorageMigration $migration)
    {
        if (in_array($migration->status, ['pending', 'running'], true)) {
            $migration->update(['status' => 'paused']);
            Audit::log('storage.migration_paused', $migration);
        }

        return back()->with('success', 'Migración en pausa. Los archivos ya movidos se quedan en su nuevo lugar.');
    }

    public function resumeMigration(StorageMigration $migration)
    {
        if ($migration->status === 'paused') {
            $migration->update(['status' => $migration->started_at ? 'running' : 'pending']);
            Audit::log('storage.migration_resumed', $migration);
            MigrateStorageFilesJob::dispatch($migration->id);
        }

        return back()->with('success', 'Migración reanudada.');
    }

    public function cancelMigration(StorageMigration $migration)
    {
        if ($migration->isOpen()) {
            $migration->update(['status' => 'cancelled', 'finished_at' => now()]);
            Audit::log('storage.migration_cancelled', $migration);
        }

        return back()->with('success', 'Migración cancelada. Cada archivo sigue leyéndose desde donde quedó.');
    }

    /** @return array{mode: string, delete_source: bool} */
    protected function switchChoice(Request $request): array
    {
        $data = $request->validate([
            'mode' => ['required', Rule::in(['new_only', 'migrate'])],
            'delete_source' => ['boolean'],
        ], ['mode.required' => 'Elige qué hacer con los archivos que ya existen.']);

        return ['mode' => $data['mode'], 'delete_source' => $data['mode'] === 'migrate' && (bool) ($data['delete_source'] ?? false)];
    }

    protected function blockedByOpenMigration()
    {
        return StorageMigration::open()->exists()
            ? back()->with('error', 'Hay una migración de archivos en curso. Espera a que termine o cancélala antes de cambiar de almacenamiento.')
            : null;
    }

    protected function switchTo(?StorageConfig $config, array $choice, Request $request)
    {
        $previous = StorageConfig::active();
        $name = $config?->name ?? 'Disco del servidor';
        StorageConfig::activate($config);
        Audit::log('storage.activated', $config, ['name' => $name] + $choice);

        if ($choice['mode'] === 'new_only') {
            // La conexión anterior queda solo para leer lo que ya guardó.
            $previous?->update(['read_only' => true]);

            return back()->with('success', "Los archivos nuevos van a «{$name}». Los anteriores se siguen leyendo desde donde están.");
        }

        $migration = StorageMigration::create([
            'target_storage_config_id' => $config?->id,
            'target_name' => $name,
            'delete_source' => $choice['delete_source'],
            'user_id' => $request->user()->id,
        ]);
        MigrateStorageFilesJob::dispatch($migration->id);

        return back()->with('success', "Los archivos nuevos van a «{$name}» y los existentes se están moviendo en segundo plano.");
    }

    public function destroy(StorageConfig $config)
    {
        if ($config->is_active) {
            return back()->with('error', 'Primero activa otra conexión o el disco del servidor.');
        }
        if ($count = $config->files()->count()) {
            return back()->with('error', "No se puede eliminar: tiene {$count} archivo(s) guardados. Muévelos antes a otra conexión.");
        }
        Audit::log('storage.deleted', $config, ['name' => $config->name]);
        $config->delete();

        return back()->with('success', 'Conexión eliminada.');
    }

    protected function fill(StorageConfig $config, Request $request, bool $creating): void
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:80'],
            'provider' => ['required', Rule::in(array_keys(StorageConfig::PROVIDERS))],
            'endpoint' => ['nullable', 'url:https,http', 'max:255', Rule::requiredIf($request->input('provider') === 'r2')],
            'region' => ['nullable', 'string', 'max:40'],
            'bucket' => ['required', 'string', 'max:120', 'regex:/^[a-z0-9][a-z0-9.\-]{1,118}[a-z0-9]$/'],
            'access_key_id' => [$creating ? 'required' : 'nullable', 'string', 'max:255'],
            'secret_access_key' => [$creating ? 'required' : 'nullable', 'string', 'max:255'],
            'public_url' => ['nullable', 'url:https,http', 'max:255'],
            'use_path_style' => ['boolean'],
        ], [
            'endpoint.required' => 'Cloudflare R2 necesita el endpoint: https://<ID de cuenta>.r2.cloudflarestorage.com',
            'endpoint.url' => 'Escribe la dirección completa, con https://',
            'bucket.regex' => 'El nombre del bucket va en minúsculas, sin espacios.',
        ]);

        $config->fill([
            'name' => $data['name'],
            'provider' => $data['provider'],
            'endpoint' => filled($data['endpoint'] ?? null) ? rtrim($data['endpoint'], '/') : null,
            'region' => ($data['region'] ?? null) ?: ($data['provider'] === 'r2' ? 'auto' : 'us-east-1'),
            'bucket' => $data['bucket'],
            'public_url' => filled($data['public_url'] ?? null) ? rtrim($data['public_url'], '/') : null,
            'use_path_style' => (bool) ($data['use_path_style'] ?? false),
        ]);
        // Las llaves vacías al editar significan «no cambiar».
        foreach (['access_key_id', 'secret_access_key'] as $key) {
            if (filled($data[$key] ?? null)) {
                $config->{$key} = trim($data[$key]);
            }
        }
    }

    protected function check(StorageConfig $config, MediaDisks $disks, string $done)
    {
        if ($error = $disks->test($config)) {
            $config->update(['last_error' => $error]);

            return back()->with('error', "{$done}, pero no funciona: {$error}");
        }
        $config->update(['last_checked_at' => now(), 'last_error' => null]);

        return back()->with('success', "{$done}: subió, leyó y borró un archivo de prueba sin problemas.");
    }
}
