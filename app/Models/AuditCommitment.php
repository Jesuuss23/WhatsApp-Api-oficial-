<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Acuerdo tomado en una auditoría, con responsable y fecha, que se revisa en la siguiente. */
class AuditCommitment extends Model
{
    public const STATUSES = ['pending' => 'Pendiente', 'done' => 'Cumplido', 'dropped' => 'Descartado'];

    protected $guarded = ['id'];

    protected $casts = ['done_at' => 'datetime'];

    public function audit()
    {
        return $this->belongsTo(Audit::class);
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function isOverdue(): bool
    {
        return $this->status === 'pending' && $this->due_date && $this->due_date < now('America/Lima')->toDateString();
    }
}
