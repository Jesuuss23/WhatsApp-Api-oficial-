<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Página de Facebook conectada: recibe Messenger y, si tiene una cuenta de
 * Instagram profesional vinculada, también sus mensajes directos.
 */
class MetaPage extends Model
{
    protected $fillable = [
        'name', 'page_id', 'access_token', 'instagram_account_id', 'instagram_username',
        'messenger_enabled', 'instagram_enabled', 'is_active', 'last_verified_at', 'last_error', 'last_webhook_at',
    ];

    protected $hidden = ['access_token'];

    protected $casts = [
        'access_token' => 'encrypted',
        'messenger_enabled' => 'boolean',
        'instagram_enabled' => 'boolean',
        'is_active' => 'boolean',
        'last_verified_at' => 'datetime',
        'last_webhook_at' => 'datetime',
    ];

    /** Página que recibe un evento: el id es el de la página (Messenger) o el de Instagram. */
    public static function forEvent(string $object, ?string $id): ?self
    {
        if (blank($id)) {
            return null;
        }
        $column = $object === 'instagram' ? 'instagram_account_id' : 'page_id';
        $flag = $object === 'instagram' ? 'instagram_enabled' : 'messenger_enabled';

        return static::query()->where($column, $id)->where('is_active', true)->where($flag, true)->first();
    }
}
