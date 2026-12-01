<?php

namespace App\Http\Controllers;

use App\Models\AiPromptVersion;
use App\Models\AiSetting;
use App\Models\AiTestCase;
use App\Models\AiTurn;
use App\Services\Ai\AiEngine;
use App\Services\Ai\AiTestRunner;
use App\Services\Ai\AiToolbox;
use App\Services\Ai\TurnContext;
use App\Support\Audit;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

/**
 * Editor del prompt con historial de versiones, simulador y registro de turnos.
 */
class AiPromptController extends Controller
{
    public function edit()
    {
        $settings = AiSetting::current();
        $active = $settings->activePrompt;
        $sections = $active?->sections ?? AiPromptVersion::defaults();

        return Inertia::render('AiSettings/Prompt', [
            'sectionTitles' => AiPromptVersion::SECTIONS,
            'sections' => $sections,
            'activeVersionId' => $active?->id,
            'testCases' => AiTestCase::orderBy('id')->get()->map(fn ($c) => AiTestController::present($c)),
            'latestRun' => AiTestController::presentRun(AiTestRunner::latestFor($sections)),
            'tools' => collect(AiToolbox::definitions())->map(fn ($t) => ['value' => $t['name'], 'label' => $t['name']])->values(),
            'versions' => AiPromptVersion::with(['author:id,nombre', 'testRun:id,passed,failed'])
                ->latest('version')
                ->take(50)
                ->get()
                ->map(fn ($v) => [
                    'id' => $v->id,
                    'version' => $v->version,
                    'note' => $v->note,
                    'author' => $v->author?->nombre,
                    'created_at' => $v->created_at->format('d/m/Y H:i'),
                    'sections' => $v->sections,
                    'tests' => $v->testRun ? ['passed' => $v->testRun->passed, 'failed' => $v->testRun->failed] : null,
                ]),
            'engine' => [
                'provider' => $settings->provider,
                'model' => $settings->resolvedModel(),
                'active' => $settings->is_global_active,
            ],
        ]);
    }

    public function store(Request $request)
    {
        $validated = $this->validateSections($request) + $request->validate([
            'note' => ['nullable', 'string', 'max:200'],
            'confirm_failing' => ['sometimes', 'boolean'],
        ]);

        // Con conversaciones de prueba activas, el prompt se prueba antes de publicarse.
        $run = null;
        if (AiTestCase::active()->exists()) {
            $run = AiTestRunner::latestFor($validated['sections']);
            if ((! $run || ! $run->ok()) && ! $request->boolean('confirm_failing')) {
                throw ValidationException::withMessages(['tests' => $run
                    ? "{$run->failed} de ".($run->passed + $run->failed).' conversaciones de prueba fallan con este prompt.'
                    : 'Este prompt todavía no se probó con las conversaciones de prueba.']);
            }
        }

        $version = AiPromptVersion::createNext($validated['sections'], $validated['note'] ?? null, $request->user()->id, $run?->id);
        $run?->update(['prompt_version_id' => $version->id]);
        AiSetting::current()->update(['active_prompt_version_id' => $version->id]);

        Audit::log('ai_prompt.published', $version, [
            'version' => $version->version,
            'tests' => $run ? "{$run->passed}/".($run->passed + $run->failed) : null,
            'published_with_failures' => $run && ! $run->ok() || ($run === null && AiTestCase::active()->exists()),
        ]);

        return back()->with('success', "Prompt guardado como versión {$version->version}. La IA ya lo usa desde el próximo mensaje.");
    }

    public function activate(AiPromptVersion $version)
    {
        AiSetting::current()->update(['active_prompt_version_id' => $version->id]);

        Audit::log('ai_prompt.restored', $version, ['version' => $version->version]);

        return back()->with('success', "Versión {$version->version} activada.");
    }

