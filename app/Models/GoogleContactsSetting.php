<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Conexión con el Google Contacts de la empresa: una sola cuenta de Google
 * (la del dueño o una dedicada) recibe los contactos de WhatsApp API.
 */
class GoogleContactsSetting extends Model
{
    use \App\Models\Concerns\SingleRow;

    /** Grupo de Google donde quedan los contactos del CRM. */
    public const GROUP_NAME = 'CRM WhatsApp';

    protected $fillable = [
        'is_enabled', 'account_email', 'refresh_token', 'access_token', 'access_token_expires_at',
        'group_resource_name', 'sync_token', 'connected_at', 'last_push_at', 'last_pull_at',
        'initial_sync_started_at', 'initial_sync_finished_at', 'last_error', 'last_error_at',
    ];

    protected $hidden = ['refresh_token', 'access_token'];

    protected $casts = [
        'is_enabled' => 'boolean',
        'refresh_token' => 'encrypted',
        'access_token' => 'encrypted',
        'access_token_expires_at' => 'datetime',
        'connected_at' => 'datetime',
        'last_push_at' => 'datetime',
        'last_pull_at' => 'datetime',
        'initial_sync_started_at' => 'datetime',
        'initial_sync_finished_at' => 'datetime',
        'last_error_at' => 'datetime',
    ];

    public static function current(): self
    {
        return static::singleRow();
    }

    public function isConnected(): bool
    {
        return filled($this->refresh_token);
    }

    /** Conectada y encendida: recién entonces se envían y traen contactos. */
    public function isActive(): bool
    {
        return $this->is_enabled && $this->isConnected();
    }

    public static function active(): bool
    {
        return rescue(fn () => (bool) static::query()->orderBy('id')->first()?->isActive(), false, false);
    }

    /** Las credenciales de la app de Google son las del login con Google. */
    public static function appConfigured(): bool
    {
        return filled(config('services.google.client_id')) && filled(config('services.google.client_secret'));
    }

    public function recordError(?string $message): void
    {
        $this->forceFill([
            'last_error' => $message ? mb_substr($message, 0, 500) : null,
            'last_error_at' => $message ? now() : null,
        ])->save();
    }
}
