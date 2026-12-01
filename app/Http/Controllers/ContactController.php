<?php

namespace App\Http\Controllers;

use App\Models\Contact;
use Illuminate\Http\Request;

class ContactController extends Controller
{
    public function search(Request $request)
    {
        $q = $request->query('q');
        $contacts = Contact::where('nombre_whatsapp', 'like', "%{$q}%")
                    ->orWhere('whatsapp_id', 'like', "%{$q}%")
                    ->limit(20)
                    ->get(['id', 'whatsapp_id', 'nombre_whatsapp', 'channel']);

        return response()->json($contacts);
    }
}