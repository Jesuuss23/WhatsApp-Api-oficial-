<?php

namespace App\Http\Controllers\System;

use App\Http\Controllers\Controller;
use App\Jobs\RunBackupJob;
use App\Models\ErrorReport;
use App\Models\SystemBackup;
use App\Models\SystemSetting;
use App\Models\WhatsAppAccount;
use App\Services\System\SystemCheck;
use App\Support\Audit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Inertia\Inertia;

/** Pantalla Sistema: estado de la instalación, copias, errores y conservación de datos. */
class SystemController extends Controller
{
    public function index(SystemCheck $check)
    {
        $fmt = fn ($d) => $d?->timezone('America/Lima')->format('d/m/Y H:i');
        $settings = SystemSetting::current();
        $lastWebhook = WhatsAppAccount::where('is_active', true)->max('last_webhook_at');

        return Inertia::render('System/Index', [
            'checks' => $check->run(),
            'stats' => [
                'queue_size' => \App\Services\Alerts\HealthMonitor::queueSize(),
                'queue_driver' => config('queue.default'),
                'cache_driver' => config('cache.default'),
                'last_queue_beat' => ($t = Cache::get('heartbeat:queue')) ? now()->getTimestamp() - (int) $t : null,
                'last_webhook_at' => $lastWebhook ? $fmt(\Illuminate\Support\Carbon::parse($lastWebhook)) : null,
                'backup_disk' => config('backup.disk'),
                'backup_keep_days' => (int) config('backup.keep_days'),
                'verify_database' => filled(config('backup.verify_database')),
            ],
            'backups' => SystemBackup::latest('id')->limit(10)->get()->map(fn (SystemBackup $b) => [
                'id' => $b->id,
                'trigger' => $b->trigger,
                'status' => $b->status,
                'disk' => $b->disk,
                'path' => $b->path,
                'size' => $b->size,
                'error' => $b->error,
                'duration_ms' => $b->duration_ms,
                'verify_result' => $b->verify_result,
                'verify_message' => $b->verify_message,
                'verified_at' => $fmt($b->verified_at),
                'pruned' => $b->pruned_at !== null,
                'created_at' => $fmt($b->created_at),
            ]),
            'errors' => ErrorReport::whereNull('resolved_at')->latest('last_seen_at')->limit(30)->get()->map(fn (ErrorReport $e) => [
                'id' => $e->id,
                'exception' => class_basename($e->exception),
                'message' => $e->message,
                'location' => $e->file ? "{$e->file}:{$e->line}" : null,
                'url' => $e->url,
                'count' => $e->count,
                'first_seen_at' => $fmt($e->first_seen_at),
                'last_seen_at' => $fmt($e->last_seen_at),
            ]),
            'retention' => [
                'retention_messages_days' => $settings->retention_messages_days,
                'retention_media_days' => $settings->retention_media_days,
                'retention_closed_contacts_days' => $settings->retention_closed_contacts_days,
                'last_pruned_at' => $fmt($settings->last_pruned_at),
                'last_prune_stats' => $settings->last_prune_stats,
            ],
        ]);
    }

    public function backup()
    {
        RunBackupJob::dispatch('backup');
        Audit::log('system.backup_requested');

        return back()->with('success', 'Copia en curso. Aparecerá en la lista en unos minutos.');
    }

    public function verify(SystemBackup $backup)
    {
        RunBackupJob::dispatch('verify', $backup->id);

        return back()->with('success', 'Prueba de la copia en curso. El resultado aparecerá en la lista.');
    }

    public function resolveError(ErrorReport $error)
    {
        $error->update(['resolved_at' => now()]);

        return back();
    }

    public function resolveAllErrors()
    {
        ErrorReport::whereNull('resolved_at')->update(['resolved_at' => now()]);

        return back()->with('success', 'Errores marcados como revisados.');
    }

    public function updateRetention(Request $request)
    {
        $data = $request->validate([
            'retention_messages_days' => ['required', 'integer', 'in:0,90,180,365,730,1095'],
            'retention_media_days' => ['required', 'integer', 'in:0,30,90,180,365'],
            'retention_closed_contacts_days' => ['required', 'integer', 'in:0,365,730,1095'],
        ]);

        // Los archivos no pueden durar más que sus mensajes.
        if ($data['retention_messages_days'] && $data['retention_media_days'] > $data['retention_messages_days']) {
            $data['retention_media_days'] = $data['retention_messages_days'];
        }

        $settings = SystemSetting::current();
        $settings->update($data);
        Audit::log('system.retention_updated', $settings, $data);

        return back()->with('success', 'Plazos de conservación guardados. Se aplican cada día a las 3:30.');
    }
}
