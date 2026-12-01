<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class WhatsAppTemplate extends Model
{
    protected $table = 'whatsapp_templates';

    protected $fillable = [
        'name', 'language', 'category', 'status', 'header_format', 'header_text', 'body', 'footer',
        'buttons', 'body_params', 'header_params', 'supported', 'unsupported_reason', 'synced_at',
    ];

    protected $casts = [
        'buttons' => 'array',
        'body_params' => 'integer',
        'header_params' => 'integer',
        'supported' => 'boolean',
        'synced_at' => 'datetime',
    ];

    public function isUsable(): bool
    {
        return $this->status === 'APPROVED' && $this->supported;
    }

    /** ¿La cabecera necesita una imagen, video o documento? */
    public function needsMedia(): bool
    {
        return in_array($this->header_format, ['IMAGE', 'VIDEO', 'DOCUMENT'], true);
    }

    public static function findByKey(string $name, string $language): ?self
    {
        return static::where('name', $name)->where('language', $language)->first();
    }

    public function toOption(): array
    {
        return [
            'name' => $this->name,
            'language' => $this->language,
            'category' => $this->category,
            'status' => $this->status,
            'header_format' => $this->header_format,
            'header_text' => $this->header_text,
            'body' => $this->body,
            'footer' => $this->footer,
            'buttons' => $this->buttons ?? [],
            'body_params' => $this->body_params,
            'header_params' => $this->header_params,
            'usable' => $this->isUsable(),
            'reason' => $this->status !== 'APPROVED' ? 'Meta aún no la aprueba ('.$this->status.').' : $this->unsupported_reason,
        ];
    }
}
