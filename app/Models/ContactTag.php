<?php

namespace App\Models;

use App\Services\Flows\FlowTriggers;
use Illuminate\Database\Eloquent\Relations\Pivot;

/**
 * Pivote contacto-etiqueta. Al agregarse una etiqueta se disparan los flujos.
 */
class ContactTag extends Pivot
{
    protected $table = 'contact_tag';

    protected static function booted(): void
    {
        static::created(function (ContactTag $pivot) {
            app(FlowTriggers::class)->tagAdded((int) $pivot->contact_id, (int) $pivot->tag_id);
        });
    }
}
