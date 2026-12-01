<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Conversation extends Model
{
    protected $fillable = [
        'contact_id',
        'user_id',
        'estado',
        'abierta_at',
        'cerrada_at',
        'ultimo_lector_id',
        'cart_reminded_at',
    ];

    protected $casts = ['cart_reminded_at' => 'datetime'];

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
}