<?php

namespace App\Models;

use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Notifications\Notifiable;

class User extends Authenticatable
{
    use HasFactory, Notifiable;

    protected $fillable = [
        'name',
        'nombre',
        'apellido',
        'email',
        'password',
        'rol_id',
        'activo',
        'ultima_conexion',
        'esta_en_linea',
    ];

    protected $hidden = [
        'password',
        'remember_token',
    ];

    protected function casts(): array
    {
        return [
            'password' => 'hashed',
            'esta_en_linea' => 'boolean',
            'activo' => 'boolean',
            'ultima_conexion' => 'datetime',
            'ultima_actividad' => 'datetime',
        ];
    }

    public function rol()
    {
        return $this->belongsTo(Role::class, 'rol_id');
    }
    public function internalConversations()
    {
        return $this->belongsToMany(InternalConversation::class, 'internal_conversation_user');
    }
    public function orders()
    {
        return $this->hasMany(Order::class, 'repartidor_id');
    }
}