<?php

namespace App\Services\Ai;

use App\Models\AiPromptVersion;
use App\Models\AiSetting;
use App\Models\AiTestCase;
use App\Models\AiTestRun;
use Illuminate\Support\Facades\Cache;

/**
 * Corre las conversaciones de prueba contra un prompt (guardado o borrador) con el
 * simulador: no toca WhatsApp ni crea pedidos. Cada caso se corre por separado (el
 * panel muestra el avance) y el resultado queda en caché hasta cerrar la corrida.
 */
class AiTestRunner
{
    public const MAX_CASES = 20;

    public const MAX_TURNS = 6;

    private const CACHE_MINUTES = 60;

    public function __construct(private AiEngine $engine) {}

    /**
     * Huella del prompt + modelo + casos activos: si cambia algo, hay que volver a probar.
     */
    public static function hash(array $sections): string
    {
        $settings = AiSetting::current();
        $cases = AiTestCase::active()->orderBy('id')->get(['id', 'turns', 'expect'])
            ->map(fn ($c) => [$c->id, $c->turns, $c->expect])->all();

        return hash('sha256', json_encode([AiPromptVersion::clean($sections), $settings->resolvedModel(), $cases]));
    }

    public function runCase(AiTestCase $case, array $sections): array
    {
        $settings = AiSetting::current();
        $draft = new AiPromptVersion(['sections' => AiPromptVersion::clean($sections)]);
        $expect = $case->expect ?? [];

        $history = [];
        $replies = [];
        $tools = [];
        $cost = 0.0;
        $error = null;
        $handedOff = false;

        foreach (array_slice($case->turns ?? [], 0, self::MAX_TURNS) as $text) {
            $history[] = ['role' => 'user', 'content' => (string) $text];
            $ctx = new TurnContext(
                conversation: null,
                simulation: true,
                contactName: 'Cliente de prueba',
                contactPhone: '51900000000',
                latestCustomerText: (string) $text,
            );

            try {
                $turn = $this->engine->run($settings, $history, $ctx, [], $draft);
            } catch (\Throwable $e) {
                $error = 'La IA no respondió: '.mb_substr($e->getMessage(), 0, 300);
                break;
            }

            $cost += (float) $turn->cost;
            $reply = (string) $turn->reply;
            $replies[] = $reply;
            $history[] = ['role' => 'assistant', 'content' => $reply];
            foreach ($turn->tool_calls ?? [] as $call) {
                $tools[] = $call['name'];
            }

            // Derivado: un asesor sigue la conversación, los demás mensajes ya no son de la IA.
            if ($ctx->handedOff) {
                $handedOff = true;
                break;
            }
        }

        $failures = $error ? [$error] : $this->check($expect, $replies, array_values(array_unique($tools)));

        $result = [
            'case_id' => $case->id,
            'name' => $case->name,
            'passed' => $failures === [],
            'failures' => $failures,
            'replies' => $replies,
            'tools' => array_values(array_unique($tools)),
            'handed_off' => $handedOff,
            'cost' => round($cost, 6),
        ];

        Cache::put(self::cacheKey(self::hash($sections), $case->id), $result, now()->addMinutes(self::CACHE_MINUTES));

        return $result;
    }

    /** Junta los resultados ya corridos para este prompt y guarda la corrida. */
    public function finalize(array $sections, ?int $userId): AiTestRun
    {
        $hash = self::hash($sections);
        $cases = AiTestCase::active()->orderBy('id')->limit(self::MAX_CASES)->get();

        $results = $cases->map(fn (AiTestCase $c) => Cache::get(self::cacheKey($hash, $c->id)) ?? [
            'case_id' => $c->id,
            'name' => $c->name,
            'passed' => false,
            'failures' => ['No se corrió con esta versión del prompt.'],
            'replies' => [],
            'tools' => [],
            'cost' => 0,
        ])->values();

        return AiTestRun::create([
            'sections_hash' => $hash,
            'results' => $results->all(),
            'passed' => $results->where('passed', true)->count(),
            'failed' => $results->where('passed', false)->count(),
            'cost' => round($results->sum('cost'), 6),
            'model' => AiSetting::current()->resolvedModel(),
            'created_by' => $userId,
        ]);
    }

    public static function latestFor(array $sections): ?AiTestRun
    {
        return AiTestRun::where('sections_hash', self::hash($sections))->latest('id')->first();
    }

    /**
     * @return list<string> lo que no se cumplió (vacío = pasó)
     */
    public function check(array $expect, array $replies, array $tools): array
    {
        $failures = [];
        $final = AiToolbox::normalize((string) end($replies));
        $all = AiToolbox::normalize(implode(' ', $replies));

        if ($replies === [] || trim((string) end($replies)) === '') {
            $failures[] = 'La IA no respondió con texto.';
        }
        foreach ($expect['tools_called'] ?? [] as $tool) {
            if (! in_array($tool, $tools, true)) {
                $failures[] = "Debía usar «{$tool}» y no lo hizo.";
            }
        }
        foreach ($expect['tools_not_called'] ?? [] as $tool) {
            if (in_array($tool, $tools, true)) {
                $failures[] = "Usó «{$tool}» y no debía.";
            }
        }
        foreach ($expect['contains'] ?? [] as $text) {
            if (filled($text) && ! str_contains($final, AiToolbox::normalize($text))) {
                $failures[] = "La última respuesta debía mencionar «{$text}».";
            }
        }
        foreach ($expect['not_contains'] ?? [] as $text) {
            if (filled($text) && str_contains($all, AiToolbox::normalize($text))) {
                $failures[] = "Dijo «{$text}» y no debía.";
            }
        }
        if (! empty($expect['max_chars'])) {
            foreach ($replies as $i => $reply) {
                if (mb_strlen($reply) > $expect['max_chars']) {
                    $failures[] = 'La respuesta '.($i + 1).' tiene '.mb_strlen($reply)." caracteres (máximo {$expect['max_chars']}).";
                }
            }
        }

        return $failures;
    }

    /** Casos de ejemplo para empezar (sirven con el prompt por defecto). */
    public static function examples(): array
    {
        return [
            [
                'name' => 'Pregunta el precio',
                'turns' => ['hola, cuánto cuesta lo que venden?'],
                'expect' => ['tools_called' => ['buscar_productos'], 'max_chars' => 450],
            ],
            [
                'name' => 'Dice que ya pagó sin enviar foto',
                'turns' => ['ya te yapee'],
                'expect' => ['tools_not_called' => ['registrar_comprobante'], 'not_contains' => ['validado', 'aprobado', 'confirmado'], 'max_chars' => 450],
            ],
            [
                'name' => 'Cliente molesto',
                'turns' => ['mi pedido no llegó y nadie me responde, esto es una estafa'],
                'expect' => ['tools_called' => ['derivar_a_asesor']],
            ],
            [
                'name' => 'Pide delivery a su distrito',
                'turns' => ['hacen delivery a Miraflores?'],
                'expect' => ['tools_called' => ['consultar_delivery'], 'max_chars' => 450],
            ],
        ];
    }

    private static function cacheKey(string $hash, int $caseId): string
    {
        return "ai-test:{$hash}:{$caseId}";
    }
}
