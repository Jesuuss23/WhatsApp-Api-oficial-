<?php

namespace App\Http\Controllers;

use App\Models\Contact;
use App\Models\ContactNote;
use Illuminate\Http\Request;

/** Notas internas del equipo sobre un cliente (no se envían por WhatsApp). */
class ContactNoteController extends Controller
{
    public function store(Request $request, Contact $contact)
    {
        $data = $request->validate(['body' => ['required', 'string', 'max:2000']]);

        $note = $contact->notes()->create([
            'user_id' => $request->user()->id,
            'body' => trim($data['body']),
        ]);

        return response()->json(['note' => [
            'id' => $note->id,
            'body' => $note->body,
            'author' => $request->user()->nombre,
            'mine' => true,
            'created_at' => $note->created_at->toIso8601String(),
        ]], 201);
    }

    public function destroy(Request $request, ContactNote $note)
    {
        // Solo el autor o un administrador pueden borrar una nota.
        abort_unless($note->user_id === $request->user()->id || $request->user()->isSuperAdmin(), 403);
        $note->delete();

        return response()->json(['ok' => true]);
    }
}
