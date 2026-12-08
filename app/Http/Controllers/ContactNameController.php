<?php

namespace App\Http\Controllers;

use App\Jobs\PushContactToGoogleJob;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\GoogleContactsSetting;
use App\Support\Audit;
use App\Support\ConversationPresenter;
use Illuminate\Http\Request;

/** Nombre del cliente que pone el equipo (si lo deja vacío se usa el de WhatsApp). */
class ContactNameController extends Controller
{
    public function update(Request $request, Contact $contact)
    {
        $this->ensureVisible($request, $contact);
        $data = $request->validate(['name' => 'nullable|string|max:100']);
        $name = filled($data['name'] ?? null) ? trim($data['name']) : null;
        $before = $contact->nombre_personalizado;

        $contact->update(['nombre_personalizado' => $name]);
        if ($before !== $name) {
            Audit::log('contact.renamed', $contact, ['from' => $before, 'to' => $name]);
        }

        return response()->json([
            'nombre_personalizado' => $contact->nombre_personalizado,
            'contact_name' => ConversationPresenter::contactName($contact),
        ]);
    }

    /** Reintenta el envío a Google de un contacto que falló. */
    public function retryGoogle(Request $request, Contact $contact)
    {
        $this->ensureVisible($request, $contact);
        abort_unless(GoogleContactsSetting::active(), 422, 'La sincronización con Google no está activa.');

        $contact->forceFill(['google_error' => null])->saveQuietly();
        PushContactToGoogleJob::dispatch($contact->id);

        return response()->json(['ok' => true]);
    }

    /** Solo quien ve algún chat del cliente (los de números personales son privados). */
    private function ensureVisible(Request $request, Contact $contact): void
    {
        abort_unless(Conversation::where('contact_id', $contact->id)->visibleTo($request->user())->exists(), 404);
    }
}