    /**
     * Prueba el prompt (guardado o borrador) sin tocar WhatsApp ni crear pedidos.
     */
    public function simulate(Request $request, AiEngine $engine)
    {
        $validated = $request->validate([
            'messages' => ['required', 'array', 'min:1', 'max:40'],
            'messages.*.role' => ['required', 'in:user,assistant'],
            'messages.*.content' => ['required', 'string', 'max:4000'],
            'customer_name' => ['nullable', 'string', 'max:100'],
            'has_image' => ['sometimes', 'boolean'],
            'sections' => ['nullable', 'array'],
            'sections.*' => ['nullable', 'string', 'max:20000'],
        ]);

        $draft = ! empty($validated['sections'])
            ? new AiPromptVersion(['sections' => $validated['sections']])
            : null;

        $ctx = new TurnContext(
            conversation: null,
            simulation: true,
            contactName: $validated['customer_name'] ?? 'Cliente de prueba',
            contactPhone: '51900000000',
            latestImagePath: $request->boolean('has_image') ? 'simulacion/comprobante.jpg' : null,
            latestCustomerText: collect($validated['messages'])->where('role', 'user')->last()['content'] ?? null,
        );

        $messages = collect($validated['messages'])->map(fn ($m) => [
            'role' => $m['role'],
            'content' => $m['content'],
        ])->all();

        try {
            $turn = $engine->run(AiSetting::current(), $messages, $ctx, [], $draft);
        } catch (\Throwable $e) {
            return response()->json(['error' => 'La IA no respondió: '.mb_substr($e->getMessage(), 0, 400)], 422);
        }

        return response()->json([
            'reply' => $turn->reply,
            'attachments' => array_column($ctx->outbound, 'label'),
            'events' => $ctx->events,
            'handed_off' => $ctx->handedOff,
            'tools' => $turn->tool_calls,
            'tokens' => ['input' => $turn->input_tokens, 'output' => $turn->output_tokens],
            'cost' => $turn->cost,
            'duration_ms' => $turn->duration_ms,
        ]);
    }

    public function turns(Request $request)
    {
        $filter = $request->query('filter', 'all');

        $turns = AiTurn::with('conversation.contact:id,nombre_whatsapp,nombre_personalizado,whatsapp_id')
            ->when($filter === 'errors', fn ($q) => $q->where('status', 'error'))
            ->when($filter === 'live', fn ($q) => $q->where('is_simulation', false))
            ->when($filter === 'simulation', fn ($q) => $q->where('is_simulation', true))
            ->when($request->integer('conversation'), fn ($q, $id) => $q->where('conversation_id', $id))
            ->latest('id')
            ->paginate(25)
            ->withQueryString()
            ->through(fn (AiTurn $t) => [
                'id' => $t->id,
                'created_at' => $t->created_at->format('d/m/Y H:i:s'),
                'conversation_id' => $t->conversation_id,
                'contact' => $t->conversation?->contact
                    ? ($t->conversation->contact->nombre_personalizado ?? $t->conversation->contact->nombre_whatsapp ?? $t->conversation->contact->whatsapp_id)
                    : null,
                'is_simulation' => $t->is_simulation,
                'provider' => $t->provider,
                'model' => $t->model,
                'status' => $t->status,
                'error' => $t->error,
                'reply' => $t->reply,
                'input' => $t->input,
                'tool_calls' => $t->tool_calls,
                'input_tokens' => $t->input_tokens,
                'output_tokens' => $t->output_tokens,
                'cache_read_tokens' => $t->cache_read_tokens,
                'cache_write_tokens' => $t->cache_write_tokens,
                'cost' => $t->cost,
                'duration_ms' => $t->duration_ms,
            ]);

        return Inertia::render('AiSettings/Turns', [
            'turns' => $turns,
            'filter' => $filter,
            'spend' => \App\Services\Ai\AiBudget::summary(),
        ]);
    }

    private function validateSections(Request $request): array
    {
        $rules = ['sections' => ['required', 'array']];
        foreach (array_keys(AiPromptVersion::SECTIONS) as $key) {
            $rules["sections.{$key}"] = ['nullable', 'string', 'max:20000'];
        }

        return $request->validate($rules);
    }
}
