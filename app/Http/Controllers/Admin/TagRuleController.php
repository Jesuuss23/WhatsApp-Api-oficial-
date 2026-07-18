<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\TagRule;
use App\Models\Tag;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB; // <-- Importante incluir esto
use Inertia\Inertia;

class TagRuleController extends Controller
{
    public function index()
    {
        $rules = TagRule::with('tag', 'keywords')->orderBy('id')->get();
        $tags = Tag::orderBy('nombre')->get();

        return Inertia::render('Admin/TagRules/Index', [
            'rules' => $rules,
            'tags'  => $tags,
        ]);
    }

    public function store(Request $request)
    {
        $request->validate([
            'tag_id'     => 'required|exists:tags,id',
            'disparador' => 'required|in:incoming,outgoing,both',
            'keywords'   => 'required|array|min:1',
            'keywords.*.palabra_clave' => 'required|string|max:255',
            'keywords.*.tipo_coincidencia' => 'required|in:exact,contains',
        ]);

        // Aseguramos la inserción en bloque de forma segura
        DB::transaction(function () use ($request) {
            $rule = TagRule::create($request->only('tag_id', 'disparador'));
            $rule->keywords()->createMany($request->keywords);
        });

        return back()->with('success', 'Regla creada');
    }

    public function update(Request $request, $id)
    {
        $rule = TagRule::findOrFail($id);
        
        $request->validate([
            'tag_id'     => 'required|exists:tags,id',
            'disparador' => 'required|in:incoming,outgoing,both',
            'keywords'   => 'required|array|min:1',
            'keywords.*.palabra_clave' => 'required|string|max:255',
            'keywords.*.tipo_coincidencia' => 'required|in:exact,contains',
        ]);

        // ¡AQUÍ ESTÁ EL AJUSTE CRÍTICO!
        // Al usar DB::transaction, MySQL bloquea las filas para que el Webhook no lea datos corruptos a mitad del proceso.
        DB::transaction(function () use ($request, $rule) {
            $rule->update($request->only('tag_id', 'disparador'));
            $rule->keywords()->delete();
            $rule->keywords()->createMany($request->keywords);
        });

        return back()->with('success', 'Regla actualizada');
    }

    public function destroy($id)
    {
        // Envolvemos en transacción por seguridad en el borrado en cascada
        DB::transaction(function () use ($id) {
            TagRule::destroy($id);
        });
        
        return back()->with('success', 'Regla eliminada');
    }
}