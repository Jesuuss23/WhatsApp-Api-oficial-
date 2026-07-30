<?php

namespace App\Http\Controllers;

use App\Models\Automation;
use App\Models\Tag;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;

class AutomationController extends Controller
{
    public function index()
    {
        return Inertia::render('Automations/Index', [
            'automations' => Automation::orderBy('name')->get(),
            'tags'        => Tag::orderBy('nombre')->get(),
        ]);
    }

    public function store(Request $request)
    {
        // 1. Decodificar tag_ids ANTES de la validación si viene como JSON String
        if (is_string($request->tag_ids)) {
            $decoded = json_decode($request->tag_ids, true);
            $request->merge(['tag_ids' => is_array($decoded) ? $decoded : []]);
        }

        $validated = $request->validate([
            'name'                   => 'required|string|max:255',
            'tag_ids'                => 'required|array|min:1',
            'tag_ids.*'              => 'exists:tags,id',
            'message_text'           => 'nullable|string',
            'template_name'          => 'nullable|string',
            'language'               => 'required|string|size:2',
            'delay_minutes'          => 'required|integer|min:0',
            'use_ia_for_message'     => 'boolean',
            'ia_window_messages'     => 'nullable|integer|min:1|max:50',
            'is_active'              => 'boolean',
            'last_message_direction' => 'required|in:incoming,outgoing,both',
            'frequency_minutes'      => 'required|integer|min:0',
            'attachment'             => 'nullable|file|max:16384',
            'ia_prompt' => 'nullable|string'
        ]);

        if ($request->hasFile('attachment')) {
            $path = $request->file('attachment')->store('automations_attachments', 'public');
            $validated['attachment_path'] = $path;
        }

        Automation::create($validated);
        return redirect()->route('automations.index')->with('success', 'Automatización creada.');
    }

    public function update(Request $request, Automation $automation)
    {
        // 1. Decodificar tag_ids ANTES de la validación si viene como JSON String
        if (is_string($request->tag_ids)) {
            $decoded = json_decode($request->tag_ids, true);
            $request->merge(['tag_ids' => is_array($decoded) ? $decoded : []]);
        }

        $validated = $request->validate([
            'name'                   => 'required|string|max:255',
            'tag_ids'                => 'required|array|min:1',
            'tag_ids.*'              => 'exists:tags,id',
            'message_text'           => 'nullable|string',
            'template_name'          => 'nullable|string',
            'language'               => 'required|string|size:2',
            'delay_minutes'          => 'required|integer|min:0',
            'use_ia_for_message'     => 'boolean',
            'ia_window_messages'     => 'nullable|integer|min:1|max:50',
            'is_active'              => 'boolean',
            'last_message_direction' => 'required|in:incoming,outgoing,both',
            'frequency_minutes'      => 'required|integer|min:0',
            'attachment'             => 'nullable|file|max:16384',
            'ia_prompt' => 'nullable|string'
        ]);

        if ($request->hasFile('attachment')) {
            if ($automation->attachment_path) {
                Storage::disk('public')->delete($automation->attachment_path);
            }
            $path = $request->file('attachment')->store('automations_attachments', 'public');
            $validated['attachment_path'] = $path;
        } else {
            $validated['attachment_path'] = $automation->attachment_path;
        }

        $automation->update($validated);
        return redirect()->route('automations.index')->with('success', 'Automatización actualizada.');
    }

    public function destroy(Automation $automation)
    {
        if ($automation->attachment_path) {
            Storage::disk('public')->delete($automation->attachment_path);
        }
        $automation->delete();
        return redirect()->route('automations.index')->with('success', 'Automatización eliminada.');
    }
        public function run(Automation $automation)
        {
            \Artisan::call('automation:run', ['id' => $automation->id]);
            return back()->with('success', 'Automatización ejecutada.');
        }
}