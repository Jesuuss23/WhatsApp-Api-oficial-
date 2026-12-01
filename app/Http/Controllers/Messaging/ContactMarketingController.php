<?php

namespace App\Http\Controllers\Messaging;

use App\Http\Controllers\Controller;
use App\Models\Contact;
use App\Support\Audit;
use Illuminate\Http\Request;

/** Recibe o no campañas: lo cambia un asesor desde la ficha del cliente. */
class ContactMarketingController extends Controller
{
    public function update(Request $request, Contact $contact)
    {
        $data = $request->validate(['subscribed' => 'required|boolean']);

        $contact->forceFill($data['subscribed']
            ? ['marketing_opt_out_at' => null, 'opt_out_source' => null]
            : ['marketing_opt_out_at' => now(), 'opt_out_source' => 'panel'])->save();

        Audit::log($data['subscribed'] ? 'contact.marketing_in' : 'contact.marketing_out', $contact);

        return back()->with('success', $data['subscribed'] ? 'El cliente volverá a recibir campañas.' : 'El cliente ya no recibirá campañas.');
    }
}
