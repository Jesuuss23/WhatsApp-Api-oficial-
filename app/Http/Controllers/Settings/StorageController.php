<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Models\MediaFile;
use App\Models\StorageConfig;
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

        return Inertia::render('Settings/Storage', [
            'providers' => StorageConfig::PROVIDERS,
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

    public function activate(StorageConfig $config, MediaDisks $disks)
    {
        if ($error = $disks->test($config)) {
            $config->update(['last_error' => $error]);

            return back()->with('error', "No se activó: {$error}");
        }
        StorageConfig::activate($config);
        $config->update(['last_checked_at' => now(), 'last_error' => null]);
        Audit::log('storage.activated', $config, ['name' => $config->name]);

        return back()->with('success', "«{$config->name}» es ahora el almacenamiento activo.");
    }

    /** Volver al disco del servidor (ninguna conexión activa). */
    public function useLocal()
    {
        StorageConfig::activate(null);
        Audit::log('storage.activated', null, ['name' => 'local']);

        return back()->with('success', 'Los archivos nuevos vuelven al disco del servidor.');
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
