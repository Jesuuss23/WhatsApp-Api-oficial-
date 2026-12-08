<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Separa los chats que mezclaban la línea oficial y un número personal: los
 * mensajes de la otra línea pasan a su propio chat del mismo cliente.
 * Un mensaje es de un número personal si guarda personal_account_id, y de la
 * línea oficial si tiene id de Meta (wamid.). Notas y pendientes se quedan.
 */
return new class extends Migration
{
    public function up(): void
    {
        $mixed = DB::table('messages as m')
            ->join('conversations as c', 'c.id', '=', 'm.conversation_id')
            ->where(fn ($q) => $q
                ->where(fn ($w) => $w->whereNotNull('m.personal_account_id')->where(fn ($x) => $x->whereNull('c.personal_account_id')->orWhereColumn('m.personal_account_id', '!=', 'c.personal_account_id')))
                ->orWhere(fn ($w) => $w->whereNotNull('c.personal_account_id')->whereNull('m.personal_account_id')->where('m.meta_message_id', 'like', 'wamid.%')))
            ->distinct()->pluck('m.conversation_id');

        foreach ($mixed as $conversationId) {
            $conversation = DB::table('conversations')->find($conversationId);
            $own = $conversation->personal_account_id;

            $foreign = DB::table('messages')->where('conversation_id', $conversationId)
                ->where(fn ($q) => $own
                    ? $q->where(fn ($w) => $w->whereNotNull('personal_account_id')->where('personal_account_id', '!=', $own))
                        ->orWhere(fn ($w) => $w->whereNull('personal_account_id')->where('meta_message_id', 'like', 'wamid.%'))
                    : $q->whereNotNull('personal_account_id'))
                ->get(['id', 'personal_account_id', 'created_at']);

            foreach ($foreign->groupBy(fn ($m) => (int) $m->personal_account_id) as $line => $messages) {
                $last = $messages->max('created_at');
                $newId = DB::table('conversations')->insertGetId([
                    'contact_id' => $conversation->contact_id,
                    'personal_account_id' => $line ?: null,
                    'whatsapp_account_id' => $line ? null : $conversation->whatsapp_account_id,
                    'estado' => $line ? 'humano' : ($conversation->estado === 'cerrada' ? 'cerrada' : 'humano'),
                    'unread_count' => 0,
                    'created_at' => $messages->min('created_at') ?? now(),
                    'updated_at' => $last ?? now(),
                ]);
                DB::table('messages')->whereIn('id', $messages->pluck('id'))->update(['conversation_id' => $newId]);
            }
        }
    }

    public function down(): void
    {
        // Los chats separados se quedan separados.
    }
};
