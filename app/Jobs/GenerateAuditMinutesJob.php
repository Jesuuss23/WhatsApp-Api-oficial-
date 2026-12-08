<?php

namespace App\Jobs;

use App\Models\Audit;
use App\Services\Audit\AuditMinutes;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/** Al cerrar una auditoría: transcripción de la reunión (si se grabó) y acta con IA. */
class GenerateAuditMinutesJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public int $timeout = 900;

    public function __construct(public int $auditId) {}

    public function handle(AuditMinutes $minutes): void
    {
        $audit = Audit::find($this->auditId);
        if (! $audit) {
            return;
        }

        try {
            $minutes->generate($audit);
        } finally {
            $audit->forceFill(['status' => 'closed', 'closed_at' => $audit->closed_at ?? now()])->save();
        }
    }
}
