<?php

namespace App\Services\Messaging;

use App\Models\WhatsAppTemplate;
use App\Services\WhatsAppService;
use Illuminate\Support\Collection;

/**
 * Copia local de las plantillas de Meta: permite elegirlas, ver cómo quedan
 * y validar las variables sin llamar a Meta en cada pantalla.
 */
class TemplateCatalog
{
    /** @return array{total: int, approved: int} */
    public function sync(?WhatsAppService $whatsapp = null): array
    {
        $remote = ($whatsapp ?? new WhatsAppService)->getTemplates();
        $now = now();
        $keep = [];

        foreach ($remote as $t) {
            $t = (array) $t;
            if (empty($t['name']) || empty($t['language'])) {
                continue;
            }

            $row = WhatsAppTemplate::updateOrCreate(
                ['name' => $t['name'], 'language' => $t['language']],
                self::analyze((array) ($t['components'] ?? [])) + [
                    'category' => $t['category'] ?? null,
                    'status' => strtoupper((string) ($t['status'] ?? 'APPROVED')),
                    'synced_at' => $now,
                ],
            );
            $keep[] = $row->id;
        }

        // Las que ya no existen en Meta se quitan para no ofrecerlas.
        WhatsAppTemplate::whereNotIn('id', $keep ?: [0])->delete();

        return ['total' => count($keep), 'approved' => WhatsAppTemplate::where('status', 'APPROVED')->count()];
    }

    /**
     * Lee los componentes de Meta y dice si el sistema puede enviar la plantilla.
     */
    public static function analyze(array $components): array
    {
        $out = [
            'header_format' => null, 'header_text' => null, 'body' => null, 'footer' => null, 'buttons' => [],
            'body_params' => 0, 'header_params' => 0, 'supported' => true, 'unsupported_reason' => null,
        ];
        $problems = [];

        foreach ($components as $c) {
            $c = (array) $c;
            switch (strtoupper((string) ($c['type'] ?? ''))) {
                case 'HEADER':
                    $out['header_format'] = strtoupper((string) ($c['format'] ?? 'TEXT'));
                    if ($out['header_format'] === 'TEXT') {
                        $out['header_text'] = mb_substr((string) ($c['text'] ?? ''), 0, 255);
                        $out['header_params'] = self::countParams($out['header_text']);
                    } elseif ($out['header_format'] === 'LOCATION') {
                        $problems[] = 'la cabecera pide una ubicación';
                    }
                    break;
                case 'BODY':
                    $out['body'] = (string) ($c['text'] ?? '');
                    $out['body_params'] = self::countParams($out['body']);
                    break;
                case 'FOOTER':
                    $out['footer'] = mb_substr((string) ($c['text'] ?? ''), 0, 255);
                    break;
                case 'BUTTONS':
                    foreach ((array) ($c['buttons'] ?? []) as $b) {
                        $b = (array) $b;
                        $out['buttons'][] = ['type' => $b['type'] ?? null, 'text' => $b['text'] ?? ''];
                        if (str_contains((string) ($b['url'] ?? ''), '{{')) {
                            $problems[] = 'tiene un botón con enlace variable';
                        }
                        if (in_array(strtoupper((string) ($b['type'] ?? '')), ['OTP', 'COPY_CODE', 'CATALOG', 'MPM', 'FLOW'], true)) {
                            $problems[] = 'usa un botón especial ('.strtolower($b['type']).')';
                        }
                    }
                    break;
            }
        }

        foreach ([$out['body'], $out['header_text']] as $text) {
            if ($text && preg_match('/\{\{\s*[^\d\s}]/', $text)) {
                $problems[] = 'usa variables con nombre en lugar de números';
            }
        }
        if ($out['header_params'] > 1) {
            $problems[] = 'la cabecera tiene más de una variable';
        }

        if ($problems) {
            $out['supported'] = false;
            $out['unsupported_reason'] = 'El sistema aún no la puede enviar: '.implode(', ', array_unique($problems)).'.';
        }

        return $out;
    }

    public static function countParams(?string $text): int
    {
        preg_match_all('/\{\{\s*(\d+)\s*\}\}/', (string) $text, $m);

        return $m[1] ? (int) max($m[1]) : 0;
    }

    /** @return Collection<int, WhatsAppTemplate> */
    public function all(): Collection
    {
        return WhatsAppTemplate::orderByDesc('status')->orderBy('name')->get();
    }

    public function options(): array
    {
        return $this->all()->map->toOption()->values()->all();
    }

    /**
     * Revisa que una plantilla elegida se pueda enviar con lo configurado.
     *
     * @return string|null el problema, o null si está bien
     */
    public static function problem(?WhatsAppTemplate $template, array $params, ?string $headerUrl): ?string
    {
        if (! $template) {
            return 'La plantilla no está en la lista. Actualiza las plantillas desde Meta.';
        }
        if ($template->status !== 'APPROVED') {
            return "La plantilla «{$template->name}» no está aprobada por Meta.";
        }
        if (! $template->supported) {
            return $template->unsupported_reason;
        }
        $needed = $template->body_params + $template->header_params;
        $given = count(array_filter($params, fn ($p) => trim((string) $p) !== ''));
        if ($given < $needed) {
            return "La plantilla «{$template->name}» necesita {$needed} dato(s) y solo hay {$given}.";
        }
        if ($template->needsMedia() && ! preg_match('#^https://#i', (string) $headerUrl)) {
            return 'La plantilla lleva '.strtolower(self::mediaLabel($template->header_format)).' en la cabecera: pon su enlace https.';
        }

        return null;
    }

    public static function mediaLabel(?string $format): string
    {
        return ['IMAGE' => 'Una imagen', 'VIDEO' => 'Un video', 'DOCUMENT' => 'Un documento'][$format] ?? 'Un archivo';
    }

    /**
     * Arma lo que se guarda en el mensaje: los datos para Meta y el texto visible en el chat.
     * Los primeros datos van a la cabecera (si tiene variable) y el resto al cuerpo.
     *
     * @return array{text: string, template: array}
     */
    public static function build(?WhatsAppTemplate $template, string $name, string $language, array $params, ?string $headerUrl, array $vars): array
    {
        $values = array_map(fn ($p) => mb_substr(MessageVars::render((string) $p, $vars), 0, 1000), array_values($params));
        $headerCount = $template?->header_params ?? 0;
        $headerValues = array_slice($values, 0, $headerCount);
        $bodyValues = array_slice($values, $headerCount, $template?->body_params ?? count($values));

        $header = null;
        if ($template?->needsMedia() && $headerUrl) {
            $header = ['type' => strtolower($template->header_format), 'link' => $headerUrl];
        } elseif ($headerCount) {
            $header = ['type' => 'text', 'text' => $headerValues[0] ?? ''];
        }

        $text = $template
            ? trim(implode("\n\n", array_filter([
                $template->header_text ? self::fill($template->header_text, $headerValues) : null,
                self::fill((string) $template->body, $bodyValues),
                $template->footer,
            ])))
            : "Plantilla: {$name}";

        return [
            'text' => $text !== '' ? $text : "Plantilla: {$name}",
            'template' => array_filter([
                'name' => $name,
                'language' => $language,
                'params' => $bodyValues,
                'header' => $header,
            ], fn ($v) => $v !== null),
        ];
    }

    private static function fill(string $text, array $values): string
    {
        return preg_replace_callback('/\{\{\s*(\d+)\s*\}\}/', fn ($m) => $values[(int) $m[1] - 1] ?? $m[0], $text);
    }
}
