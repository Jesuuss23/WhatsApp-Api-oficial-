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
        'unread_count',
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
        'unread_count' => 'integer',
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

    /**
     * Chats de una línea: la oficial (sin número personal) o un número personal.
     * Un mismo cliente tiene un chat por cada número con el que habla.
     */
    public function scopeOnLine(\Illuminate\Database\Eloquent\Builder $query, ?int $personalAccountId): \Illuminate\Database\Eloquent\Builder
    {
        return $personalAccountId
            ? $query->where('personal_account_id', $personalAccountId)
            : $query->whereNull('personal_account_id');
    }

    /** Chat abierto del cliente en esa línea. */
    public static function openFor(int $contactId, ?int $personalAccountId = null): ?self
    {
        return static::where('contact_id', $contactId)->onLine($personalAccountId)->where('estado', '!=', 'cerrada')->latest('id')->first();
    }

    /**
     * Otros números con los que habló este cliente (el chat más reciente de cada uno).
     *
     * @return list<array{conversation_id: int, line: string, personal: bool, visible: bool, estado: string, last_at: ?string}>
     */
    public function otherLines(?User $user = null): array
    {
        return static::with('personalAccount:id,name,phone')
            ->where('contact_id', $this->contact_id)
            ->whereKeyNot($this->id)
            ->where(fn ($q) => $this->personal_account_id
                ? $q->whereNull('personal_account_id')->orWhere('personal_account_id', '!=', $this->personal_account_id)
                : $q->whereNotNull('personal_account_id'))
            ->orderByDesc('updated_at')->orderByDesc('id')
            ->get()
            ->unique(fn (self $c) => (int) $c->personal_account_id)
            ->map(fn (self $c) => [
                'conversation_id' => $c->id,
                'line' => $c->personal_account_id ? ($c->personalAccount?->name ?? 'Número personal').' (Evolution)' : 'API WhatsApp',
                'personal' => (bool) $c->personal_account_id,
                'visible' => ! $user || $c->isVisibleTo($user),
                'estado' => $c->estado,
                'last_at' => $c->updated_at?->toIso8601String(),
            ])->values()->all();
    }

    /** SQL: ¿el cliente también tiene chat por otra línea? (para la lista, sin consultas extra) */
    public static function otherLinesSql(): string
    {
        return '(select count(distinct coalesce(c2.personal_account_id, 0)) from conversations c2 where c2.contact_id = conversations.contact_id '
            .'and coalesce(c2.personal_account_id, 0) <> coalesce(conversations.personal_account_id, 0))';
    }
}
