<?php

namespace App\Http\Controllers;

use App\Models\AiPromptVersion;
use App\Models\AiTestCase;
use App\Models\AiTestRun;
use App\Services\Ai\AiToolbox;
use App\Services\Ai\AiTestRunner;
use App\Support\Audit;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** Conversaciones de prueba del prompt (JSON, se usan desde el editor del prompt). */
class AiTestController extends Controller
{
    public static function present(AiTestCase $c): array
    {
        return [
            'id' => $c->id,
            'name' => $c->name,
            'turns' => $c->turns ?? [],
            'expect' => array_merge(['tools_called' => [], 'tools_not_called' => [], 'contains' => [], 'not_contains' => [], 'max_chars' => null], $c->expect ?? []),
            'is_active' => $c->is_active,
        ];
    }

    public static function presentRun(?AiTestRun $run): ?array
    {
        return $run ? [
            'id' => $run->id,
            'passed' => $run->passed,
            'failed' => $run->failed,
            'ok' => $run->ok(),
            'cost' => $run->cost,
            'results' => $run->results,
            'created_at' => $run->created_at->timezone('America/Lima')->format('d/m/Y H:i'),
        ] : null;
    }

    public function store(Request $request)
    {
        abort_if(AiTestCase::count() >= 50, 422, 'Máximo 50 conversaciones de prueba.');
        $case = AiTestCase::create($this->validated($request) + ['created_by' => $request->user()->id]);
        Audit::log('ai_test.created', $case);

        return response()->json(self::present($case), 201);
    }

    public function update(Request $request, AiTestCase $case)
    {
        $case->update($this->validated($request));
        Audit::log('ai_test.updated', $case);

        return response()->json(self::present($case));
    }

    public function destroy(AiTestCase $case)
    {
        Audit::log('ai_test.deleted', $case, ['name' => $case->name]);
        $case->delete();

        return response()->noContent();
    }

    public function examples(Request $request)
    {
        foreach (AiTestRunner::examples() as $example) {
            AiTestCase::firstOrCreate(['name' => $example['name']], $example + ['created_by' => $request->user()->id]);
        }

        return response()->json(AiTestCase::orderBy('id')->get()->map(fn ($c) => self::present($c)));
    }

    public function run(Request $request, AiTestCase $case, AiTestRunner $runner)
    {
        @set_time_limit(180);

        return response()->json($runner->runCase($case, $this->sections($request)));
    }

    public function finalize(Request $request, AiTestRunner $runner)
    {
        $sections = $this->sections($request);
        if (! AiTestCase::active()->exists()) {
            throw ValidationException::withMessages(['tests' => 'No hay conversaciones de prueba activas.']);
        }
        $run = $runner->finalize($sections, $request->user()->id);
        Audit::log('ai_test.run', $run, ['passed' => $run->passed, 'failed' => $run->failed]);

        return response()->json(self::presentRun($run));
    }

    private function sections(Request $request): array
    {
        $rules = ['sections' => ['required', 'array']];
        foreach (array_keys(AiPromptVersion::SECTIONS) as $key) {
            $rules["sections.{$key}"] = ['nullable', 'string', 'max:20000'];
        }

        return $request->validate($rules)['sections'];
    }

    private function validated(Request $request): array
    {
        $tools = array_column(AiToolbox::definitions(), 'name');
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'turns' => ['required', 'array', 'min:1', 'max:'.AiTestRunner::MAX_TURNS],
            'turns.*' => ['required', 'string', 'max:1000'],
            'expect' => ['array'],
            'expect.tools_called' => ['array'],
            'expect.tools_called.*' => [Rule::in($tools)],
            'expect.tools_not_called' => ['array'],
            'expect.tools_not_called.*' => [Rule::in($tools)],
            'expect.contains' => ['array', 'max:10'],
            'expect.contains.*' => ['nullable', 'string', 'max:200'],
            'expect.not_contains' => ['array', 'max:10'],
            'expect.not_contains.*' => ['nullable', 'string', 'max:200'],
            'expect.max_chars' => ['nullable', 'integer', 'min:50', 'max:4000'],
            'is_active' => ['boolean'],
        ], [
            'turns.required' => 'Escribe al menos un mensaje del cliente.',
        ]);

        $expect = $data['expect'] ?? [];
        $data['expect'] = array_filter([
            'tools_called' => array_values($expect['tools_called'] ?? []),
            'tools_not_called' => array_values($expect['tools_not_called'] ?? []),
            'contains' => array_values(array_filter($expect['contains'] ?? [], 'filled')),
            'not_contains' => array_values(array_filter($expect['not_contains'] ?? [], 'filled')),
            'max_chars' => $expect['max_chars'] ?? null,
        ], fn ($v) => $v !== [] && $v !== null);
        $data['turns'] = array_values($data['turns']);

        return $data;
    }
}
