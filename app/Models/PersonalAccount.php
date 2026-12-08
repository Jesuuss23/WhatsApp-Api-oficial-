<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Str;

/**
 * Número de WhatsApp personal vinculado por QR (una instancia de Evolution).
 * Solo lo ven y usan su dueño, los usuarios que él asigne y el administrador.
 */
class PersonalAccount extends Model
{
    public const STATUSES = [
        'pending_qr' => 'Esperando QR',
        'connecting' => 'Conectando',
        'connected' => 'Conectado',
        'disconnected' => 'Desconectado',
        'blocked' => 'Bloqueado o restringido',
    ];

    protected $fillable = [
        'name', 'instance_name', 'instance_token', 'webhook_token', 'status', 'phone', 'profile_name', 'profile_picture_url',
        'user_id', 'min_delay_seconds', 'max_delay_seconds', 'daily_limit',
        'last_connected_at', 'last_disconnected_at', 'disconnect_reason', 'last_error', 'last_webhook_at',
        'history_imported_at', 'webhook_synced_at',
    ];

    protected $hidden = ['instance_token', 'webhook_token'];

    protected $casts = [
        'instance_token' => 'encrypted',
        'last_connected_at' => 'datetime',
        'last_disconnected_at' => 'datetime',
        'last_webhook_at' => 'datetime',
        'history_imported_at' => 'datetime',
        'webhook_synced_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::creating(function (self $account) {
            $account->instance_name ??= 'crm-'.Str::lower(Str::random(10));
            $account->webhook_token ??= Str::random(48);
        });
    }

    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'personal_account_user');
    }

    public function chats(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(PersonalChat::class);
    }

    public function messages(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(PersonalMessage::class);
    }

    /** Envíos de hoy (hora de Lima) que cuentan para el límite diario. */
    public function sentToday(): int
    {
        return $this->messages()->where(fn ($q) => $q->where('status', 'sending')->orWhere('sent_at', '>=', now()->startOfDay()))->count();
    }

    /** Números que el usuario puede ver y usar. */
    public function scopeVisibleTo(Builder $query, User $user): Builder
    {
        if ($user->isSuperAdmin()) {
            return $query;
        }

        return $query->where(fn ($q) => $q->where('user_id', $user->id)
            ->orWhereHas('users', fn ($u) => $u->where('users.id', $user->id)));
    }

    public function canUse(User $user): bool
    {
        return $user->isSuperAdmin() || $this->user_id === $user->id || $this->users()->where('users.id', $user->id)->exists();
    }

    /** Vincular, desconectar, borrar y asignar usuarios: dueño o administrador. */
    public function canManage(User $user): bool
    {
        return $user->isSuperAdmin() || $this->user_id === $user->id;
    }

    public function isConnected(): bool
    {
        return $this->status === 'connected';
    }
}
