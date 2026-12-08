<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Contact extends Model
{
    use HasFactory;

    protected $fillable = [
        'whatsapp_id',
        'whatsapp_lid',
        'channel',
        'nombre_whatsapp',
        'nombre_personalizado',
        'contador_sin_leer',
        'esta_intervenido',
        'marketing_opt_out_at',
        'opt_out_source',
    ];

    protected $casts = ['marketing_opt_out_at' => 'datetime'];

    public function conversations()
    {
        return $this->hasMany(Conversation::class);
    }

    public function messages()
    {
        return $this->hasMany(Message::class);
    }
    public function tags()
    {
        return $this->belongsToMany(Tag::class, 'contact_tag')->using(ContactTag::class);
    }

    public function notes()
    {
        return $this->hasMany(ContactNote::class)->latest();
    }

    public function orders()
    {
        return $this->hasMany(Order::class);
    }

    public const CHANNELS = ['whatsapp' => 'WhatsApp', 'messenger' => 'Messenger', 'instagram' => 'Instagram', 'group' => 'Grupo'];

    public function isWhatsApp(): bool
    {
        return ($this->channel ?? 'whatsapp') === 'whatsapp';
    }

    /** Chat de un grupo de WhatsApp (Groups API). */
    public function isGroup(): bool
    {
        return $this->channel === 'group';
    }

    public function group(): \Illuminate\Database\Eloquent\Relations\HasOne
    {
        return $this->hasOne(WhatsAppGroup::class);
    }

    /** Id en su canal, sin el prefijo «fb:», «ig:» o «grp:» (en un grupo, el id del grupo). */
    public function channelUserId(): string
    {
        return $this->isWhatsApp() ? (string) $this->whatsapp_id : (string) preg_replace('/^(fb|ig|grp):/', '', (string) $this->whatsapp_id);
    }

    /** Teléfono si es de WhatsApp; null en los demás canales. */
    public function phone(): ?string
    {
        return $this->isWhatsApp() && ! str_starts_with((string) $this->whatsapp_id, 'anon-') ? $this->whatsapp_id : null;
    }
}
