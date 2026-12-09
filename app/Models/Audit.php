<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Sesión de auditoría interna: el supervisor revisa a sus operadores y al cerrar queda un acta. */
class Audit extends Model
{
    protected $guarded = ['id'];

    protected $casts = [
        'operators_review' => 'array',
        'cost' => 'float',
        'started_at' => 'datetime',
        'closed_at' => 'datetime',
    ];

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function participants()
    {
        return $this->belongsToMany(User::class, 'audit_participants');
    }

    public function commitments()
    {
        return $this->hasMany(AuditCommitment::class);
    }

    public function questions()
    {
        return $this->hasMany(AuditQuestion::class);
    }

    public function isOpen(): bool
    {
        return $this->status === 'open';
    }

    /** Puede entrar a la sala: supervisores con permiso de auditoría y los operadores invitados. */
    public function canJoin(User $user): bool
    {
        return $user->can('audit') || $this->participants()->whereKey($user->id)->exists();
    }

    /** Hilo del asistente de esta sesión. */
    public function thread(): string
    {
        return 'audit-'.$this->id;
    }
}
