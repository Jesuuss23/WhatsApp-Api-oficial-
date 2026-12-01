<?php

namespace App\Http\Controllers;

use App\Models\Message;
use App\Services\TranscriptionService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

class AudioController extends Controller
{
    public function transcribe(Request $request, $messageId)
    {
        $message = Message::findOrFail($messageId);

        if ($message->tipo !== 'audio' || !$message->attachments->first()) {
            return response()->json(['error' => 'El mensaje no es un audio válido'], 400);
        }

        if ($message->transcripcion) {
            return response()->json(['text' => $message->transcripcion]);
        }

        $attachment = $message->attachments->first();
        $transcriptionService = app(TranscriptionService::class);
        $text = \App\Support\MediaStore::withLocalPath($attachment->ruta_archivo, fn (string $local) => $transcriptionService->transcribe($local));

        if ($text) {
            $message->update(['transcripcion' => $text]);
            return response()->json(['text' => $text]);
        }

        return response()->json(['error' => 'No se pudo transcribir el audio'], 500);
    }
}