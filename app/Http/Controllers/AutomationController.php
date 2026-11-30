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
            // Cargar los pasos ordenados para la interfaz
            'automations' => Automation::with(['steps' => fn($q) => $q->orderBy('step_order')])
                ->orderBy('name')
                ->get(),
            'tags' => Tag::orderBy('nombre')->get(),
        ]);
    }

    public function store(Request $request)
    {
        // Decodificar tag_ids si viene como JSON string desde FormData
        if (is_string($request->tag_ids)) {
            $decoded = json_decode($request->tag_ids, true);
            $request->merge(['tag_ids' => is_array($decoded) ? $decoded : []]);
        }

        $validated = $request->validate([
            'name'                       => 'required|string|max:255',
            'tag_ids'                    => 'required|array|min:1',
            'tag_ids.*'                  => 'exists:tags,id',
            'frequency_minutes'          => 'required|integer|min:0',
            'is_active'                  => 'boolean',
            'last_message_direction'     => 'required|in:incoming,outgoing,both',
            'steps'                      => 'required|array|min:1',
            'steps.*.step_order'         => 'required|integer|min:1',
            'steps.*.message_text'       => 'nullable|string',
            'steps.*.template_name'      => 'nullable|string',
            'steps.*.language'           => 'required|string|size:2',
            'steps.*.delay_minutes'      => 'required|integer|min:0',
            'steps.*.use_ia_for_message' => 'boolean',
            'steps.*.ia_prompt'          => 'nullable|string',
            'steps.*.ia_window_messages' => 'nullable|integer|min:1|max:50',
            'steps.*.stop_on_response'   => 'boolean',
            'steps.*.attachment'         => 'nullable|file|'.\App\Support\Uploads::MIMES.'|max:16384',
        ]);

        $automation = Automation::create([
            'name'                   => $validated['name'],
            'tag_ids'                => $validated['tag_ids'],
            'frequency_minutes'      => $validated['frequency_minutes'],
            'is_active'              => $validated['is_active'],
            'last_message_direction' => $validated['last_message_direction'],
        ]);

        foreach ($validated['steps'] as $index => $stepData) {
            $stepData['automation_id'] = $automation->id;

            if ($request->hasFile("steps.{$index}.attachment")) {
                $path = $request->file("steps.{$index}.attachment")->store('automations_attachments', 'public');
                $stepData['attachment_path'] = $path;
            }

            $automation->steps()->create($stepData);
        }

        return redirect()->route('automations.index')->with('success', 'Automatización creada.');
    }

    public function update(Request $request, Automation $automation)
    {
        if (is_string($request->tag_ids)) {
            $decoded = json_decode($request->tag_ids, true);
            $request->merge(['tag_ids' => is_array($decoded) ? $decoded : []]);
        }

        $validated = $request->validate([
            'name'                       => 'required|string|max:255',
            'tag_ids'                    => 'required|array|min:1',
            'tag_ids.*'                  => 'exists:tags,id',
            'frequency_minutes'          => 'required|integer|min:0',
            'is_active'                  => 'boolean',
            'last_message_direction'     => 'required|in:incoming,outgoing,both',
            'steps'                      => 'required|array|min:1',
            'steps.*.step_order'         => 'required|integer|min:1',
            'steps.*.message_text'       => 'nullable|string',
            'steps.*.template_name'      => 'nullable|string',
            'steps.*.language'           => 'required|string|size:2',
            'steps.*.delay_minutes'      => 'required|integer|min:0',
            'steps.*.use_ia_for_message' => 'boolean',
            'steps.*.ia_prompt'          => 'nullable|string',
            'steps.*.ia_window_messages' => 'nullable|integer|min:1|max:50',
            'steps.*.stop_on_response'   => 'boolean',
            'steps.*.attachment'         => 'nullable|file|'.\App\Support\Uploads::MIMES.'|max:16384',
        ]);

        $automation->update([
            'name'                   => $validated['name'],
            'tag_ids'                => $validated['tag_ids'],
            'frequency_minutes'      => $validated['frequency_minutes'],
            'is_active'              => $validated['is_active'],
            'last_message_direction' => $validated['last_message_direction'],
        ]);

        // Mapear los pasos anteriores por su orden
        $existingSteps = $automation->steps->keyBy('step_order');

        // Eliminar registros viejos de la base de datos
        $automation->steps()->delete();

        foreach ($validated['steps'] as $index => $stepData) {
            $stepData['automation_id'] = $automation->id;
            $order = $stepData['step_order'] ?? ($index + 1);

            // Si subió un archivo nuevo para este paso
            if ($request->hasFile("steps.{$index}.attachment")) {
                // Borrar archivo viejo si existía
                if (isset($existingSteps[$order]) && $existingSteps[$order]->attachment_path) {
                    Storage::disk('public')->delete($existingSteps[$order]->attachment_path);
                }

                $path = $request->file("steps.{$index}.attachment")->store('automations_attachments', 'public');
                $stepData['attachment_path'] = $path;
            } else {
                // Mantener el archivo previo si no se subió uno nuevo
                if (isset($existingSteps[$order])) {
                    $stepData['attachment_path'] = $existingSteps[$order]->attachment_path;
                }
            }

            $automation->steps()->create($stepData);
        }

        return redirect()->route('automations.index')->with('success', 'Automatización actualizada.');
    }

    public function destroy(Automation $automation)
    {
        // Iterar sobre los pasos para eliminar los archivos adjuntos del storage
        foreach ($automation->steps as $step) {
            if ($step->attachment_path) {
                Storage::disk('public')->delete($step->attachment_path);
            }
        }

        $automation->delete();
        return redirect()->route('automations.index')->with('success', 'Automatización eliminada.');
    }
    // app/Http/Controllers/AutomationController.php

    public function resetProgress(Request $request, Automation $automation)
    {
        $validated = $request->validate([
            'older_than_hours' => 'required|integer|min:0', // 0 = todos, sin importar antigüedad
        ]);

        $query = \App\Models\AutomationConversationProgress::where('automation_id', $automation->id)
            ->where('last_step_order', -1);

        if ($validated['older_than_hours'] > 0) {
            $query->where('cancelled_at', '<=', now()->subHours($validated['older_than_hours']));
        }

        $count = $query->count();

        $query->update([
            'last_step_order' => 0,
            'last_sent_at'    => null,
            'cancelled_at'    => null,
        ]);

        return back()->with('success', "{$count} conversación(es) reiniciadas para volver a recibir la secuencia.");
    }
    public function run(Automation $automation)
    {
        \Artisan::call('automations:process', ['id' => $automation->id]);
        return back()->with('success', 'Automatización ejecutada.');
    }
}