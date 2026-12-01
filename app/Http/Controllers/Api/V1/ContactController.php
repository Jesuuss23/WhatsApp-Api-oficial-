<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Contact;
use App\Models\Tag;
use App\Support\Api\ApiPresenter;
use App\Support\Api\JsonSchema;
use App\Support\Audit;
use Illuminate\Http\Request;

class ContactController extends Controller
{
    public function index(Request $request)
    {
        $request->validate(['search' => ['nullable', 'string', 'max:100'], 'per_page' => ['nullable', 'integer', 'min:1', 'max:100']]);

        $page = Contact::query()->with('tags')
            ->when($request->input('search'), function ($q, $s) {
                $digits = preg_replace('/\D/', '', $s);
                $q->where(fn ($q) => $q->where('nombre_whatsapp', 'like', "%{$s}%")->orWhere('nombre_personalizado', 'like', "%{$s}%")
                    ->when($digits !== '', fn ($q) => $q->orWhere('whatsapp_id', 'like', "%{$digits}%")));
            })
            ->orderByDesc('id')
            ->paginate((int) $request->input('per_page', 25));

        return response()->json([
            'data' => $page->getCollection()->map(fn ($c) => ApiPresenter::contact($c))->values(),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total()],
        ]);
    }

    public function show(Contact $contact)
    {
        return response()->json(['data' => ApiPresenter::contact($contact->load('tags'))]);
    }

    /** Crea el contacto por su número o actualiza el que ya existe. */
    public function upsert(Request $request)
    {
        JsonSchema::validate('contact.upsert', $request->all());

        $phone = ltrim($request->input('phone'), '+');
        $contact = Contact::firstOrCreate(['whatsapp_id' => $phone], ['channel' => 'whatsapp']);
        $created = $contact->wasRecentlyCreated;

        if ($request->filled('name')) {
            $contact->update(['nombre_personalizado' => $request->input('name')]);
        }
        $unknown = [];
        if ($names = $request->input('tags')) {
            $tags = Tag::whereIn('nombre', $names)->get();
            $unknown = array_values(array_diff($names, $tags->pluck('nombre')->all()));
            $contact->tags()->syncWithoutDetaching($tags->pluck('id'));
        }
        Audit::log($created ? 'api.contact_created' : 'api.contact_updated', $contact, ['client' => $request->user()->name]);

        return response()->json(array_filter([
            'data' => ApiPresenter::contact($contact->load('tags')),
            'warnings' => $unknown ? ['Estas etiquetas no existen y se ignoraron: '.implode(', ', $unknown)] : null,
        ]), $created ? 201 : 200);
    }
}
