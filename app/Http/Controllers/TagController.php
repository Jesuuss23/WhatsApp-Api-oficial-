<?php

namespace App\Http\Controllers;

use App\Models\Tag;
use App\Models\Contact;
use Illuminate\Http\Request;
use Inertia\Inertia;
use App\Events\ContactTagAttached;
class TagController extends Controller
{
    /**
     * Muestra la página principal de etiquetas con sus contactos.
     */
    public function index()
    {
        $tags = Tag::withCount('contacts')
            ->orderBy('nombre')
            ->get()
            ->map(function ($tag) {
                return [
                    'id'           => $tag->id,
                    'nombre'       => $tag->nombre,
                    'color_hex'    => $tag->color_hex,
                    'contacts_count' => $tag->contacts_count,
                ];
            });

        return Inertia::render('Tags/Index', [
            'tags' => $tags,
        ]);
    }

/**
 * Muestra los contactos que pertenecen a una etiqueta.
 */
public function show($id)
{
    $tag = Tag::findOrFail($id);
    
    $contacts = $tag->contacts()
        ->with('conversations')
        ->get()
        ->map(function ($contact) {
            $conversacionAbierta = $contact->conversations
                ->where('estado', '!=', 'cerrada')
                ->first();

            return [
                'id'                => $contact->id,
                'whatsapp_id'       => $contact->whatsapp_id,
                'nombre_whatsapp'   => $contact->nombre_whatsapp ?? $contact->whatsapp_id,
                'conversacion_id'   => $conversacionAbierta ? $conversacionAbierta->id : null,
            ];
        });

    return Inertia::render('Tags/Show', [
        'tag'      => [
            'id'        => $tag->id,
            'nombre'    => $tag->nombre,
            'color_hex' => $tag->color_hex,
        ],
        'contacts' => $contacts,
    ]);
}

    /**
     * Crea una nueva etiqueta.
     */
    public function store(Request $request)
    {
        $validated = $request->validate([
            'nombre'    => 'required|string|max:50|unique:tags,nombre',
            'color_hex' => 'required|string|max:7|starts_with:#',
        ]);

        $tag = Tag::create($validated);

        if ($request->expectsJson()) {
            return response()->json(['tag' => $tag->only(['id', 'nombre', 'color_hex'])], 201);
        }

        return redirect()->route('tags.index');
    }

    /**
     * Actualiza una etiqueta existente.
     */
    public function update(Request $request, $id)
    {
        $tag = Tag::findOrFail($id);

        $validated = $request->validate([
            'nombre'    => 'required|string|max:50|unique:tags,nombre,' . $tag->id,
            'color_hex' => 'required|string|max:7|starts_with:#',
        ]);

        $tag->update($validated);

        return redirect()->route('tags.index');
    }

    /**
     * Elimina una etiqueta.
     */
    public function destroy($id)
    {
        $tag = Tag::findOrFail($id);
        $tag->delete();

        return redirect()->route('tags.index');
    }

    /**
     * Asigna etiquetas a un contacto (desde la vista de chat o contactos).
     */
    public function assign(Request $request, $contactId)
    {
        $contact = Contact::findOrFail($contactId);

        $request->validate([
            'tag_ids'   => 'array',
            'tag_ids.*' => 'exists:tags,id',
        ]);

        // 1. Ejecutamos el sync() y guardamos el resultado
        $changes = $contact->tags()->sync($request->input('tag_ids', []));

        // 2. Extraemos solo los IDs de las etiquetas NUEVAS que se adjuntaron
        $attachedTagIds = $changes['attached'] ?? [];

        // 3. Disparamos el evento para cada etiqueta recién agregada
        foreach ($attachedTagIds as $tagId) {
            event(new ContactTagAttached($contact->id, $tagId));
        }

        // La bandeja de todos se actualiza con las etiquetas nuevas.
        $contact->conversations()->where('estado', '!=', 'cerrada')->get()
            ->each(fn ($c) => \App\Support\ConversationPresenter::broadcast($c));

        if ($request->expectsJson()) {
            return response()->json([
                'tags' => $contact->tags()->orderBy('nombre')->get(['tags.id', 'nombre', 'color_hex']),
            ]);
        }

        return back()->with('success', 'Etiquetas actualizadas');
    }
    /**
     * Devuelve todos los tags en formato JSON (para usar en modales).
     */
    public function list()
    {
        $tags = Tag::orderBy('nombre')->get(['id', 'nombre', 'color_hex']);
        return response()->json($tags);
    }
}