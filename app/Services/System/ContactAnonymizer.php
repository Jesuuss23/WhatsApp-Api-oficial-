<?php

namespace App\Services\System;

use App\Models\Contact;
use App\Models\Message;
use App\Models\MessageAttachment;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Borra los datos personales de un contacto (Ley 29733, derecho de
 * cancelación) sin perder las cifras del negocio: los pedidos quedan con sus
 * montos y productos, pero sin nombre, teléfono, dirección ni fotos.
 */
class ContactAnonymizer
{
    /** @return array{messages: int, files: int, orders: int} */
    public function anonymize(Contact $contact): array
    {
        $files = 0;

        return DB::transaction(function () use ($contact, &$files) {
            $conversationIds = $contact->conversations()->pluck('id');

            $files += $this->deleteAttachments(MessageAttachment::whereIn('message_id', Message::where('contact_id', $contact->id)->select('id')));
            $messages = Message::where('contact_id', $contact->id)->delete();

            $orders = 0;
            foreach ($contact->orders()->get() as $order) {
                $photos = [$order->payment_proof_photo, $order->delivery_evidence_photo];
                $order->forceFill([
                    'client_name' => 'Cliente anonimizado',
                    'phone' => '',
                    'address' => '',
                    'reference' => null,
                    'context' => null,
                    'referral_data' => null,
                    'payment_proof_photo' => null,
                    'delivery_evidence_photo' => null,
                ])->save();
                // Después de quitar la referencia: el archivo se borra si nadie más lo usa.
                foreach ($photos as $photo) {
                    $files += self::deletePublicFile($photo);
                }
                $orders++;
            }

            DB::table('ai_alerts')->whereIn('conversation_id', $conversationIds)->update(['key_message' => '[anonimizado]', 'ai_context' => '[anonimizado]']);
            DB::table('ai_turns')->whereIn('conversation_id', $conversationIds)->update(['input' => null, 'tool_calls' => null, 'reply' => null]);
            DB::table('flow_runs')->whereIn('conversation_id', $conversationIds)->update(['variables' => null, 'trigger_data' => null]);
            DB::table('contact_notes')->where('contact_id', $contact->id)->delete();
            $contact->tags()->detach();

            $contact->forceFill([
                'whatsapp_id' => 'anon-'.$contact->id,
                'nombre_whatsapp' => 'Contacto anonimizado',
                'nombre_personalizado' => null,
                'contador_sin_leer' => 0,
            ])->save();

            return ['messages' => $messages, 'files' => $files, 'orders' => $orders];
        });
    }

    /** Borra los archivos de los adjuntos y sus filas. */
    public function deleteAttachments($query): int
    {
        $count = 0;
        $query->select(['id', 'ruta_archivo'])->chunkById(500, function ($rows) use (&$count) {
            MessageAttachment::whereIn('id', $rows->pluck('id'))->delete();
            // Después de borrar las filas: el archivo se borra solo si otro chat no lo comparte.
            foreach ($rows->pluck('ruta_archivo')->unique() as $path) {
                $count += self::deletePublicFile($path);
            }
        });

        return $count;
    }

    /** Las rutas se guardan como "carpeta/archivo" o "/storage/carpeta/archivo". */
    public static function deletePublicFile(?string $path): int
    {
        if (blank($path) || str_starts_with($path, 'http')) {
            return 0;
        }
        $relative = ltrim(preg_replace('#^/?storage/#', '', $path), '/');
        if ($relative === '' || str_contains($relative, '..')) {
            return 0;
        }

        return \App\Support\MediaStore::release($relative) ? 1 : 0;
    }
}
