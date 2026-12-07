<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Conversation extends Model
{
    protected $fillable = [
        'contact_id',
        'whatsapp_account_id',
        'personal_account_id',
        'meta_page_id',
        'user_id',
        'estado',
        'abierta_at',
        'cerrada_at',
        'ultimo_lector_id',
        'cart_reminded_at',
        'assigned_at',
        'assigned_by',
        'queued_at',
        'queue_alerted_at',
    ];

    protected $casts = [
        'cart_reminded_at' => 'datetime',
        'assigned_at' => 'datetime',
        'queued_at' => 'datetime',
        'queue_alerted_at' => 'datetime',
    ];

    /** Estados en los que el chat lo atiende una persona. */
    public const HUMAN_STATES = ['humano', 'pendiente'];

    protected static function booted(): void
    {
        // Pasa a una persona y nadie lo tiene: el reparto automático elige asesor
        // (después de guardar todo, para no asignar algo que se deshace).
        static::saved(function (Conversation $c) {
            if (! ($c->wasRecentlyCreated || $c->wasChanged('estado'))) {
                return;
            }
            if (in_array($c->estado, self::HUMAN_STATES, true)) {
                if ($c->user_id === null) {
                    \Illuminate\Support\Facades\DB::afterCommit(fn () => app(\App\Services\Chat\ChatRouter::class)->route($c));
                }
            } else {
                static::whereKey($c->id)->whereNotNull('queued_at')->update(['queued_at' => null, 'queue_alerted_at' => null]);
            }
        });
    }

    public function contact()
    {
        return $this->belongsTo(Contact::class);
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function flowRuns()
    {
        return $this->hasMany(FlowRun::class);
    }

    public function messages()
    {
        return $this->hasMany(Message::class);
    }
    public function lastAgentMessage()
    {
        return $this->hasOne(Message::class, 'conversation_id')
                    ->where('direccion', 'outgoing')
                    ->whereNotNull('user_id')
                    ->latest();
    }
    public function reads()
    {
        return $this->hasMany(MessageRead::class, 'conversation_id');
    }
    public function unreadCountFor(int $userId): int
    {
        $lastRead = $this->reads()->where('user_id', $userId)->value('read_at');

        return $this->messages()
            ->where('direccion', 'incoming')
            ->when($lastRead, fn($q) => $q->where('created_at', '>', $lastRead))
            ->count();
    }
    public function isReadByAnyone(): bool
    {
        $lastMessage = $this->messages()->latest()->first();
        if (!$lastMessage) return true;

        return $this->reads()->where('read_at', '>=', $lastMessage->created_at)->exists();
    }
    public function ultimoLector()
    {
        return $this->belongsTo(User::class, 'ultimo_lector_id');
    }

    /** Línea de WhatsApp por la que va el chat (null: la principal). */
    public function whatsappAccount()
    {
        return $this->belongsTo(WhatsAppAccount::class, 'whatsapp_account_id');
    }

    /** Página de Facebook por la que llegó un chat de Messenger o Instagram. */
    public function metaPage()
    {
        return $this->belongsTo(MetaPage::class, 'meta_page_id');
    }

    /** Número personal (Evolution) por el que se responde este chat; null = línea oficial. */
    public function personalAccount(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(PersonalAccount::class);
    }

    /**
     * Chats que el usuario puede ver: los de las líneas oficiales y los de los
     * números personales que tiene asignados (el superadministrador ve todos).
     */
    public function scopeVisibleTo(\Illuminate\Database\Eloquent\Builder $query, User $user): \Illuminate\Database\Eloquent\Builder
    {
        if ($user->isSuperAdmin()) {
            return $query;
        }

        return $query->where(fn ($q) => $q->whereNull('personal_account_id')
            ->orWhereIn('personal_account_id', PersonalAccount::visibleTo($user)->select('id')));
    }

    public function isVisibleTo(User $user): bool
    {
        return ! $this->personal_account_id || $user->isSuperAdmin()
            || PersonalAccount::visibleTo($user)->whereKey($this->personal_account_id)->exists();
    }
}
