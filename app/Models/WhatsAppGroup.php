<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Grupo de WhatsApp creado desde el panel (Groups API). Hasta 8 personas,
 * que entran solo con el enlace de invitación. Su chat vive en la bandeja.
 */
class WhatsAppGroup extends Model
{
    protected $table = 'whatsapp_groups';

    public const STATUSES = [
        'creating' => 'Creándose',
        'active' => 'Activo',
        'suspended' => 'Suspendido',
        'failed' => 'No se creó',
        'deleted' => 'Eliminado',
    ];

    protected $fillable = [
        'whatsapp_account_id', 'group_id', 'request_id', 'subject', 'description', 'approval_required',
        'invite_link', 'status', 'participants', 'join_requests', 'contact_id', 'last_error', 'created_by', 'synced_at',
    ];

    protected $casts = [
        'approval_required' => 'boolean',
        'participants' => 'array',
        'join_requests' => 'array',
        'synced_at' => 'datetime',
    ];

    public function line(): BelongsTo
    {
        return $this->belongsTo(WhatsAppAccount::class, 'whatsapp_account_id');
    }

    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public static function contactKey(string $groupId): string
    {
        return 'grp:'.$groupId;
    }

    public function isLive(): bool
    {
        return in_array($this->status, ['active', 'suspended'], true) && filled($this->group_id);
    }

    /** Contacto del grupo en la bandeja: se crea al confirmarse el grupo. */
    public function ensureContact(): Contact
    {
        $contact = Contact::firstOrCreate(
            ['whatsapp_id' => self::contactKey($this->group_id)],
            ['nombre_whatsapp' => $this->subject, 'channel' => 'group'],
        );
        if ($contact->nombre_whatsapp !== $this->subject) {
            $contact->update(['nombre_whatsapp' => $this->subject]);
        }
        if ($this->contact_id !== $contact->id) {
            $this->forceFill(['contact_id' => $contact->id])->save();
        }

        return $contact;
    }

    /** @param  list<array<string, mixed>>  $list */
    public function addParticipants(array $list): void
    {
        $current = collect($this->participants ?? [])->keyBy('wa_id');
        foreach ($list as $p) {
            $id = (string) ($p['wa_id'] ?? $p['input'] ?? '');
            if ($id !== '') {
                $current[$id] = array_filter([
                    'wa_id' => $id,
                    'name' => $p['name'] ?? $p['username'] ?? ($current[$id]['name'] ?? null),
                    'joined_at' => $current[$id]['joined_at'] ?? now()->toDateTimeString(),
                ]);
            }
        }
        $this->participants = $current->values()->all();
    }

    /** @param  list<string>  $waIds */
    public function removeParticipants(array $waIds): void
    {
        $this->participants = collect($this->participants ?? [])->reject(fn ($p) => in_array($p['wa_id'] ?? null, $waIds, true))->values()->all();
    }

    public function participantName(?string $waId): ?string
    {
        return collect($this->participants ?? [])->firstWhere('wa_id', $waId)['name'] ?? null;
    }
}
