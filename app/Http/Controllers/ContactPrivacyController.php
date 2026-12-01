<?php

namespace App\Http\Controllers;

use App\Models\Contact;
use App\Services\System\ContactAnonymizer;
use App\Support\Audit;
use Illuminate\Http\Request;

/** Atiende un pedido de borrado de datos personales (Ley 29733). */
class ContactPrivacyController extends Controller
{
    public function anonymize(Request $request, Contact $contact, ContactAnonymizer $anonymizer)
    {
        $request->validate(['confirm' => ['required', 'in:ANONIMIZAR']], ['confirm.in' => 'Escribe ANONIMIZAR para confirmar.']);
        abort_if(str_starts_with($contact->whatsapp_id, 'anon-'), 422, 'Este contacto ya fue anonimizado.');

        $stats = $anonymizer->anonymize($contact);
        // Sin el número ni el nombre: solo constancia de que se atendió.
        Audit::log('contact.anonymized', $contact, $stats);

        return response()->json(['ok' => true] + $stats);
    }
}
